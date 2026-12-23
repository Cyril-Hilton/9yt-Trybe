<?php

namespace App\Services\EventSources;

use Carbon\CarbonImmutable;
use RuntimeException;

/** Venue-bound AXS feed linked directly from Georgia Theatre's official calendar. */
final class GeorgiaTheatreCalendar
{
    public const CALENDAR = 'https://www.georgiatheatre.com/calendar/';

    private const FEED = 'https://aegwebprod.blob.core.windows.net/json/events/210/events.json';

    private array $issues = [];

    public function reviewIssues(): array
    {
        return $this->issues;
    }

    public function fetch(array $source, EventSourceFetcher $fetcher): string
    {
        if (($source['url'] ?? null) !== self::CALENDAR
            || ($source['default_timezone'] ?? null) !== 'America/New_York'
            || ($source['default_country_code'] ?? null) !== 'US'
            || ($source['default_venue_name'] ?? null) !== 'Georgia Theatre') {
            throw new RuntimeException('Georgia Theatre requires its reviewed official source.');
        }
        $deadline = microtime(true) + min(20.0, max(0.1, (float) ($source['_timeout'] ?? 20)));
        $page = $fetcher->fetch([...$source, 'format' => 'jsonld', '_timeout' => min(8.0, max(0.1, $deadline - microtime(true) - 2))]);
        if (! preg_match('~<div\b[^>]*\bclass="[^"]*\bjs-axs-events-section\b[^"]*"[^>]*\bdata-file="'.preg_quote(self::FEED, '~').'"~is', $page)) {
            throw new RuntimeException('The official Georgia Theatre calendar no longer links its reviewed feed.');
        }
        if ($deadline - microtime(true) < 1) {
            throw new RuntimeException('The official Georgia Theatre feed exceeded its fetch budget.');
        }

        return $fetcher->fetch([...$source, 'format' => 'json', 'url' => self::FEED,
            'allowed_hosts' => ['aegwebprod.blob.core.windows.net'],
            '_timeout' => min(8.0, $deadline - microtime(true))]);
    }

    public function parse(string $body, string $sourceUrl, array $source): array
    {
        $this->issues = [];
        if ($sourceUrl !== self::CALENDAR || ($source['timezone'] ?? null) !== 'America/New_York'
            || ($source['country_code'] ?? null) !== 'US' || ($source['venue_name'] ?? null) !== 'Georgia Theatre') {
            throw new RuntimeException('Georgia Theatre parsing requires its reviewed venue and calendar.');
        }
        $feed = json_decode($body, true, 32, JSON_THROW_ON_ERROR);
        $items = $feed['events'] ?? null;
        if (! is_array($items) || ! array_is_list($items) || count($items) < 1 || count($items) > 200
            || ! is_numeric($feed['meta']['total'] ?? null) || (int) $feed['meta']['total'] > 200) {
            throw new RuntimeException('The official Georgia Theatre feed has no bounded event list.');
        }
        $rows = [];
        $seen = [];
        foreach ($items as $item) {
            $row = is_array($item) ? $this->row($item) : null;
            if ($row === null) {
                $this->issues[] = 'A Georgia Theatre feed entry lacks verified venue, date, ticket or specific artwork.';
                continue;
            }
            if (isset($seen[$row['id']])) {
                $this->issues[] = 'A duplicate Georgia Theatre event was held.';
                continue;
            }
            $seen[$row['id']] = true;
            $rows[] = $row;
        }
        if ($rows === []) {
            throw new RuntimeException('No complete upcoming Georgia Theatre event survived review.');
        }

        return $rows;
    }

    private function row(array $event): ?array
    {
        $venue = $event['venue'] ?? null;
        $ticket = $event['ticketing']['eventUrl'] ?? null;
        $image = $event['media']['18']['file_name'] ?? $event['media']['17']['file_name'] ?? null;
        $title = $event['title']['eventTitleText'] ?? null;
        $id = $event['eventId'] ?? null;
        $clock = $event['eventDateTimeISO'] ?? null;
        if (($event['active'] ?? null) !== true || ($event['publishStatus'] ?? null) !== 1
            || ($event['private'] ?? null) !== false
            || ! is_array($venue) || (string) ($venue['venueId'] ?? '') !== '125072'
            || ($venue['title'] ?? null) !== 'Georgia Theatre'
            || ($venue['address_line'] ?? null) !== '215 North Lumpkin Street, Athens, GA 30601'
            || ($venue['city'] ?? null) !== 'Athens' || ($venue['countryCode'] ?? null) !== 'US'
            || ($venue['timezone'] ?? null) !== 'America/New_York'
            || ($event['eventDateTimeZone'] ?? null) !== 'America/New_York'
            || ! is_string($id) || ! preg_match('/^\d{3,12}$/D', $id)
            || ! is_string($title) || trim($title) === '' || mb_strlen($title) > 191
            || ! is_string($clock) || ! preg_match('/^20\d\d-\d\d-\d\dT\d\d:\d\d:\d\d[+-]\d\d:\d\d$/D', $clock)
            || ! is_string($ticket) || ! preg_match('~^https://www\.axs\.com/events/'.preg_quote($id, '~').'/[a-z0-9-]+-tickets$~D', $ticket)
            || ! is_string($image) || ! preg_match('~^https://images\.discovery-prod\.axs\.com/20\d\d/\d\d/[a-zA-Z0-9_-]+\.jpe?g$~D', $image)) {
            return null;
        }
        try {
            $start = CarbonImmutable::parse($clock);
            $utc = $event['eventDateTimeUTC'] ?? null;
            if ($start->timezone('America/New_York')->format('Y-m-d\TH:i:sP') !== $clock
                || ! is_string($utc) || $start->utc()->format('Y-m-d\TH:i:s') !== $utc
                || $start->lte(now())) {
                return null;
            }
        } catch (\Throwable) {
            return null;
        }

        return [
            'id' => 'georgia-theatre-'.$id,
            'source_url' => self::CALENDAR,
            'title' => $title,
            'summary' => 'Live at Georgia Theatre in Athens, Georgia.',
            'start_date' => $clock,
            'end_date' => $start->format('Y-m-d'), 'end_time_to_be_confirmed' => true,
            'timezone' => 'America/New_York', 'location_type' => 'venue',
            'venue_name' => 'Georgia Theatre',
            'venue_address' => '215 North Lumpkin Street, Athens, GA 30601, United States',
            'city' => 'Athens', 'region' => 'Georgia', 'country_code' => 'US',
            'event_status' => 'scheduled', 'artwork_url' => $image,
            'external_ticket_url' => $ticket,
        ];
    }
}
