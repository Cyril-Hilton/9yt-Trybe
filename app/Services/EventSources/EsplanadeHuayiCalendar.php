<?php

namespace App\Services\EventSources;

use DateTimeImmutable;
use DateTimeZone;
use RuntimeException;
use Throwable;

/** A bounded join of Esplanade's Huayi 2027 listing and its own show schedules. */
final class EsplanadeHuayiCalendar
{
    public const URL = 'https://www.esplanade.com/en/whats-on/festivals-and-series/huayi-chinese-festival-of-arts/2027';
    public const ADDRESS = '1 Esplanade Drive, Singapore 038981';
    private const PATH = '/en/whats-on/festivals-and-series/huayi-chinese-festival-of-arts/2027/';
    private const IMAGE_PREFIX = 'https://edge.sitecorecloud.io/theesplanad5789-esplanade9e9b-prod2dbd-27bc/media/project/esplanade/images/whats-on/festival-and-series/2027/huayi/events/';
    private const CURSOR = 'events:esplanade-huayi-2027:cursor:v1';
    private const MAX_DETAILS = 4;

    private array $issues = [];

    public function reviewIssues(): array { return $this->issues; }

    public function fetch(array $definition, EventSourceFetcher $fetcher): string
    {
        $this->issues = [];
        $this->guard($definition);
        $deadline = microtime(true) + min(20.0, max(1.0, (float) ($definition['_timeout'] ?? 20)));
        $index = $fetcher->fetch(['url' => self::URL, 'allowed_hosts' => ['www.esplanade.com'],
            'format' => 'jsonld', '_timeout' => min(7.0, max(.2, $deadline - microtime(true) - 1))]);
        $cards = $this->cards($index);
        $offset = ($definition['_dry_run'] ?? false) ? 0 : (int) app(SourceRefreshCheckpoint::class)->get(self::CURSOR, 0);
        $offset = $offset % count($cards);
        $details = [];
        $attempted = 0;
        for ($i = 0; $i < min(self::MAX_DETAILS, count($cards)); $i++) {
            if ($deadline - microtime(true) < 1.5) break;
            $card = $cards[($offset + $i) % count($cards)];
            $attempted++;
            try {
                $details[$card['source_url']] = $fetcher->fetch([
                    'url' => $card['source_url'], 'allowed_hosts' => ['www.esplanade.com'],
                    'format' => 'jsonld', '_timeout' => min(3.0, max(.2, $deadline - microtime(true) - .2)),
                ]);
            } catch (Throwable $error) {
                if ($error instanceof SourceProviderCooldown || preg_match('/HTTP (?:429|503)\b/', $error->getMessage())) throw $error;
                $this->issue('Official Huayi show detail unavailable: '.$card['source_url']);
            }
        }
        if (! ($definition['_dry_run'] ?? false)) {
            app(SourceRefreshCheckpoint::class)->put(self::CURSOR,
                ($offset + max(1, $attempted)) % count($cards), now()->addDays(30)->timestamp);
        }
        $fetchIssues = $this->issues;
        $rows = $this->fromPages($index, $details);
        $this->issues = array_slice(array_merge($fetchIssues, $this->issues), 0, 20);
        if ($rows === []) throw new RuntimeException('No corroborated future Huayi sessions in this bounded batch.');

        return json_encode(['events' => $rows, 'review_issues' => $this->issues], JSON_THROW_ON_ERROR);
    }

    /** Pure page join also used by fake-HTTP tests. */
    public function fromPages(string $index, array $details, ?DateTimeImmutable $reference = null): array
    {
        $this->issues = [];
        $rows = [];
        $now = $reference ?? new DateTimeImmutable('now', new DateTimeZone('UTC'));
        foreach ($this->cards($index) as $card) {
            if (! isset($details[$card['source_url']])) continue;
            try {
                foreach ($this->sessions($details[$card['source_url']], $card, $now) as $row) {
                    $rows[$row['id']] = $row;
                }
            } catch (Throwable $error) {
                $this->issue('Huayi listing/detail mismatch: '.$card['source_url'].' ('.$error->getMessage().')');
            }
        }
        return array_values($rows);
    }

