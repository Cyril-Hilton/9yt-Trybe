<?php

namespace App\Services\EventSources;

use DateTimeImmutable;
use DateTimeZone;
use RuntimeException;
use Throwable;

/** Bounded official Rockhal agenda joined to its published show schedules. */
final class RockhalLuxembourgCalendar
{
    public const URL = 'https://rockhal.lu/agenda-en/';
    private const CURSOR = 'events:rockhal-luxembourg:cursor:v1';
    private const ADDRESS = "5, avenue du Rock'n'Roll, L-4361 Esch-sur-Alzette, Luxembourg";
    private const MAX_DETAILS = 4;
    private array $issues = [];

    public function reviewIssues(): array { return $this->issues; }

    public function fetch(array $definition, EventSourceFetcher $fetcher): string
    {
        $this->guard($definition);
        $this->issues = [];
        $deadline = microtime(true) + min(20.0, max(1.0, (float) ($definition['_timeout'] ?? 20)));
        $index = $fetcher->fetch(['url' => self::URL, 'allowed_hosts' => ['rockhal.lu'],
            'format' => 'jsonld', '_timeout' => min(7.0, max(.2, $deadline - microtime(true) - 1))]);
        $urls = $this->links($index);
        $offset = ($definition['_dry_run'] ?? false) ? 0 : (int) app(SourceRefreshCheckpoint::class)->get(self::CURSOR, 0);
        $offset %= count($urls);
        $details = [];
        $attempted = 0;
        for ($i = 0; $i < min(self::MAX_DETAILS, count($urls)); $i++) {
            if ($deadline - microtime(true) < 1.5) break;
            $url = $urls[($offset + $i) % count($urls)];
            $attempted++;
            try {
                $details[$url] = $fetcher->fetch(['url' => $url,
                    'allowed_hosts' => ['rockhal.lu'], 'format' => 'jsonld',
                    '_timeout' => min(3.0, max(.2, $deadline - microtime(true) - .2))]);
            } catch (Throwable $error) {
                if ($error instanceof SourceProviderCooldown || preg_match('/HTTP (?:429|503)\b/', $error->getMessage())) throw $error;
                $this->issues[] = 'Rockhal show detail unavailable: '.$url;
            }
        }
        if (! ($definition['_dry_run'] ?? false)) {
            app(SourceRefreshCheckpoint::class)->put(self::CURSOR,
                ($offset + max(1, $attempted)) % count($urls), now()->addDays(30)->timestamp);
        }
        $fetchIssues = $this->issues;
        $rows = $this->fromPages($index, $details);
        $this->issues = array_slice(array_merge($fetchIssues, $this->issues), 0, 20);
        if ($rows === []) $this->issues[] = 'No complete future on-site Rockhal show in this bounded batch.';
        return json_encode(['events' => $rows, 'review_issues' => $this->issues], JSON_THROW_ON_ERROR);
    }

    public function fromPages(string $index, array $details, ?DateTimeImmutable $reference = null): array
    {
        $this->issues = [];
        $now = $reference ?? new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $rows = [];
        foreach ($this->links($index) as $url) {
            if (! isset($details[$url])) continue;
            try {
                $row = $this->show($details[$url], $url, $now);
                if ($row !== null) $rows[$row['id']] = $row;
            } catch (Throwable) {
                $this->issues[] = 'Rockhal show lacks complete on-site evidence: '.$url;
            }
        }
        return array_values($rows);
    }

