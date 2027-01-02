<?php

namespace App\Services\EventSources;

use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Support\Facades\Cache;
use RuntimeException;
use Throwable;

/** First-party Etihad Arena cards and corroborating event detail pages. */
final class EtihadArenaCalendar
{
    public const URL = 'https://www.etihadarena.ae/en/events';
    private const HOST = 'www.etihadarena.ae';
    private const ZONE = 'Asia/Dubai';
    private const CACHE = 'events:etihad-arena:detail-cursor:v1';
    private array $issues = [];

    public function reviewIssues(): array { return $this->issues; }
    public function reviewedExclusions(): int { return count($this->issues); }

    public function fetch(array $definition, EventSourceFetcher $fetcher): string
    {
        $this->assertDefinition($definition);
        $dryRun = (bool) ($definition['_dry_run'] ?? false);
        $deadline = microtime(true) + min(60, max(1, (float) ($definition['_timeout'] ?? 35)));
        $state = $dryRun ? null : Cache::get(self::CACHE);
        if (! is_array($state) || ($state['version'] ?? null) !== 1
            || ! is_array($state['cards'] ?? null) || count($state['cards']) > 40
            || ! is_int($state['offset'] ?? null) || $state['offset'] < 0
            || $state['offset'] > count($state['cards']) || ! is_array($state['rows'] ?? null)) {
            $html = $fetcher->fetch(['url' => self::URL, 'format' => 'json',
                'allowed_hosts' => [self::HOST], '_timeout' => min(8, max(.5, $deadline - microtime(true)))]);
            $cards = $this->index($html);
            $state = ['version' => 1, 'cards' => $cards, 'offset' => 0,
                'rows' => [], 'issues' => $this->issues, 'failures' => []];
            $this->issues = [];
            if (! $dryRun) Cache::put(self::CACHE, $state, now()->addDays(2));
        }
        while ($state['offset'] < count($state['cards'])) {
            if ($deadline - microtime(true) < 2) {
                if (! $dryRun) Cache::put(self::CACHE, $state, now()->addDays(2));
                throw new SourcePagePending;
            }
            $card = $state['cards'][$state['offset']];
            try {
                $html = $fetcher->fetch(['url' => $card['url'], 'format' => 'json',
                    'allowed_hosts' => [self::HOST], '_timeout' => min(6, max(.5, $deadline - microtime(true)))]);
                foreach ($this->detail($html, $card) as $row) $state['rows'][] = $row;
                foreach ($this->issues as $issue) $state['issues'][] = $issue;
                $this->issues = [];
            } catch (SourceProviderCooldown $error) {
                if (! $dryRun) Cache::put(self::CACHE, $state, now()->addDays(2));
                throw $error;
            } catch (Throwable $error) {
                $attempts = ($state['failures'][$state['offset']] ?? 0) + 1;
                $state['failures'][$state['offset']] = $attempts;
                if ($attempts < 3) {
                    if (! $dryRun) Cache::put(self::CACHE, $state, now()->addDays(2));
                    throw new SourcePagePending(true);
                }
                $state['issues'][] = 'An official Etihad Arena detail remained unavailable or conflicted after three bounded attempts.';
            }
            $state['offset']++;
            if (! $dryRun) Cache::put(self::CACHE, $state, now()->addDays(2));
        }
        if (! $dryRun) Cache::forget(self::CACHE);
        if ($state['rows'] === []) throw new RuntimeException('No complete upcoming Etihad Arena performances survived the official calendar.');

        return json_encode(['rows' => $state['rows'], 'issues' => array_slice(array_unique($state['issues']), 0, 20)], JSON_THROW_ON_ERROR);
    }

    public function parse(string $body, string $url, array $defaults): array
    {
        $this->issues = [];
        if ($url !== self::URL || ($defaults['timezone'] ?? null) !== self::ZONE
            || ($defaults['country_code'] ?? null) !== 'AE' || ($defaults['city'] ?? null) !== 'Abu Dhabi'
            || ($defaults['venue_name'] ?? null) !== 'Etihad Arena') {
            throw new RuntimeException('Etihad Arena needs its reviewed origin, city and timezone.');
        }
        $data = json_decode($body, true, 32, JSON_THROW_ON_ERROR);
        if (! is_array($data) || ! is_array($data['rows'] ?? null) || ! array_is_list($data['rows'])
            || count($data['rows']) < 1 || count($data['rows']) > 120 || ! is_array($data['issues'] ?? null)) {
            throw new RuntimeException('Etihad Arena calendar projection is incomplete.');
        }
        $seen = [];
        foreach ($data['rows'] as $row) {
            if (! is_array($row) || ! is_string($row['id'] ?? null) || isset($seen[$row['id']])
                || ($row['country_code'] ?? null) !== 'AE' || ($row['city'] ?? null) !== 'Abu Dhabi'
                || ($row['venue_name'] ?? null) !== 'Etihad Arena') {
                throw new RuntimeException('Etihad Arena event identity or location is invalid.');
            }
            $seen[$row['id']] = true;
        }
        $this->issues = array_values(array_filter($data['issues'], 'is_string'));

        return $data['rows'];
    }

