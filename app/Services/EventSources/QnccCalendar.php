<?php

namespace App\Services\EventSources;

use DateTimeImmutable;
use DateTimeZone;
use DOMDocument;
use DOMXPath;
use RuntimeException;
use Throwable;

/** QNCC's published Wix calendar entries joined to their first-party detail pages. */
final class QnccCalendar
{
    public const URL = 'https://www.qncc.qa/event-calendar';
    private const PREFIX = 'https://www.qncc.qa/event-details/';
    private array $issues = [];
    public function reviewIssues(): array { return $this->issues; }

    public function fetch(array $source, EventSourceFetcher $fetcher): string
    {
        $this->guard($source['url'] ?? '', [
            'timezone' => $source['default_timezone'] ?? null,
            'country_code' => $source['default_country_code'] ?? null,
            'city' => $source['default_city'] ?? null,
            'venue_name' => $source['default_venue_name'] ?? null,
        ]);
        $deadline = microtime(true) + min(20.0, max(.1, (float) ($source['_timeout'] ?? 20)));
        $index = $fetcher->fetch([...$source, 'format' => 'jsonld', '_timeout' => min(8.0, max(.1, $deadline - microtime(true) - 1))]);
        $details = [];
        foreach (array_slice($this->entries($index), 0, 12) as $entry) {
            $slug = $entry['slug'] ?? null;
            if (! is_string($slug) || ! preg_match('/^[a-z0-9-]+$/D', $slug) || $deadline - microtime(true) < 1.5) continue;
            $url = self::PREFIX.$slug;
            try {
                $details[$url] = $fetcher->fetch(['url' => $url, 'format' => 'jsonld',
                    'allowed_hosts' => ['www.qncc.qa'], '_timeout' => min(3.0, max(.1, $deadline - microtime(true) - .2))]);
            } catch (Throwable $error) {
                if ($error instanceof SourceProviderCooldown || preg_match('/Source returned HTTP (?:429|503)\b/', $error->getMessage())) throw $error;
                $this->issue('A QNCC detail page could not be checked.');
            }
        }
        $rows = $this->fromPages($index, $details);
        if ($rows === []) throw new RuntimeException('No complete future QNCC event survived official detail review.');
        return json_encode(['events' => $rows, 'review_issues' => $this->issues], JSON_THROW_ON_ERROR);
    }

    public function fromPages(string $index, array $details, ?DateTimeImmutable $reference = null): array
    {
        $this->issues = [];
        $rows = [];
        foreach ($this->entries($index) as $entry) {
            $slug = $entry['slug'] ?? null;
            $url = is_string($slug) ? self::PREFIX.$slug : '';
            $row = is_string($details[$url] ?? null) ? $this->row($entry, $details[$url], $reference) : null;
            if ($row === null) { $this->issue('A past, incomplete or conflicting QNCC listing was held.'); continue; }
            $rows[] = $row;
        }
        return $rows;
    }

