<?php

namespace App\Services\EventSources;

use DateTimeImmutable;
use DateTimeZone;
use DOMDocument;
use DOMElement;
use DOMXPath;
use RuntimeException;
use Throwable;

/** Official Haus Beda cards joined to their linked, same-host iCalendar files. */
final class HausBedaCalendar
{
    public const URL = 'https://www.haus-beda.de/kalender/';
    private const CURSOR = 'events:haus-beda-calendar:cursor:v1';
    private const MAX_DETAILS = 4;
    private const ADDRESS = 'Bedaplatz 1, 54634 Bitburg';
    private const ROOMS = ['Festsaal', 'Neue Galerie', 'Museum Fritz von Wille'];

    private array $issues = [];

    public function reviewIssues(): array { return $this->issues; }

    public function fetch(array $definition, EventSourceFetcher $fetcher): string
    {
        $this->guard($definition);
        $this->issues = [];
        $deadline = microtime(true) + min(20.0, max(1.0, (float) ($definition['_timeout'] ?? 20)));
        $index = $fetcher->fetch(['url' => self::URL, 'allowed_hosts' => ['www.haus-beda.de'],
            'format' => 'jsonld', '_timeout' => min(7.0, max(.2, $deadline - microtime(true) - 1))]);
        $cards = $this->cards($index);
        $offset = ($definition['_dry_run'] ?? false) ? 0 : (int) app(SourceRefreshCheckpoint::class)->get(self::CURSOR, 0);
        $offset %= count($cards);
        $details = [];
        $attempted = 0;
        for ($i = 0; $i < min(self::MAX_DETAILS, count($cards)); $i++) {
            if ($deadline - microtime(true) < 1.2) break;
            $card = $cards[($offset + $i) % count($cards)];
            $attempted++;
            try {
                $details[$card['ical_url']] = $fetcher->fetch(['url' => $card['ical_url'],
                    'allowed_hosts' => ['www.haus-beda.de'], 'format' => 'ics',
                    '_timeout' => min(2.5, max(.2, $deadline - microtime(true) - .2))]);
            } catch (Throwable $error) {
                if ($error instanceof SourceProviderCooldown || preg_match('/HTTP (?:429|503)\b/', $error->getMessage())) throw $error;
                $this->issues[] = 'Haus Beda calendar file unavailable: '.$card['ical_url'];
            }
        }
        if (! ($definition['_dry_run'] ?? false)) {
            app(SourceRefreshCheckpoint::class)->put(self::CURSOR,
                ($offset + max(1, $attempted)) % count($cards), now()->addDays(30)->timestamp);
        }
        $fetchIssues = $this->issues;
        $rows = $this->fromPages($index, $details);
        $this->issues = array_slice(array_merge($fetchIssues, $this->issues), 0, 20);
        if ($rows === []) throw new RuntimeException('No complete future Haus Beda event survived its official calendar and linked iCalendar files.');

        return json_encode(['events' => $rows, 'review_issues' => $this->issues], JSON_THROW_ON_ERROR);
    }

    /** A pure join for no-write previews and fake-HTTP checks. */
    public function fromPages(string $index, array $details, ?DateTimeImmutable $reference = null): array
    {
        $this->issues = [];
        $now = $reference ?? new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $rows = [];
        foreach ($this->cards($index) as $card) {
            if (! isset($details[$card['ical_url']])) continue;
            try {
                $row = $this->session($details[$card['ical_url']], $card, $now);
                if ($row !== null) $rows[$row['id']] = $row;
            } catch (Throwable) {
                $this->issues[] = 'Haus Beda card and linked calendar file do not establish one matching timed event: '.$card['ical_url'];
            }
        }

        return array_values($rows);
    }