    /** Only single-day cards enter this reader; date ranges need session-by-session review. */
    public function index(string $html): array
    {
        $this->issues = [];
        if (strlen($html) > EventSourceFetcher::MAX_BYTES || ! str_contains($html, 'Etihad Arena')) {
            throw new RuntimeException('The official Etihad Arena index identity is missing.');
        }
        $state = $this->state($html);
        $components = $state['sitecore']['route']['placeholders']['jss-main'] ?? null;
        if (! is_array($components)) throw new RuntimeException('The official Etihad Arena calendar is missing.');
        $grids = [];
        foreach ($components as $component) {
            if (($component['componentName'] ?? null) === 'EditorialGrid'
                && is_array($component['fields']['data']['imageDetail'] ?? null)) {
                $grids[] = $component['fields']['data']['imageDetail'];
            }
        }
        if (count($grids) !== 1 || count($grids[0]) < 1 || count($grids[0]) > 40) {
            throw new RuntimeException('The reviewed Etihad Arena grid is missing or unbounded.');
        }
        $cards = [];
        $zone = new DateTimeZone(self::ZONE);
        foreach ($grids[0] as $card) {
            $href = $card['moreLinkButton']['href'] ?? null;
            $title = trim(strip_tags((string) ($card['bodyCopy'] ?? '')));
            $dateText = trim((string) ($card['imageTitle'] ?? ''));
            $image = $card['imageInfo']['desktopImage']['src'] ?? null;
            if (! is_string($href) || ! preg_match('~^/en/event-booking/[a-z0-9][a-z0-9-]{2,150}$~D', $href)
                || $title === '' || mb_strlen($title) > 191 || ! is_string($image)
                || ! preg_match('~^https://media\.myconnect\.ae/-/media/yasconnect/project/ya/events-20\d\d/[A-Za-z0-9/_%.-]+\.(?:jpe?g|png|webp)$~iD', $image)
                || ! EventArtwork::isSpecific($image)) {
                $this->issue();
                continue;
            }
            $dateText = preg_replace('/^(?:Monday|Tuesday|Wednesday|Thursday|Friday|Saturday|Sunday),\s*/i', '', $dateText);
            $date = DateTimeImmutable::createFromFormat('!j F Y', $dateText, $zone);
            if (! $date || $date->format('j F Y') !== $dateText || $date->format('Y-m-d') < (new DateTimeImmutable('now', $zone))->format('Y-m-d')) {
                $this->issue();
                continue;
            }
            $url = 'https://'.self::HOST.$href;
            if (isset($cards[$url])) throw new RuntimeException('Duplicate official Etihad Arena event link.');
            $cards[$url] = ['url' => $url, 'title' => $title, 'date' => $date->format('Y-m-d'), 'image' => $image];
        }
        if ($cards === []) throw new RuntimeException('The official Etihad Arena grid has no complete upcoming single-day events.');

        return array_values($cards);
    }