    public function parse(string $body, string $sourceUrl, array $defaults): array
    {
        $this->guard($sourceUrl, $defaults);
        $payload = json_decode($body, true, 16, JSON_THROW_ON_ERROR);
        if (! is_array($payload) || ! is_array($payload['events'] ?? null)
            || ! array_is_list($payload['events']) || count($payload['events']) < 1 || count($payload['events']) > 12
            || ! is_array($payload['review_issues'] ?? null)) throw new RuntimeException('QNCC projection changed.');
        $this->issues = array_slice(array_values(array_filter($payload['review_issues'], 'is_string')), 0, 20);
        $seen = [];
        foreach ($payload['events'] as $row) {
            $url = $row['source_url'] ?? null;
            $image = $row['artwork_url'] ?? null;
            $start = is_string($row['start_date'] ?? null) ? DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:sP', $row['start_date']) : false;
            $local = $start ? $start->setTimezone(new DateTimeZone('Asia/Qatar')) : null;
            if (! is_string($url) || ! preg_match('~^https://www\.qncc\.qa/event-details/[a-z0-9-]+$~D', $url)
                || ($row['id'] ?? null) !== 'qncc-'.substr(hash('sha256', $url), 0, 32) || isset($seen[$row['id']])
                || ! is_string($image) || ! preg_match('#^https://static\.wixstatic\.com/media/[a-zA-Z0-9_~-]+\.(?:jpe?g|png|webp)$#iD', $image)
                || ! EventArtwork::isSpecific($image) || ! is_string($row['title'] ?? null) || trim($row['title']) === ''
                || mb_strlen($row['title']) > 191 || ! in_array($row['venue_name'] ?? null, [
                    'Qatar National Convention Centre — Exhibition Hall 3',
                    'Qatar National Convention Centre — Exhibition Hall 8',
                    'Qatar National Convention Centre — Exhibition Hall 9'], true)
                || ($row['venue_address'] ?? null) !== 'Al Luqta Street, Education City, Ar Rayyan, Qatar'
                || ($row['country_code'] ?? null) !== 'QA' || ($row['city'] ?? null) !== 'Ar Rayyan'
                || ($row['timezone'] ?? null) !== 'Asia/Qatar' || ! $local
                || $local->format(DATE_ATOM) !== $row['start_date']
                || ($row['end_date'] ?? null) !== $local->format('Y-m-d')
                || ($row['end_time_to_be_confirmed'] ?? null) !== true
                || ! in_array($row['external_ticket_url'] ?? null, [null, $url], true)) {
                throw new RuntimeException('A QNCC projection lost its reviewed date, hall, artwork or link.');
            }
            $seen[$row['id']] = true;
        }
        return $payload['events'];
    }

    private function entries(string $html): array
    {
        if (! str_contains($html, 'Qatar National Convention Centre') || ! str_contains($html, 'event-calendar'))
            throw new RuntimeException('QNCC venue identity is absent from its official calendar.');
        if (! preg_match('~<script type="application/json" id="wix-warmup-data">(.*?)</script>~s', $html, $match))
            throw new RuntimeException('QNCC published calendar data is missing.');
        $data = json_decode($match[1], true, 64, JSON_THROW_ON_ERROR);
        foreach ($data['appsWarmupData'] ?? [] as $app) {
            if (! is_array($app)) continue;
            foreach ($app as $widget) {
                if (! is_array($widget)) continue;
                foreach ($widget as $part) {
                    $events = is_array($part) ? ($part['events'] ?? null) : null;
                    if (is_array($events) && array_is_list($events) && count($events) > 0 && count($events) <= 30
                        && is_array($events[0]) && isset($events[0]['scheduling']['config'], $events[0]['location'])) return $events;
                }
            }
        }
        throw new RuntimeException('QNCC published event list changed.');
    }