    public function parse(string $body, string $sourceUrl, array $defaults): array
    {
        $this->guard(['url' => $sourceUrl, ...$defaults]);
        $data = json_decode($body, true, 32, JSON_THROW_ON_ERROR);
        if (! is_array($data) || ! is_array($data['events'] ?? null) || ! array_is_list($data['events'])
            || count($data['events']) > 120 || ! is_array($data['review_issues'] ?? null)) {
            throw new RuntimeException('Huayi projection is malformed.');
        }
        $this->issues = array_slice(array_filter($data['review_issues'], 'is_string'), 0, 20);
        $seen = [];
        foreach ($data['events'] as $row) {
            if (! is_array($row)) throw new RuntimeException('Huayi projection contains a malformed session.');
            $url = (string) ($row['source_url'] ?? '');
            $start = $this->instant((string) ($row['start_date'] ?? ''));
            $end = $this->instant((string) ($row['end_date'] ?? ''));
            $id = 'esplanade-'.substr(hash('sha256', $url.'|'.$start?->format('Y-m-d\TH:i:s\Z')), 0, 40);
            if (! $this->detailUrl($url) || ! $this->image((string) ($row['artwork_url'] ?? ''))
                || $start === null || $end === null || $end <= $start || $end > $start->modify('+12 hours')
                || $start->setTimezone(new DateTimeZone('Asia/Singapore'))->format('Y-m-d') < '2027-02-19'
                || $start->setTimezone(new DateTimeZone('Asia/Singapore'))->format('Y-m-d') > '2027-02-28'
                || ($row['id'] ?? null) !== $id || isset($seen[$id])
                || ! $this->venue((string) ($row['venue_name'] ?? ''))
                || ($row['venue_address'] ?? null) !== self::ADDRESS
                || ($row['city'] ?? null) !== 'Singapore' || ($row['country_code'] ?? null) !== 'SG'
                || ($row['timezone'] ?? null) !== 'Asia/Singapore'
                || ($row['external_ticket_url'] ?? null) !== null
                || ! is_string($row['title'] ?? null) || trim($row['title']) === ''
                || mb_strlen($row['title']) > 191) {
                throw new RuntimeException('Huayi projection lost a corroborated timed session.');
            }
            $seen[$id] = true;
        }
        return $data['events'];
    }

    private function cards(string $html): array
    {
        $props = $this->page($html);
        $route = $props['page']['layout']['sitecore']['route'] ?? null;
        if (($route['name'] ?? null) !== '2027'
            || ($props['_source_path'] ?? null) !== ['_site_espweb', 'whats-on', 'festivals-and-series', 'huayi-chinese-festival-of-arts', '2027']
            || ($route['fields']['Page Title']['value'] ?? null) !== 'Huayi – Chinese Festival of Arts 2027') {
            throw new RuntimeException('The official Huayi 2027 index identity changed.');
        }
        $feeds = [];
        foreach ($props['componentProps'] ?? [] as $component) {
            if (isset($component['eventsData']['events'])) $feeds[] = $component['eventsData'];
        }
        if (count($feeds) !== 1 || ! is_array($feeds[0]['events']) || ! array_is_list($feeds[0]['events'])
            || count($feeds[0]['events']) < 1 || count($feeds[0]['events']) > 30
            || ($feeds[0]['page'] ?? null) !== 1
            || ! in_array($feeds[0]['totalPages'] ?? null, [1, 2, 3], true)
            || ($feeds[0]['total'] ?? null) !== count($feeds[0]['events'])) {
            throw new RuntimeException('Huayi listing changed or has unreviewed pagination.');
        }
        $cards = [];
        foreach ($feeds[0]['events'] as $card) {
            $path = $card['url'] ?? null;
            $image = $card['image'] ?? null;
            $title = $card['title'] ?? null;
            $start = $this->instant((string) ($card['startDate'] ?? ''));
            if (! is_string($path) || ! str_starts_with($path, self::PATH)
                || ! $this->detailUrl('https://www.esplanade.com'.$path)
                || ! is_string($title) || trim($title) === '' || mb_strlen($title) > 191
                || ! is_string($image) || ! $this->image($image)
                || $start === null || ! is_array($card['venueTagKeys'] ?? null)
                || count($card['venueTagKeys']) !== 1 || ! is_string($card['venueTagKeys'][0])) {
                $this->issue('One Huayi index card lacks a bounded title, schedule, venue or first-party image.');
                continue;
            }
            $url = 'https://www.esplanade.com'.$path;
            $cards[$url] = ['source_url' => $url, 'title' => trim($title), 'image' => $image,
                'first_start' => $start, 'venue_key' => strtolower($card['venueTagKeys'][0])];
        }
        if ($cards === []) throw new RuntimeException('Huayi listing has no complete first-party cards.');
        return array_values($cards);
    }