    public function parse(string $body, string $sourceUrl, array $defaults): array
    {
        $this->guard([...$defaults, 'url' => $sourceUrl, 'format' => 'haus-beda-public']);
        $data = json_decode($body, true, 32, JSON_THROW_ON_ERROR);
        if (! is_array($data) || ! is_array($data['events'] ?? null) || ! array_is_list($data['events'])
            || count($data['events']) > self::MAX_DETAILS || ! is_array($data['review_issues'] ?? null)) {
            throw new RuntimeException('Haus Beda projection is malformed.');
        }
        $this->issues = array_slice(array_filter($data['review_issues'], 'is_string'), 0, 20);
        $seen = [];
        foreach ($data['events'] as $row) {
            if (! is_array($row)) throw new RuntimeException('Haus Beda projection has a malformed row.');
            $start = $this->utc($row['start_date'] ?? null);
            $end = $this->utc($row['end_date'] ?? null);
            $uid = $row['ical_uid'] ?? null;
            if (! is_string($uid) || ! preg_match('/^[a-f0-9]{32}$/D', $uid)
                || $start === null || $end === null || $end <= $start || $end > $start->modify('+5 hours')
                || ($row['id'] ?? null) !== $this->id($uid, $start)
                || isset($seen[$uid]) || ($row['source_url'] ?? null) !== self::URL
                || ! $this->artwork($row['artwork_url'] ?? null)
                || ! is_string($row['title'] ?? null) || trim($row['title']) === '' || mb_strlen($row['title']) > 191
                || ! in_array($row['venue_room'] ?? null, self::ROOMS, true)
                || ($row['venue_name'] ?? null) !== 'Haus Beda' || ($row['venue_address'] ?? null) !== self::ADDRESS
                || ($row['city'] ?? null) !== 'Bitburg' || ($row['country_code'] ?? null) !== 'DE'
                || ($row['timezone'] ?? null) !== 'Europe/Berlin'
                || ($row['event_status'] ?? null) !== 'scheduled'
                || ($row['external_ticket_url'] ?? null) !== null) {
                throw new RuntimeException('Haus Beda projection lost its corroborated event.');
            }
            $seen[$uid] = true;
        }

        return $data['events'];
    }

