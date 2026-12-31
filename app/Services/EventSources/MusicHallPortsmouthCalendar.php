<?php

namespace App\Services\EventSources;

use DateTimeImmutable;
use DateTimeZone;
use DOMDocument;
use DOMXPath;
use Illuminate\Support\Facades\Cache;
use RuntimeException;
use Throwable;

/** The official month index selects shows; each detail must confirm its date and physical room. */
final class MusicHallPortsmouthCalendar
{
    public const URL = 'https://www.themusichall.org/calendar/';
    private const HOST = 'www.themusichall.org';
    private const ZONE = 'America/New_York';

    private array $issues = [];

    public function __construct(private SourceUrlPolicy $urls) {}

    public function reviewIssues(): array { return array_values(array_unique($this->issues)); }

    public function fetch(array $definition, EventSourceFetcher $fetcher): string
    {
        $this->guard($definition, self::URL);
        $deadline = microtime(true) + min(20.0, max(.1, (float) ($definition['_timeout'] ?? 20)));
        $index = $fetcher->fetch([...$definition, 'format' => 'jsonld',
            '_timeout' => min(8.0, max(.1, $deadline - microtime(true)))]);
        try {
            $shows = $this->index($index);
        } catch (RuntimeException $error) {
            if ($error->getMessage() !== 'No dated official Music Hall show links were found.') throw $error;
            $shows = [];
        }
        // The default page covers one month. Near its end, the site's own
        // next-month navigation is needed to keep future performances fresh.
        // Follow only the exact next month on this verified venue origin.
        if (count($shows) < 6 && $deadline - microtime(true) > 6.5) {
            $month = (new DateTimeImmutable('first day of next month', new DateTimeZone(self::ZONE)))->format('Y-m');
            $next = self::URL.'?month='.$month;
            $xpath = $this->document($index);
            $links = $xpath->query('//section[contains(concat(" ", normalize-space(@class), " "), " navigation__month-next ")]/a[@href]');
            foreach ($links ?: [] as $link) {
                if ($link->getAttribute('href') !== $next) continue;
                $this->urls->validate($next, [self::HOST]);
                try {
                    $body = $fetcher->fetch([...$definition, 'url' => $next, 'format' => 'jsonld',
                        '_timeout' => min(5.0, max(.1, $deadline - microtime(true) - 5.0))]);
                    foreach ($this->index($body) as $show) $shows[] = $show;
                } catch (Throwable $error) {
                    if ($error instanceof SourceProviderCooldown
                        || preg_match('/Source returned HTTP (?:429|503)\b/', $error->getMessage())) throw $error;
                    if ($shows === []) throw $error;
                    $this->issues[] = 'The next official Music Hall month needs review: '.$error->getMessage();
                }
                break;
            }
        }
        if ($shows === []) throw new RuntimeException('No dated official Music Hall show links were found.');
        $ranked = [];
        foreach ($shows as $show) {
            $key = 'events:music-hall-portsmouth:v1:'.hash('sha256', $show['url']);
            $saved = Cache::get($key);
            $ranked[] = [...$show, 'cache_key' => $key, 'saved' => $saved,
                'checked_at' => is_array($saved) ? (int) ($saved['checked_at'] ?? 0) : 0];
        }
        usort($ranked, static fn ($a, $b) => [$a['checked_at'], $a['url']] <=> [$b['checked_at'], $b['url']]);
        $rows = [];
        $attempted = 0;
        foreach ($ranked as $show) {
            $saved = $show['saved'];
            if (is_array($saved) && $show['checked_at'] > time() - 86400 && is_array($saved['rows'] ?? null)) {
                array_push($rows, ...$saved['rows']);
                continue;
            }
            if ($attempted >= 6 || $deadline - microtime(true) < 2.5) continue;
            $attempted++;
            try {
                $body = $fetcher->fetch(['url' => $show['url'], 'allowed_hosts' => [self::HOST],
                    '_timeout' => min(4.0, max(.1, $deadline - microtime(true) - .2))]);
                $found = $this->detailRows($body, $show);
                array_push($rows, ...$found);
                if (($definition['_dry_run'] ?? false) !== true) {
                    Cache::put($show['cache_key'], ['checked_at' => time(), 'rows' => $found], now()->addDays(2));
                }
            } catch (Throwable $error) {
                if ($error instanceof SourceProviderCooldown
                    || preg_match('/Source returned HTTP (?:429|503)\b/', $error->getMessage())) throw $error;
                if (count($this->issues) < 20) $this->issues[] = 'One official Music Hall show needs review: '.$error->getMessage();
            }
        }
        $unique = [];
        foreach ($rows as $row) $unique[$row['id']] = $row;
        if ($unique === []) throw new RuntimeException('The Music Hall calendar has no corroborated future shows yet.');

        return json_encode(['events' => array_values($unique), 'review_issues' => $this->reviewIssues()], JSON_THROW_ON_ERROR);
    }