    public function detail(string $html, array $card): array
    {
        if (strlen($html) > EventSourceFetcher::MAX_BYTES) throw new RuntimeException('The official event detail is too large.');
        if (preg_match('~<script[^>]+type="application/ld\+json"[^>]*>(.*?)</script>~si', $html, $match)) {
            $event = json_decode($match[1], true, 32, JSON_THROW_ON_ERROR);
            $address = $event['location']['address'] ?? null;
            if (($event['@type'] ?? null) !== 'Event' || ($event['eventStatus'] ?? null) !== 'https://schema.org/EventScheduled'
                || ($event['eventAttendanceMode'] ?? null) !== 'https://schema.org/OfflineEventAttendanceMode'
                || ($event['location']['name'] ?? null) !== 'Etihad Arena'
                || ! is_array($address) || ($address['addressLocality'] ?? null) !== 'Abu Dhabi'
                || ($address['addressCountry'] ?? null) !== 'AE'
                || ! str_contains((string) ($address['streetAddress'] ?? ''), 'Yas Island')
                || ($event['startDate'] ?? null) !== $card['date'] || ($event['endDate'] ?? null) !== $card['date']) {
                throw new RuntimeException('The official event date or venue conflicts with its index card.');
            }
        } else {
            // Not every official detail exposes Event JSON-LD. Its own
            // canonical URL, event-specific description and performance state
            // must then corroborate the index instead.
            if (! preg_match('~<link[^>]+rel="canonical"[^>]+href="'.preg_quote($card['url'], '~').'"~i', $html)
                || ! preg_match('~<meta[^>]+name="description"[^>]+content="([^"]+)"~i', $html, $description)
                || ! str_contains(mb_strtolower(html_entity_decode($description[1])), 'etihad arena')) {
                throw new RuntimeException('The official event detail lacks canonical venue identity.');
            }
        }
        $state = $this->state($html);
        $matches = [];
        $this->eventDetails($state['sitecore']['route']['placeholders'] ?? [], $matches);
        if (count($matches) !== 1 || ($matches[0]['returnUrl'] ?? null) !== $card['url']
            || ! is_string($matches[0]['eventName'] ?? null)
            || ! $this->sameTitle($card['title'], $matches[0]['eventName'], substr($card['date'], 0, 4))
            || preg_match('/\b(?:cancelled|canceled|postponed)\b/i', $matches[0]['eventName'])
            || ! preg_match('/^[A-Z0-9.]{5,80}$/D', (string) ($matches[0]['eventId'] ?? ''))
            || ! is_array($matches[0]['performances'] ?? null)
            || count($matches[0]['performances']) < 1 || count($matches[0]['performances']) > 30) {
            throw new RuntimeException('The official event detail is missing matching performance data.');
        }
        $detail = $matches[0];
        $zone = new DateTimeZone(self::ZONE);
        $rows = [];
        foreach ($detail['performances'] as $key => $performance) {
            if (! is_array($performance) || ! is_string($key)
                || ! preg_match('/^[A-Z0-9.]{5,100}$/D', $key)
                || ($performance['date'] ?? null) !== $card['date']
                || ! is_string($performance['openTime'] ?? null)
                || ! preg_match('/^([01]\d|2[0-3]):([0-5]\d):[0-5]\d\.\d{3}Z$/D', $performance['openTime'], $time)) {
                $this->issue();
                continue;
            }
            // This publisher uses a Z suffix for a time-only value. Its
            // visible event page displays that value as Abu Dhabi wall time.
            $start = new DateTimeImmutable($card['date'].' '.$time[1].':'.$time[2], $zone);
            if ($start <= new DateTimeImmutable('now', $zone)) continue;
            $rows[] = ['id' => 'etihad-arena-'.strtolower(str_replace('.', '-', $key)),
                'source_url' => $card['url'], 'title' => $card['title'],
                'start_date' => $start->format(DATE_ATOM), 'end_date' => $card['date'],
                'end_time_to_be_confirmed' => true, 'timezone' => self::ZONE,
                'location_type' => 'venue', 'venue_name' => 'Etihad Arena',
                'venue_address' => 'Yas Island, Abu Dhabi, United Arab Emirates',
                'city' => 'Abu Dhabi', 'region' => 'Abu Dhabi', 'country_code' => 'AE',
                'external_ticket_url' => $card['url'], 'artwork_url' => $card['image']];
        }
        if ($rows === []) throw new RuntimeException('The official event has no complete future performance.');

        return $rows;
    }

    private function state(string $html): array
    {
        if (! preg_match('~<script[^>]+type="application/json"[^>]+id="__JSS_STATE__"[^>]*>(.*?)</script>~si', $html, $match)) {
            throw new RuntimeException('Etihad Arena page state is unavailable.');
        }
        $state = json_decode($match[1], true, 64, JSON_THROW_ON_ERROR);
        if (! is_array($state)) throw new RuntimeException('Etihad Arena page state is invalid.');

        return $state;
    }

    private function eventDetails(mixed $node, array &$found): void
    {
        if (! is_array($node) || count($found) > 1) return;
        if (isset($node['eventDetail']) && is_array($node['eventDetail'])) $found[] = $node['eventDetail'];
        foreach ($node as $child) if (is_array($child)) $this->eventDetails($child, $found);
    }

    private function sameTitle(string $card, string $detail, string $year): bool
    {
        $clean = static fn (string $value): string => mb_strtolower(trim((string) preg_replace('/\s+/u', ' ',
            str_replace(['’', '‘', '–', '—'], ["'", "'", '-', '-'], $value))));
        $card = $clean($card);
        $detail = $clean($detail);

        return $card !== '' && ($card === $detail || $card.' '.$year === $detail);
    }

    private function assertDefinition(array $definition): void
    {
        if (($definition['url'] ?? null) !== self::URL
            || ($definition['allowed_hosts'] ?? null) !== [self::HOST]
            || ($definition['default_timezone'] ?? null) !== self::ZONE
            || ($definition['default_country_code'] ?? null) !== 'AE'
            || ($definition['default_city'] ?? null) !== 'Abu Dhabi'
            || ($definition['default_venue_name'] ?? null) !== 'Etihad Arena') {
            throw new RuntimeException('Etihad Arena fetch requires its reviewed venue definition.');
        }
    }

    private function issue(): void
    {
        if (count($this->issues) < 20) $this->issues[] = 'An Etihad Arena row lacks an exact future date, event poster, venue or performance time.';
    }
}
