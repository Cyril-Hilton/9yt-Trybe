<?php

namespace App\Services\EventSources;

use DateTimeImmutable;
use DateTimeZone;
use RuntimeException;
use Throwable;

/** First-party Melkweg agenda, joined to exact on-site room and start evidence. */
final class MelkwegAmsterdamCalendar
{
    public const URL = 'https://www.melkweg.nl/en/agenda/?direct=true';
    private const CURSOR = 'events:melkweg-amsterdam:cursor:v1';
    private const MAX_DETAILS = 8;
    private const MAIN_ADDRESS = 'Lijnbaansgracht 234a, 1017 PH Amsterdam';
    private const ANN_ADDRESS = 'Lijnbaansgracht 238, 1017 PH Amsterdam';
    private const EXPO_ADDRESS = 'Marnixstraat 409, 1017 PJ Amsterdam';
    private const ROOMS = [
        'MAX' => self::MAIN_ADDRESS, 'OZ' => self::MAIN_ADDRESS,
        'UP' => self::MAIN_ADDRESS, 'CINEMA' => self::MAIN_ADDRESS,
        'ANN / Annie' => self::ANN_ADDRESS, 'EXPO' => self::EXPO_ADDRESS,
    ];

    private array $issues = [];

    public function reviewIssues(): array { return $this->issues; }

    public function fetch(array $definition, EventSourceFetcher $fetcher): string
    {
        $this->guard($definition);
        $this->issues = [];
        $deadline = microtime(true) + min(20.0, max(1.0, (float) ($definition['_timeout'] ?? 20)));
        $index = $fetcher->fetch(['url' => self::URL, 'allowed_hosts' => ['www.melkweg.nl'],
            'format' => 'jsonld', '_timeout' => min(7.0, max(.2, $deadline - microtime(true) - 1))]);
        if (trim($index) === '') {
            throw new RuntimeException('Melkweg official agenda returned an empty response; no events were verified.');
        }
        $cards = $this->cards($index);
        $offset = ($definition['_dry_run'] ?? false) ? 0 : (int) app(SourceRefreshCheckpoint::class)->get(self::CURSOR, 0);
        $offset %= count($cards);
        $details = [];
        $attempted = 0;
        for ($i = 0; $i < min(self::MAX_DETAILS, count($cards)); $i++) {
            if ($deadline - microtime(true) < 1.5) break;
            $card = $cards[($offset + $i) % count($cards)];
            $attempted++;
            try {
                $details[$card['url']] = $fetcher->fetch(['url' => $card['url'],
                    'allowed_hosts' => ['www.melkweg.nl'], 'format' => 'jsonld',
                    '_timeout' => min(3.0, max(.2, $deadline - microtime(true) - .2))]);
            } catch (Throwable $error) {
                if ($error instanceof SourceProviderCooldown || preg_match('/HTTP (?:429|503)\b/', $error->getMessage())) throw $error;
                $this->issues[] = 'Melkweg event detail unavailable: '.$card['url'];
            }
        }
        if (! ($definition['_dry_run'] ?? false)) {
            app(SourceRefreshCheckpoint::class)->put(self::CURSOR,
                ($offset + max(1, $attempted)) % count($cards), now()->addDays(30)->timestamp);
        }
        $fetchIssues = $this->issues;
        $rows = $this->fromPages($index, $details);
        $this->issues = array_slice(array_merge($fetchIssues, $this->issues), 0, 20);
        if ($rows === []) $this->issues[] = 'No complete on-site future Melkweg event in this bounded batch.';
        return json_encode(['events' => $rows, 'review_issues' => $this->issues], JSON_THROW_ON_ERROR);
    }

    /** Pure projection for fake-HTTP tests and no-write live previews. */
    public function fromPages(string $index, array $details, ?DateTimeImmutable $reference = null): array
    {
        $this->issues = [];
        $now = $reference ?? new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $rows = [];
        foreach ($this->cards($index, $now) as $card) {
            if (! isset($details[$card['url']])) continue;
            try {
                $row = $this->event($details[$card['url']], $card);
                $rows[$row['id']] = $row;
            } catch (Throwable) {
                $this->issues[] = 'Melkweg listing lacks matching on-site room, time or artwork: '.$card['url'];
            }
        }
        return array_values($rows);
    }