    private function row(array $entry, string $detail, ?DateTimeImmutable $reference): ?array
    {
        $slug = $entry['slug'] ?? null;
        $title = $entry['title'] ?? null;
        $image = $entry['mainImage']['url'] ?? null;
        $location = $entry['location'] ?? [];
        $schedule = $entry['scheduling'] ?? [];
        $clock = $schedule['config']['startDate'] ?? null;
        if (! is_string($slug) || ! preg_match('/^[a-z0-9-]+$/D', $slug)
            || ! is_string($title) || trim($title) === '' || mb_strlen($title) > 191
            || preg_match('/cancel|postpon|resched/i', $title) || ($entry['status'] ?? null) !== 0 || ! is_string($image)
            || ! preg_match('#^https://static\.wixstatic\.com/media/[a-zA-Z0-9_~-]+\.(?:jpe?g|png|webp)$#iD', $image)
            || ! EventArtwork::isSpecific($image) || ! is_string($clock)
            || ! preg_match('/^20\d{2}-\d\d-\d\dT\d\d:\d\d:\d\d\.\d{3}Z$/D', $clock)
            || ($schedule['config']['scheduleTbd'] ?? true) !== false
            || ($schedule['config']['timeZoneId'] ?? null) !== 'Asia/Qatar'
            || ($schedule['config']['recurrences']['occurrences'] ?? null) !== []
            || ($location['fullAddress']['country'] ?? null) !== 'QA'
            || ($location['fullAddress']['streetAddress']['name'] ?? null) !== 'Al Luqta Street'
            || ! in_array($location['name'] ?? null, ['Exhibition Hall 3', 'Exhibition Hall 8', 'Exhibition Hall 9'], true)
            || ! is_numeric($location['coordinates']['lat'] ?? null) || ! is_numeric($location['coordinates']['lng'] ?? null)
            || VerifiedVenueIdentity::distance((float) $location['coordinates']['lat'], (float) $location['coordinates']['lng'], 25.3219654, 51.4372725) > .5)
            return null;
        $start = new DateTimeImmutable($clock);
        $local = $start->setTimezone(new DateTimeZone('Asia/Qatar'));
        if ($start <= ($reference ?? new DateTimeImmutable('now')) || $local->format('g:i A') !== ($schedule['startTimeFormatted'] ?? null)
            || $local->format('F j, Y') !== ($schedule['startDateFormatted'] ?? null)) return null;
        $url = self::PREFIX.$slug;
        $xp = $this->xpath($detail);
        $canonical = trim((string) $xp->evaluate('string(//link[@rel="canonical"]/@href)'));
        $pageTitle = trim((string) $xp->evaluate('string(//title)'));
        $pageDate = trim((string) $xp->evaluate('string(//*[@data-hook="event-full-date"])'));
        $pagePlace = trim((string) $xp->evaluate('string(//*[@data-hook="event-full-location"])'));
        if ($canonical !== $url || $pageTitle !== $title.' | QNCC'
            || $pageDate !== $local->format('M j, Y, g:i A')
            || ! str_starts_with($pagePlace, $location['name'].', Al Luqta St, ')
            || ! str_contains($detail, $image)) return null;
        return [
            'id' => 'qncc-'.substr(hash('sha256', $url), 0, 32),
            'source_url' => $url, 'title' => $title, 'summary' => 'At Qatar National Convention Centre in Ar Rayyan.',
            'start_date' => $local->format(DATE_ATOM), 'end_date' => $local->format('Y-m-d'),
            'end_time_to_be_confirmed' => true, 'timezone' => 'Asia/Qatar', 'location_type' => 'venue',
            'venue_name' => 'Qatar National Convention Centre — '.$location['name'],
            'venue_address' => 'Al Luqta Street, Education City, Ar Rayyan, Qatar',
            'venue_latitude' => (float) $location['coordinates']['lat'], 'venue_longitude' => (float) $location['coordinates']['lng'],
            'city' => 'Ar Rayyan', 'country_code' => 'QA', 'event_status' => 'scheduled',
            'artwork_url' => $image, 'external_ticket_url' => $url,
        ];
    }

    private function xpath(string $html): DOMXPath
    {
        $doc = new DOMDocument(); $old = libxml_use_internal_errors(true);
        try { $doc->loadHTML($html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING); }
        finally { libxml_clear_errors(); libxml_use_internal_errors($old); }
        return new DOMXPath($doc);
    }
    private function guard(string $url, array $defaults): void
    {
        if ($url !== self::URL || ($defaults['timezone'] ?? null) !== 'Asia/Qatar'
            || ($defaults['country_code'] ?? null) !== 'QA' || ($defaults['city'] ?? null) !== 'Ar Rayyan'
            || ($defaults['venue_name'] ?? null) !== 'Qatar National Convention Centre')
            throw new RuntimeException('QNCC requires its reviewed official venue calendar.');
    }
    private function issue(string $message): void { if (count($this->issues) < 20) $this->issues[] = $message; }
}