    public function parse(string $body, string $sourceUrl, array $defaults): array
    {
        $this->issues = [];
        $this->guard($defaults, $sourceUrl);
        $data = json_decode($body, true, 32, JSON_THROW_ON_ERROR);
        if (! is_array($data) || ! is_array($data['events'] ?? null) || ! array_is_list($data['events'])
            || count($data['events']) > 100 || ! is_array($data['review_issues'] ?? null)) {
            throw new RuntimeException('The Music Hall projection changed.');
        }
        $this->issues = array_slice(array_filter($data['review_issues'], 'is_string'), 0, 20);
        $seen = [];
        foreach ($data['events'] as $row) {
            if (! is_array($row) || ! preg_match('/^music-hall-[a-z0-9-]+-20\d{6}-\d{4}$/D', (string) ($row['id'] ?? ''))
                || isset($seen[$row['id']]) || ($row['country_code'] ?? null) !== 'US'
                || ($row['city'] ?? null) !== 'Portsmouth' || ($row['timezone'] ?? null) !== self::ZONE
                || ! in_array($row['venue_name'] ?? null, ['The Music Hall Historic Theater', 'The Music Hall Lounge'], true)
                || ! preg_match('~^https://www\.themusichall\.org/events/[a-z0-9-]+/$~D', (string) ($row['source_url'] ?? ''))
                || ! preg_match('~^https://www\.themusichall\.org/wp-content/uploads/[0-9]{4}/[0-9]{2}/[^?#]+\.(?:jpe?g|png|webp)$~iD', (string) ($row['artwork_url'] ?? ''))) {
                throw new RuntimeException('A Music Hall show lost its verified date, venue or specific art.');
            }
            $this->urls->validate($row['source_url'], [self::HOST]);
            $this->urls->validate($row['artwork_url'], [self::HOST]);
            $seen[$row['id']] = true;
        }

        return $data['events'];
    }