    public function parse(string $body, string $sourceUrl, array $defaults): array
    {
        $this->guard([...$defaults, 'url' => $sourceUrl, 'format' => 'melkweg-amsterdam-public']);
        $data = json_decode($body, true, 32, JSON_THROW_ON_ERROR);
        if (! is_array($data) || ! is_array($data['events'] ?? null) || ! array_is_list($data['events'])
            || count($data['events']) > self::MAX_DETAILS || ! is_array($data['review_issues'] ?? null)) {
            throw new RuntimeException('Melkweg projection is malformed.');
        }
        $this->issues = array_slice(array_filter($data['review_issues'], 'is_string'), 0, 20);
        $seen = [];
        foreach ($data['events'] as $row) {
            if (! is_array($row)) throw new RuntimeException('Melkweg projection has a malformed row.');
            $start = $this->projectedUtc($row['start_date'] ?? '');
            $end = $this->projectedUtc($row['end_date'] ?? '');
            $url = $row['source_url'] ?? null;
            $room = $row['venue_name'] ?? '';
            $id = 'melkweg-'.substr(hash('sha256', $url.'|'.$start?->format('Y-m-d\TH:i:s\Z')), 0, 40);
            if (! $this->detailUrl($url) || ! $this->image($row['artwork_url'] ?? null)
                || $start === null || $end === null || $end <= $start || $end > $start->modify('+14 hours')
                || ($row['id'] ?? null) !== $id || isset($seen[$id])
                || ! is_string($row['title'] ?? null) || trim($row['title']) === '' || mb_strlen($row['title']) > 191
                || ! $this->roomAddressMatches($room, $row['venue_address'] ?? null)
                || ($row['city'] ?? null) !== 'Amsterdam' || ($row['country_code'] ?? null) !== 'NL'
                || ($row['timezone'] ?? null) !== 'Europe/Amsterdam'
                || ($row['event_status'] ?? null) !== 'scheduled'
                || ($row['external_ticket_url'] ?? null) !== null) {
                throw new RuntimeException('Melkweg projection lost corroborated on-site event evidence.');
            }
            $seen[$id] = true;
        }
        return $data['events'];
    }

    private function cards(string $html, ?DateTimeImmutable $now = null): array
    {
        if (strlen($html) > EventSourceFetcher::MAX_BYTES) throw new RuntimeException('Melkweg agenda exceeded source size limit.');
        $page = $this->nextData($html);
        if (($page['attributes']['template'] ?? null) !== 'agenda'
            || ($page['attributes']['url'] ?? null) !== '/en/agenda') {
            throw new RuntimeException('Melkweg official agenda identity changed.');
        }
        $events = null;
        foreach (($page['attributes']['content'] ?? []) as $section) {
            if (($section['layout'] ?? null) === 'agenda') $events = $section['attributes']['initialEvents'] ?? null;
        }
        if (! is_array($events) || ! array_is_list($events) || count($events) < 1 || count($events) > 500) {
            throw new RuntimeException('Melkweg official agenda records changed.');
        }
        $now ??= new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $cards = [];
        foreach ($events as $event) {
            $a = $event['attributes'] ?? [];
            $start = $this->utc($a['startDate'] ?? null);
            $end = $this->utc($a['endDate'] ?? null);
            $url = 'https://www.melkweg.nl'.($a['url'] ?? '').'/';
            $image = $a['media']['featuredImage'][0]['filename'] ?? null;
            $title = trim((string) ($a['name'] ?? ''));
            if (($event['type'] ?? null) !== 'events' || ! preg_match('/^\d+$/D', (string) ($event['id'] ?? ''))
                || ! $this->detailUrl($url) || ! $this->image($image)
                || $title === '' || mb_strlen($title) > 191
                || ! in_array($a['profile'] ?? null, ['Clubnacht', 'Concert', 'Film', 'Theater', 'Festival', 'Dans'], true)
                || ($a['isPublished'] ?? false) !== true || ($a['isCancelled'] ?? true) !== false
                || ($a['isMovedToNewDate'] ?? true) !== false || ($a['isPrivateEvent'] ?? true) !== false
                || $start === null || $end === null || $start <= $now || $start > $now->modify('+730 days')
                || $end <= $start || $end > $start->modify('+14 hours')
                || ($a['startTime'] ?? null) !== ($a['startDate'] ?? null)) continue;
            $cards[$url] = ['url' => $url, 'title' => $title, 'start' => $start,
                'end' => $end, 'image' => $image];
        }
        if ($cards === []) throw new RuntimeException('No exact future Melkweg agenda sessions were corroborated.');
        return array_values($cards);
    }