    private function cards(string $html): array
    {
        if (strlen($html) > EventSourceFetcher::MAX_BYTES || ! class_exists(DOMDocument::class)) {
            throw new RuntimeException('Haus Beda official calendar cannot be read safely.');
        }
        $dom = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        try {
            if (! $dom->loadHTML($html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
                throw new RuntimeException('Haus Beda official calendar is malformed.');
            }
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
        $xpath = new DOMXPath($dom);
        if ($xpath->query('//link[@rel="canonical" and @href="'.self::URL.'"]')->length !== 1) {
            throw new RuntimeException('Haus Beda official calendar identity changed.');
        }
        $nodes = $xpath->query('//div[contains(concat(" ", normalize-space(@class), " "), " event-block ") and contains(concat(" ", normalize-space(@class), " "), " jsFilterBlock ")]');
        if ($nodes === false || $nodes->length === 0 || $nodes->length > 120) {
            throw new RuntimeException('Haus Beda official event cards changed.');
        }
        $cards = [];
        foreach ($nodes as $node) {
            if (! $node instanceof DOMElement) continue;
            $date = $this->one($xpath, './/div[contains(@class,"event-block__date")]', $node);
            $title = $this->one($xpath, './/div[contains(@class,"event-block__title")]', $node);
            $room = $this->one($xpath, './/div[contains(@class,"event-block__position")]', $node);
            $ics = $xpath->query('.//div[contains(@class,"event-block__ical")]//a/@href', $node)?->item(0)?->nodeValue;
            $image = $xpath->query('.//div[contains(@class,"event-block__image")]//img/@src', $node)?->item(0)?->nodeValue;
            if (! is_string($date) || ! preg_match('/^(Mo|Di|Mi|Do|Fr|Sa|So)\.,\s*(\d{1,2})\.\s*(\d{1,2})\.\s*(20\d{2})\s*(\d{1,2}):(\d{2})\s*Uhr$/u', $date, $m)) {
                continue; // An exhibition span is not a single timed performance.
            }
            if (! is_string($title) || $title === '' || mb_strlen($title) > 191
                || ! in_array($room, self::ROOMS, true) || ! $this->icalUrl($ics) || ! $this->artwork($image)) {
                $this->issues[] = 'A single-date Haus Beda card lacks its official room, calendar file or artwork.';
                continue;
            }
            $cards[$ics] = ['ical_url' => $ics, 'title' => $title, 'room' => $room, 'artwork_url' => $image,
                'date' => sprintf('%04d-%02d-%02d', (int) $m[4], (int) $m[3], (int) $m[2]),
                'time' => sprintf('%02d:%02d', (int) $m[5], (int) $m[6]), 'weekday' => $m[1]];
        }
        if ($cards === []) throw new RuntimeException('No single-date Haus Beda cards link a first-party calendar file.');

        return array_values($cards);
    }

    private function session(string $ics, array $card, DateTimeImmutable $now): ?array
    {
        if (strlen($ics) > 100_000 || substr_count($ics, 'BEGIN:VEVENT') !== 1
            || str_contains($ics, 'RRULE:') || str_contains($ics, 'RECURRENCE-ID')) {
            throw new RuntimeException('A bounded single event calendar file is required.');
        }
        $ics = preg_replace('/\r?\n[ \t]/', '', $ics);
        $field = static function (string $key) use ($ics): ?string {
            return preg_match('/^'.preg_quote($key, '/').':([^\r\n]+)\r?$/m', $ics, $match) ? trim($match[1]) : null;
        };
        $uid = $field('UID');
        $summary = $field('SUMMARY');
        $start = $this->local($field('DTSTART'));
        $end = $this->local($field('DTEND'));
        if (! is_string($uid) || ! preg_match('/^[a-f0-9]{32}$/D', $uid) || ! is_string($summary)
            || $start === null || $end === null || $end <= $start || $end > $start->modify('+5 hours')
            || $end->format('Y-m-d') !== $start->format('Y-m-d')
            || $start->format('Y-m-d') !== $card['date'] || $start->format('H:i') !== $card['time']
            || ['Mo', 'Di', 'Mi', 'Do', 'Fr', 'Sa', 'So'][(int) $start->format('N') - 1] !== $card['weekday']) {
            throw new RuntimeException('Haus Beda card and iCalendar date or duration disagree.');
        }
        $title = trim(html_entity_decode(str_replace(['\\,', '\\;', '\\n', '\\N'], [',', ';', ' ', ' '], $summary), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        if (VerifiedVenueIdentity::name($title) !== VerifiedVenueIdentity::name($card['title'])) {
            throw new RuntimeException('Haus Beda card and iCalendar title disagree.');
        }
        if ($start <= $now || $start > $now->modify('+730 days')) return null;
        $startUtc = $start->setTimezone(new DateTimeZone('UTC'));
        $endUtc = $end->setTimezone(new DateTimeZone('UTC'));

        return ['id' => $this->id($uid, $startUtc), 'ical_uid' => $uid, 'source_url' => self::URL,
            'title' => $title, 'start_date' => $startUtc->format('Y-m-d\TH:i:s\Z'),
            'end_date' => $endUtc->format('Y-m-d\TH:i:s\Z'), 'timezone' => 'Europe/Berlin',
            'location_type' => 'venue', 'venue_name' => 'Haus Beda', 'venue_room' => $card['room'],
            'venue_address' => self::ADDRESS, 'city' => 'Bitburg', 'country_code' => 'DE',
            'event_status' => 'scheduled', 'artwork_url' => $card['artwork_url'],
            'external_ticket_url' => null, 'summary' => $title.' at Haus Beda, '.$card['room'].', Bitburg.'];
    }

    private function one(DOMXPath $xpath, string $query, DOMElement $node): ?string
    {
        $value = $xpath->query($query, $node)?->item(0)?->textContent;

        return is_string($value) ? trim(preg_replace('/\s+/u', ' ', $value)) : null;
    }

    private function local(?string $value): ?DateTimeImmutable
    {
        if (! is_string($value) || ! preg_match('/^20\d{6}T\d{6}$/D', $value)) return null;
        $date = DateTimeImmutable::createFromFormat('!Ymd\THis', $value, new DateTimeZone('Europe/Berlin'));

        return $date && $date->format('Ymd\THis') === $value ? $date : null;
    }

    private function utc(mixed $value): ?DateTimeImmutable
    {
        if (! is_string($value) || ! preg_match('/^20\d\d-\d\d-\d\dT\d\d:\d\d:\d\dZ$/D', $value)) return null;
        try { return new DateTimeImmutable($value); } catch (Throwable) { return null; }
    }

    private function id(string $uid, DateTimeImmutable $start): string
    {
        return 'haus-beda-'.substr(hash('sha256', $uid.'|'.$start->format('Y-m-d\TH:i:s\Z')), 0, 40);
    }

    private function icalUrl(mixed $url): bool
    {
        return is_string($url) && (bool) preg_match('~^https://www\.haus-beda\.de/wp-content/uploads/ical_files/ical_file_[a-f0-9]{32}\.ics$~D', $url);
    }

    private function artwork(mixed $url): bool
    {
        return is_string($url) && (bool) preg_match('~^https://www\.haus-beda\.de/wp-content/uploads/20\d{2}/\d{2}/[^?#]+\.(?:jpe?g|png|webp)$~iD', $url);
    }

    private function guard(array $definition): void
    {
        if (($definition['url'] ?? null) !== self::URL || ($definition['format'] ?? null) !== 'haus-beda-public'
            || ($definition['default_timezone'] ?? $definition['timezone'] ?? null) !== 'Europe/Berlin'
            || ($definition['default_country_code'] ?? $definition['country_code'] ?? null) !== 'DE'
            || ($definition['allowed_hosts'] ?? null) !== ['www.haus-beda.de']) {
            throw new RuntimeException('The official Haus Beda calendar configuration changed.');
        }
    }
}