    private function index(string $html): array
    {
        $xpath = $this->document($html);
        $identity = false;
        foreach ($this->jsonLd($html) as $node) {
            if (($node['@type'] ?? '') === 'EntertainmentBusiness' && ($node['name'] ?? '') === 'The Music Hall'
                && ($node['address']['streetAddress'] ?? '') === '28 Chestnut Street'
                && ($node['address']['addressLocality'] ?? '') === 'Portsmouth'
                && ($node['address']['addressCountry'] ?? '') === 'US'
                && isset($node['geo']['latitude'], $node['geo']['longitude'])
                && VerifiedVenueIdentity::distance(43.0758, -70.76,
                    (float) $node['geo']['latitude'], (float) $node['geo']['longitude']) < .2) {
                $identity = true;
                break;
            }
        }
        if (! $identity) throw new RuntimeException('The official Portsmouth venue identity changed.');
        $days = $xpath->query('//div[starts-with(@id,"day-") and contains(concat(" ", normalize-space(@class), " "), " day--has-events ")]');
        if (! $days || $days->length < 1 || $days->length > 42) throw new RuntimeException('The official Music Hall month calendar changed.');
        $zone = new DateTimeZone(self::ZONE);
        $shows = [];
        foreach ($days as $day) {
            if (! preg_match('/^day-(\d{10})$/D', $day->getAttribute('id'), $timestamp)) continue;
            $date = (new DateTimeImmutable('@'.$timestamp[1]))->setTimezone($zone)->format('Y-m-d');
            if ($date < (new DateTimeImmutable('today', $zone))->format('Y-m-d')) continue;
            $entries = $xpath->query('.//li[contains(concat(" ", normalize-space(@class), " "), " event ")]', $day);
            foreach ($entries ?: [] as $entry) {
                $url = trim((string) $xpath->evaluate('string(./a[1]/@href)', $entry));
                $title = trim((string) $xpath->evaluate('string(./a[1]//p[contains(concat(" ", normalize-space(@class), " "), " event__title ")])', $entry));
                if (! preg_match('~^https://www\.themusichall\.org/events/[a-z0-9-]+/$~D', $url)
                    || $title === '' || mb_strlen($title) > 190) continue;
                $this->urls->validate($url, [self::HOST]);
                $shows[$url] ??= ['url' => $url, 'title' => $title, 'dates' => []];
                if (VerifiedVenueIdentity::name($shows[$url]['title']) !== VerifiedVenueIdentity::name($title)) continue;
                $shows[$url]['dates'][$date] = true;
            }
        }
        if ($shows === []) throw new RuntimeException('No dated official Music Hall show links were found.');
        foreach ($shows as &$show) $show['dates'] = array_keys($show['dates']);
        unset($show);

        return array_values($shows);
    }

    private function detailRows(string $html, array $show): array
    {
        $xpath = $this->document($html);
        $headings = [];
        foreach ($xpath->query('//h1') ?: [] as $heading) $headings[] = VerifiedVenueIdentity::name(trim($heading->textContent));
        if (! in_array(VerifiedVenueIdentity::name($show['title']), $headings, true)) return [];
        $slug = trim((string) parse_url($show['url'], PHP_URL_PATH), '/');
        $slug = substr($slug, strlen('events/'));
        $rows = [];
        foreach ($this->jsonLd($html) as $event) {
            if (($event['@type'] ?? '') !== 'Event'
                || VerifiedVenueIdentity::name((string) ($event['name'] ?? '')) !== VerifiedVenueIdentity::name($show['title'])) continue;
            $performances = is_array($event['subEvent'] ?? null) && $event['subEvent'] !== []
                ? $event['subEvent'] : [$event];
            foreach ($performances as $performance) {
                if (! is_array($performance) || ($performance['@type'] ?? '') !== 'Event'
                    || VerifiedVenueIdentity::name((string) ($performance['name'] ?? '')) !== VerifiedVenueIdentity::name($show['title'])) continue;
                $venue = $this->venue($performance['location'] ?? $event['location'] ?? null);
                if ($venue === null || str_contains(strtolower((string) ($performance['eventStatus'] ?? '')), 'cancel')
                    || str_contains(strtolower((string) ($performance['eventAttendanceMode'] ?? '')), 'online')) continue;
                $start = $this->time($performance['startDate'] ?? null);
                if ($start === null || ! in_array($start->format('Y-m-d'), $show['dates'], true)
                    || $start->getTimestamp() <= time() || $start->getTimestamp() > time() + 1095 * 86400) continue;
                $image = $performance['image'] ?? $event['image'] ?? null;
                if (is_array($image)) $image = $image['url'] ?? $image[0] ?? null;
                if (! is_string($image) || ! preg_match('~^https://www\.themusichall\.org/wp-content/uploads/[0-9]{4}/[0-9]{2}/[^?#]+\.(?:jpe?g|png|webp)$~iD', $image)
                    || ! EventArtwork::isSpecific($image)) continue;
                $this->urls->validate($image, [self::HOST]);
                $end = $this->time($performance['endDate'] ?? null);
                if ($end === null || $end <= $start || $end->getTimestamp() - $start->getTimestamp() > 12 * 3600) $end = null;
                $rows[] = [
                    'id' => 'music-hall-'.$slug.'-'.$start->format('Ymd-Hi'),
                    'source_url' => $show['url'], 'title' => $show['title'],
                    'start_date' => $start->format(DATE_ATOM),
                    'end_date' => $end?->format(DATE_ATOM) ?? $start->format('Y-m-d'),
                    'end_time_to_be_confirmed' => $end === null,
                    'timezone' => self::ZONE, 'location_type' => 'venue',
                    'venue_name' => $venue['name'], 'venue_address' => $venue['address'],
                    'city' => 'Portsmouth', 'country_code' => 'US',
                    'external_ticket_url' => $show['url'], 'artwork_url' => $image,
                ];
            }
        }

        return $rows;
    }