    private function event(string $html, array $card): array
    {
        if (strlen($html) > EventSourceFetcher::MAX_BYTES
            || ! preg_match('~<meta property="og:image" content="([^"]+)"~', $html, $ogImage)
            || $ogImage[1] !== $card['image']) throw new RuntimeException('Melkweg detail artwork differs.');
        $page = $this->nextData($html);
        $a = $page['attributes'] ?? [];
        if (($a['template'] ?? null) !== 'event'
            || 'https://www.melkweg.nl'.($a['url'] ?? '').'/' !== $card['url']
            || ($a['title'] ?? null) !== $card['title']) throw new RuntimeException('Melkweg event detail identity differs.');
        $meta = null;
        foreach (($a['content'] ?? []) as $section) {
            if (($section['layout'] ?? null) === 'event_info') $meta = $section['attributes']['metadata'] ?? null;
        }
        if (! is_array($meta) || ($meta['name'] ?? null) !== $card['title']
            || ($meta['starttime'] ?? null) !== $card['start']->format('Y-m-d\TH:i:s.000000\Z')
            || ! is_array($meta['locations'] ?? null) || $meta['locations'] === []) {
            throw new RuntimeException('Melkweg event time or on-site room differs.');
        }
        $rooms = array_values(array_unique($meta['locations']));
        $addresses = [];
        foreach ($rooms as $room) {
            if (! is_string($room) || ! isset(self::ROOMS[$room])) throw new RuntimeException('Melkweg event room is not verified on site.');
            $addresses[self::ROOMS[$room]] = true;
        }
        if (count($addresses) !== 1) throw new RuntimeException('Melkweg event spans different site addresses.');
        $venue = 'Melkweg - '.implode(' / ', $rooms);
        if (mb_strlen($venue) > 191) throw new RuntimeException('Melkweg room list is too long.');
        $start = $card['start']->format('Y-m-d\TH:i:s\Z');
        $end = $card['end']->format('Y-m-d\TH:i:s\Z');
        return ['id' => 'melkweg-'.substr(hash('sha256', $card['url'].'|'.$start), 0, 40),
            'source_url' => $card['url'], 'title' => $card['title'],
            'start_date' => $start, 'end_date' => $end, 'timezone' => 'Europe/Amsterdam',
            'location_type' => 'venue', 'venue_name' => $venue,
            'venue_address' => array_key_first($addresses), 'city' => 'Amsterdam',
            'country_code' => 'NL', 'event_status' => 'scheduled',
            'artwork_url' => $card['image'], 'external_ticket_url' => null,
            'summary' => $card['title'].' at '.$venue.'.'];
    }

    private function nextData(string $html): array
    {
        if (! preg_match('~<script id="__NEXT_DATA__" type="application/json">(.*?)</script>~s', $html, $match)) {
            throw new RuntimeException('Melkweg publisher data is missing.');
        }
        $data = json_decode($match[1], true, 128, JSON_THROW_ON_ERROR);
        $page = $data['props']['pageProps']['pageData'] ?? null;
        if (! is_array($page) || ($page['type'] ?? null) !== 'pages') {
            throw new RuntimeException('Melkweg publisher page identity changed.');
        }
        return $page;
    }

    private function utc(mixed $value): ?DateTimeImmutable
    {
        if (! is_string($value) || ! preg_match('/^20\d{2}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.000000Z$/D', $value)) return null;
        try { $date = new DateTimeImmutable($value); } catch (Throwable) { return null; }
        return $date->format('Y-m-d\TH:i:s.000000\Z') === $value ? $date : null;
    }

    /** The bounded projection omits the publisher's all-zero microseconds. */
    private function projectedUtc(mixed $value): ?DateTimeImmutable
    {
        if (! is_string($value) || ! preg_match('/^20\d{2}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/D', $value)) return null;
        try { $date = new DateTimeImmutable($value); } catch (Throwable) { return null; }
        return $date->format('Y-m-d\TH:i:s\Z') === $value ? $date : null;
    }

    private function detailUrl(mixed $url): bool
    {
        return is_string($url) && preg_match('~^https://www\.melkweg\.nl/en/agenda/[a-z0-9-]+/$~D', $url) === 1;
    }

    private function image(mixed $url): bool
    {
        return is_string($url) && preg_match('~^https://assets\.melkweg\.nl/eventpages/[a-f0-9-]{36}/[^?\s<>"\x27]+\.(?:jpe?g|png|webp|avif)$~iD', $url) === 1;
    }

    private function roomAddressMatches(mixed $venue, mixed $address): bool
    {
        if (! is_string($venue) || ! is_string($address) || ! str_starts_with($venue, 'Melkweg - ')) return false;
        $rooms = substr($venue, strlen('Melkweg - '));
        if ($rooms === 'ANN / Annie') return $address === self::ANN_ADDRESS;
        if ($rooms === 'EXPO') return $address === self::EXPO_ADDRESS;
        $parts = explode(' / ', $rooms);
        return $address === self::MAIN_ADDRESS && count($parts) <= 4 && count($parts) === count(array_unique($parts))
            && array_diff($parts, ['MAX', 'OZ', 'UP', 'CINEMA']) === [];
    }

    private function guard(array $definition): void
    {
        if (($definition['url'] ?? null) !== self::URL
            || ($definition['format'] ?? null) !== 'melkweg-amsterdam-public') {
            throw new RuntimeException('Melkweg reader accepts only its reviewed official agenda.');
        }
    }
}