    private function sessions(string $html, array $card, DateTimeImmutable $now): array
    {
        $props = $this->page($html);
        $route = $props['page']['layout']['sitecore']['route'] ?? [];
        $query = $props['page']['layout']['sitecore']['route']['fields'] ?? [];
        $title = $query['Page Title']['value'] ?? null;
        $image = $query['Page Thumbnail Image']['value']['src'] ?? null;
        $venueTag = $query['Default Venue Name Display Tag'][0] ?? [];
        $venue = $venueTag['fields']['Default Venue Name Title']['value'] ?? null;
        $venueKey = strtolower((string) ($venueTag['fields']['Default Venue Name Tag Key']['value'] ?? ''));
        if ($title !== $card['title'] || ! is_string($image)
            || strtok($image, '?') !== $card['image'] || $venueKey !== $card['venue_key']
            || ! is_string($venue) || ! $this->venue($venue)
            || ! is_string($route['published'] ?? null)
            || ($query['Festival And Series Name']['value'] ?? null) !== 'Huayi - Chinese Festival of Arts'
            || ($props['_source_path'] ?? null) !== array_merge(
                ['_site_espweb', 'whats-on', 'festivals-and-series', 'huayi-chinese-festival-of-arts', '2027'],
                [substr($card['source_url'], strrpos($card['source_url'], '/') + 1)])) {
            throw new RuntimeException('title, image, venue or published state differs');
        }
        $contents = [];
        foreach ($props['componentProps'] ?? [] as $component) {
            $content = $component['fields']['content'] ?? null;
            if (isset($content['DateScheduleByDays'])) $contents[] = $content;
        }
        if (count($contents) !== 1 || ($contents[0]['EventTitle'] ?? null) !== $title
            || ! is_array($contents[0]['DateScheduleByDays'])) {
            throw new RuntimeException('show schedule changed');
        }
        $days = $contents[0]['DateScheduleByDays'];
        if (count($days) < 1 || count($days) > 12) throw new RuntimeException('show schedule exceeded its bound');
        $rows = [];
        $first = null;
        foreach ($days as $date => $performances) {
            if (! preg_match('/^2027-02-(?:19|2[0-8])$/D', (string) $date)
                || ! is_array($performances) || count($performances) > 8) {
                throw new RuntimeException('show date or session count changed');
            }
            foreach ($performances as $performance) {
                $start = $this->instant((string) ($performance['startDateTime'] ?? ''));
                $end = $this->instant((string) ($performance['endDateTime'] ?? ''));
                if ($start === null || $end === null || $end <= $start || $end > $start->modify('+12 hours')
                    || $start->setTimezone(new DateTimeZone('Asia/Singapore'))->format('Y-m-d') !== $date
                    || ($performance['startDate'] ?? null) !== $performance['startDateTime']
                    || ($performance['time'] ?? null) !== $start->setTimezone(new DateTimeZone('Asia/Singapore'))->format('g:i A')
                    || ($performance['venue'] ?? null) !== $venue
                    || ($performance['isAllDayWithTime'] ?? null) !== false
                    || ($performance['isAllDayNoTime'] ?? null) !== false) {
                    throw new RuntimeException('session time or venue differs');
                }
                if ($first === null || $start < $first) $first = $start;
                if ($start <= $now || $start > $now->modify('+730 days')) continue;
                $id = 'esplanade-'.substr(hash('sha256', $card['source_url'].'|'.$start->format('Y-m-d\TH:i:s\Z')), 0, 40);
                $rows[$id] = ['id' => $id, 'source_url' => $card['source_url'], 'title' => $title,
                    'start_date' => $start->format('Y-m-d\TH:i:s\Z'),
                    'end_date' => $end->format('Y-m-d\TH:i:s\Z'),
                    'timezone' => 'Asia/Singapore', 'location_type' => 'venue',
                    'venue_name' => $venue, 'venue_address' => self::ADDRESS,
                    'city' => 'Singapore', 'country_code' => 'SG', 'event_status' => 'scheduled',
                    'artwork_url' => $card['image'], 'external_ticket_url' => null,
                    'summary' => $title.' at '.$venue.'.'];
            }
        }
        if ($first === null || $first->format('Y-m-d\TH:i:s\Z') !== $card['first_start']->format('Y-m-d\TH:i:s\Z')) {
            throw new RuntimeException('the first published performance differs from its index card');
        }
        return array_values($rows);
    }