    private function venue(mixed $location): ?array
    {
        if (! is_array($location)) return null;
        $name = VerifiedVenueIdentity::name((string) ($location['name'] ?? ''));
        $address = $location['address'] ?? null;
        $street = is_array($address) ? (string) ($address['streetAddress'] ?? '') : (string) $address;
        $street = VerifiedVenueIdentity::name($street);
        if (in_array($name, ['themusichallhistorictheater', 'thehistorictheater'], true)
            && str_contains($street, '28chestnutstreet')) {
            return ['name' => 'The Music Hall Historic Theater', 'address' => '28 Chestnut Street, Portsmouth, NH 03801, United States'];
        }
        if ($name === 'themusichalllounge' && str_contains($street, '131congressstreet')) {
            return ['name' => 'The Music Hall Lounge', 'address' => '131 Congress Street, Portsmouth, NH 03801, United States'];
        }

        return null;
    }

    private function time(mixed $raw): ?DateTimeImmutable
    {
        if (! is_string($raw) || ! preg_match('/^20\d{2}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:Z|[+-]\d{2}:?\d{2})?$/D', $raw)) return null;
        $zone = new DateTimeZone(self::ZONE);
        try {
            $time = new DateTimeImmutable($raw, $zone);
            $local = $time->setTimezone($zone);
            if ($local->format('Y-m-d\TH:i:s') !== substr($raw, 0, 19)) return null;
            return $local;
        } catch (Throwable) {
            return null;
        }
    }

    private function jsonLd(string $html): array
    {
        preg_match_all('~<script\b[^>]*\btype=[\'\"]application/ld\+json[\'\"][^>]*>(.*?)</script>~is', $html, $matches);
        $nodes = [];
        foreach ($matches[1] as $text) {
            try {
                $decoded = json_decode($text, true, 32, JSON_THROW_ON_ERROR);
                if (! is_array($decoded)) continue;
                if (is_string($decoded['@type'] ?? null)) $nodes[] = $decoded;
                foreach ((array) ($decoded['@graph'] ?? []) as $node) if (is_array($node)) $nodes[] = $node;
            } catch (Throwable) {
            }
        }

        return $nodes;
    }

    private function document(string $html): DOMXPath
    {
        if (strlen($html) > EventSourceFetcher::MAX_BYTES || ! class_exists(DOMDocument::class)) {
            throw new RuntimeException('The official Music Hall page is too large or cannot be parsed.');
        }
        $before = libxml_use_internal_errors(true);
        try {
            $dom = new DOMDocument;
            if (! $dom->loadHTML('<?xml encoding="UTF-8"?>'.$html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
                throw new RuntimeException('The Music Hall page is unreadable.');
            }
            return new DOMXPath($dom);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($before);
        }
    }

    private function guard(array $definition, string $url): void
    {
        if ($url !== self::URL || ($definition['default_country_code'] ?? $definition['country_code'] ?? null) !== 'US'
            || ($definition['default_city'] ?? $definition['city'] ?? null) !== 'Portsmouth'
            || ($definition['default_timezone'] ?? $definition['timezone'] ?? null) !== self::ZONE
            || ($definition['verified_venue_identity']['name'] ?? null) !== 'The Music Hall'
            || ($definition['allowed_hosts'] ?? null) !== [self::HOST]) {
            throw new RuntimeException('The reviewed Portsmouth venue source identity changed.');
        }
    }
}