    public function parse(string $body, string $sourceUrl, array $defaults): array
    {
        $this->guard([...$defaults, 'url' => $sourceUrl]);
        $data = json_decode($body, true, 32, JSON_THROW_ON_ERROR);
        if (! is_array($data) || ! is_array($data['events'] ?? null) || ! array_is_list($data['events'])
            || count($data['events']) > self::MAX_DETAILS || ! is_array($data['review_issues'] ?? null)) {
            throw new RuntimeException('Rockhal projection is malformed.');
        }
        $this->issues = array_slice(array_filter($data['review_issues'], 'is_string'), 0, 20);
        $seen = [];
        foreach ($data['events'] as $row) {
            if (! is_array($row)) throw new RuntimeException('Rockhal projection has a malformed row.');
            $url = $row['source_url'] ?? null;
            $start = $this->utc($row['start_date'] ?? null);
            $end = $this->utc($row['end_date'] ?? null);
            $id = 'rockhal-'.substr(hash('sha256', (string) $url.'|'.$start?->format('Y-m-d\TH:i:s\Z')), 0, 40);
            if (! $this->detailUrl($url) || ! $this->image($row['artwork_url'] ?? null)
                || $start === null || $end === null || $end <= $start || $end > $start->modify('+12 hours')
                || ($row['id'] ?? null) !== $id || isset($seen[$id])
                || ! is_string($row['title'] ?? null) || trim($row['title']) === '' || mb_strlen($row['title']) > 191
                || ! in_array($row['venue_name'] ?? null, ['Rockhal', 'Rockhal Club', 'Rockhal Main Hall', 'Rockhal Box'], true)
                || ($row['venue_address'] ?? null) !== self::ADDRESS
                || ($row['city'] ?? null) !== 'Esch-sur-Alzette' || ($row['country_code'] ?? null) !== 'LU'
                || ($row['timezone'] ?? null) !== 'Europe/Luxembourg'
                || ($row['event_status'] ?? null) !== 'scheduled'
                || ($row['external_ticket_url'] ?? null) !== null) {
                throw new RuntimeException('Rockhal projection lost a corroborated timed session.');
            }
            $seen[$id] = true;
        }
        return $data['events'];
    }

    private function links(string $index): array
    {
        if (strlen($index) > EventSourceFetcher::MAX_BYTES || ! str_contains($index, '<title>Agenda - Rockhal')
            || ! preg_match_all('~<a href="(https://rockhal\.lu/shows/[a-z0-9-]+/)" class="agenda-item__link"~', $index, $matches)) {
            throw new RuntimeException('Official Rockhal agenda changed.');
        }
        $urls = array_values(array_unique($matches[1]));
        if ($urls === [] || count($urls) > 150) throw new RuntimeException('Rockhal agenda exceeded its reviewed bound.');
        return $urls;
    }