    private function page(string $html): array
    {
        if (strlen($html) > EventSourceFetcher::MAX_BYTES
            || ! preg_match('~<script\b[^>]*\bid=["\']__NEXT_DATA__["\'][^>]*>(.*?)</script>~si', $html, $match)) {
            throw new RuntimeException('Official Esplanade page lacks bounded published data.');
        }
        $data = json_decode($match[1], true, 64, JSON_THROW_ON_ERROR);
        $props = $data['props']['pageProps'] ?? null;
        if (! is_array($props) || ! is_array($props['componentProps'] ?? null)) {
            throw new RuntimeException('Official Esplanade page data changed.');
        }
        $props['_source_path'] = $data['query']['path'] ?? null;
        return $props;
    }

    private function instant(string $value): ?DateTimeImmutable
    {
        if (! preg_match('/^20\d{2}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/D', $value)) return null;
        try { $date = new DateTimeImmutable($value); }
        catch (Throwable) { return null; }
        return $date->format('Y-m-d\TH:i:s\Z') === $value ? $date : null;
    }

    private function detailUrl(string $url): bool
    {
        return preg_match('~^https://www\.esplanade\.com'.preg_quote(self::PATH, '~').'[a-z0-9-]+$~D', $url) === 1;
    }

    private function image(string $url): bool
    {
        return preg_match('~^'.preg_quote(self::IMAGE_PREFIX, '~').'[a-z0-9][a-z0-9._-]*\.(?:jpe?g|png|webp)$~iD', $url) === 1;
    }

    private function venue(string $name): bool
    {
        return preg_match('/^(?:Esplanade (?:Theatre|Concert Hall|Annexe Studio|Recital Studio|Theatre Studio|Outdoor Theatre)|Singtel Waterfront Theatre at Esplanade)$/D', $name) === 1;
    }

    private function guard(array $definition): void
    {
        if (($definition['url'] ?? null) !== self::URL
            || (isset($definition['default_timezone']) && $definition['default_timezone'] !== 'Asia/Singapore')
            || (isset($definition['default_country_code']) && $definition['default_country_code'] !== 'SG')) {
            throw new RuntimeException('Esplanade Huayi source identity changed.');
        }
    }

    private function issue(string $message): void
    {
        if (count($this->issues) < 20) $this->issues[] = $message;
    }
}