    private function show(string $html, string $url, DateTimeImmutable $now): ?array
    {
        if (strlen($html) > EventSourceFetcher::MAX_BYTES
            || ! preg_match('~<link rel="canonical" href="([^"]+)"~', $html, $canonical)
            || $canonical[1] !== $url
            || ! preg_match_all('~<script[^>]*type=["\']application/ld\+json["\'][^>]*>(.*?)</script>~s', $html, $scripts)
            || ! preg_match('~<span>Venue:</span>\s*([^<]+)<br~', $html, $visibleVenue)) {
            throw new RuntimeException('Official Rockhal show identity changed.');
        }
        $events = [];
        foreach ($scripts[1] as $script) {
            $data = json_decode($script, true, 64, JSON_THROW_ON_ERROR);
            if (($data['@type'] ?? null) === 'Event') $events[] = $data;
        }
        if (count($events) !== 1) throw new RuntimeException('Rockhal detail has no unique Event schedule.');
        $event = $events[0];
        $place = $event['location'] ?? [];
        $address = $place['address'] ?? [];
        $venue = trim(html_entity_decode($visibleVenue[1], ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        $artwork = $event['image'][0] ?? null;
        $ticket = $event['offers']['url'] ?? null;
        if (! in_array($venue, ['Rockhal', 'Rockhal Club', 'Rockhal Main Hall', 'Rockhal Box'], true)
            || ($place['name'] ?? null) !== 'Rockhal'
            || ($address['streetAddress'] ?? null) !== "5, avenue du Rock'n'Roll"
            || ($address['postalCode'] ?? null) !== '4361'
            || ($address['addressLocality'] ?? null) !== 'Esch-sur-Alzette'
            || ($event['organizer']['name'] ?? null) !== 'Rockhal'
            || ($event['eventStatus'] ?? null) !== 'https://schema.org/EventScheduled'
            || ($event['eventAttendanceMode'] ?? null) !== 'https://schema.org/OfflineEventAttendanceMode'
            || ! is_string($event['name'] ?? null) || trim($event['name']) === '' || mb_strlen($event['name']) > 191
            || ! $this->image($artwork)
            || ! is_string($ticket)
            || ! preg_match('~^https://apps\.ticketmatic\.com/widgets/rockhal/addtickets\?~', $ticket)
            || ! preg_match('~/events/(\d+)/image\.~', $artwork, $artworkId)
            || ! preg_match('/(?:\?|&)event=(\d+)(?:&|$)/', $ticket, $ticketId)
            || $artworkId[1] !== $ticketId[1]) {
            throw new RuntimeException('Rockhal detail lacks matching venue, promoter or event-specific artwork.');
        }
        $start = $this->local($event['startDate'] ?? null);
        $end = $this->local(trim((string) ($event['endDate'] ?? '')));
        if ($start === null || $end === null || $end <= $start || $end > $start->modify('+12 hours')) {
            throw new RuntimeException('Rockhal event has no bounded exact start/end.');
        }
        if ($start <= $now || $start > $now->modify('+730 days')) return null;
        $startUtc = $start->setTimezone(new DateTimeZone('UTC'));
        $endUtc = $end->setTimezone(new DateTimeZone('UTC'));
        $id = 'rockhal-'.substr(hash('sha256', $url.'|'.$startUtc->format('Y-m-d\TH:i:s\Z')), 0, 40);
        return ['id' => $id, 'source_url' => $url, 'title' => trim($event['name']),
            'start_date' => $startUtc->format('Y-m-d\TH:i:s\Z'),
            'end_date' => $endUtc->format('Y-m-d\TH:i:s\Z'),
            'timezone' => 'Europe/Luxembourg', 'location_type' => 'venue',
            'venue_name' => $venue, 'venue_address' => self::ADDRESS,
            'city' => 'Esch-sur-Alzette', 'country_code' => 'LU', 'event_status' => 'scheduled',
            'artwork_url' => $artwork, 'external_ticket_url' => null,
            'summary' => trim($event['name']).' at '.$venue.'.'];
    }

    private function local(mixed $value): ?DateTimeImmutable
    {
        if (! is_string($value) || ! preg_match('/^202[67]-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}$/D', $value)) return null;
        $date = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s', $value, new DateTimeZone('Europe/Luxembourg'));
        return $date && $date->format('Y-m-d\TH:i:s') === $value ? $date : null;
    }

    private function utc(mixed $value): ?DateTimeImmutable
    {
        if (! is_string($value) || ! preg_match('/^20\d{2}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/D', $value)) return null;
        try { $date = new DateTimeImmutable($value); } catch (Throwable) { return null; }
        return $date->format('Y-m-d\TH:i:s\Z') === $value ? $date : null;
    }

    private function image(mixed $url): bool
    {
        return is_string($url) && preg_match('~^https://apps\.ticketmatic\.com/obj/filestore/prod/10491/events/\d+/image\.[a-z0-9]+\.(?:jpe?g|png|webp)$~iD', $url) === 1;
    }

    private function detailUrl(mixed $url): bool
    {
        return is_string($url) && preg_match('~^https://rockhal\.lu/shows/[a-z0-9-]+/$~D', $url) === 1;
    }

    private function guard(array $definition): void
    {
        if (($definition['url'] ?? null) !== self::URL
            || (isset($definition['default_timezone']) && $definition['default_timezone'] !== 'Europe/Luxembourg')
            || (isset($definition['default_country_code']) && $definition['default_country_code'] !== 'LU')) {
            throw new RuntimeException('Rockhal source identity changed.');
        }
    }
}
