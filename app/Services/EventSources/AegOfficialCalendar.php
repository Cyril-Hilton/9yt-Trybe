<?php

namespace App\Services\EventSources;

use Carbon\CarbonImmutable;
use RuntimeException;

/** Bounded AEG event file, attested by a reviewed venue's own calendar page. */
final class AegOfficialCalendar
{
    private array $issues = [];

    /** A feed is first-party evidence only when an official event-list element links it. */
    public static function linkedFeed(string $page): ?string
    {
        return preg_match('~<(?:div|ul)\b[^>]*\bclass="[^"]*\bjs-axs-events-section\b[^"]*"[^>]*\bdata-file="(https://aegwebprod\.blob\.core\.windows\.net/json/events/[1-9]\d{0,6}/events\.json)"~is', $page, $matches)
            ? $matches[1] : null;
    }

    public function reviewIssues(): array
    {
        return $this->issues;
    }

    public function fetch(array $source, EventSourceFetcher $fetcher): string
    {
        $calendar = $source['url'] ?? null;
        $feed = $source['aeg_feed_url'] ?? null;
        if (! is_string($calendar) || ! is_string($feed)
            || ! preg_match('~^https://aegwebprod\.blob\.core\.windows\.net/json/events/[1-9]\d{0,6}/events\.json$~D', $feed)
            || ! preg_match('/^\d{3,12}$/D', (string) ($source['aeg_venue_id'] ?? ''))
            || ! is_string($source['aeg_feed_address_line'] ?? null)
            || ! is_string($source['default_venue_name'] ?? null)
            || ! in_array($source['default_timezone'] ?? '', \DateTimeZone::listIdentifiers(), true)
            || ($source['default_country_code'] ?? null) !== 'US'
            || ($source['verified_venue_identity']['country_code'] ?? null) !== 'US'
            || ! in_array(VerifiedVenueIdentity::name($source['default_venue_name']),
                $source['verified_venue_identity']['names'] ?? [], true)) {
            throw new RuntimeException('An AEG calendar requires its reviewed official venue and pinned feed.');
        }
        $deadline = microtime(true) + min(20.0, max(0.1, (float) ($source['_timeout'] ?? 20)));
        $page = $fetcher->fetch([...$source, 'format' => 'jsonld', '_timeout' => min(8.0, max(0.1, $deadline - microtime(true) - 2))]);
        if (self::linkedFeed($page) !== $feed) {
            throw new RuntimeException('The official venue calendar no longer links its pinned AEG feed.');
        }
        if ($deadline - microtime(true) < 1) {
            throw new RuntimeException('The official venue calendar exceeded its fetch budget.');
        }

        return $fetcher->fetch([...$source, 'format' => 'json', 'url' => $feed,
            'allowed_hosts' => ['aegwebprod.blob.core.windows.net'],
            '_timeout' => min(8.0, $deadline - microtime(true))]);
    }

    public function parse(string $body, string $sourceUrl, array $source): array
    {
        $this->issues = [];
        $venueId = $source['aeg_venue_id'] ?? null;
        $address = $source['aeg_feed_address_line'] ?? null;
        $timezone = $source['timezone'] ?? null;
        $venueName = $source['venue_name'] ?? null;
        $city = $source['city'] ?? null;
        if ($sourceUrl !== ($source['aeg_calendar_url'] ?? null)
            || ! preg_match('/^\d{3,12}$/D', (string) $venueId)
            || ! is_string($address) || trim($address) === ''
            || ! is_string($venueName) || trim($venueName) === ''
            || ! is_string($city) || trim($city) === ''
            || ! in_array($timezone, \DateTimeZone::listIdentifiers(), true)
            || ($source['country_code'] ?? null) !== 'US') {
            throw new RuntimeException('The AEG feed requires its reviewed calendar and venue fields.');
        }
        $feed = json_decode($body, true, 32, JSON_THROW_ON_ERROR);
        $items = $feed['events'] ?? null;
        if (! is_array($items) || ! array_is_list($items) || count($items) < 1 || count($items) > 200
            || ! is_numeric($feed['meta']['total'] ?? null) || (int) $feed['meta']['total'] > 200) {
            throw new RuntimeException('The official AEG feed has no bounded event list.');
        }
        $rows = [];
        $seen = [];
        foreach ($items as $item) {
            $row = is_array($item) ? $this->row($item, $sourceUrl, (string) $venueId, $address,
                $venueName, $city, $timezone) : null;
            if ($row === null) {
                $this->issues[] = 'An official AEG entry lacks verified venue, date, ticket or specific artwork.';
                continue;
            }
            if (isset($seen[$row['id']])) {
                $this->issues[] = 'A duplicate AEG event was held.';
                continue;
            }
            $seen[$row['id']] = true;
            $rows[] = $row;
        }
        if ($rows === []) {
            throw new RuntimeException('No complete upcoming venue-bound AEG event survived review.');
        }

        return $rows;
    }

    private function row(array $event, string $calendar, string $venueId, string $address,
        string $venueName, string $city, string $timezone): ?array
    {
        $venue = $event['venue'] ?? null;
        $ticket = $event['ticketing']['eventUrl'] ?? null;
        $image = $event['media']['18']['file_name'] ?? $event['media']['17']['file_name'] ?? null;
        $title = $event['title']['eventTitleText'] ?? null;
        $id = $event['eventId'] ?? null;
        $clock = $event['eventDateTimeISO'] ?? null;
        if (($event['active'] ?? null) !== true || ($event['publishStatus'] ?? null) !== 1
            || ($event['private'] ?? null) !== false
            || ! is_array($venue) || (string) ($venue['venueId'] ?? '') !== $venueId
            || ($venue['title'] ?? null) !== $venueName
            || ($venue['address_line'] ?? null) !== $address
            || ($venue['city'] ?? null) !== $city || ($venue['countryCode'] ?? null) !== 'US'
            || ($venue['timezone'] ?? null) !== $timezone
            || ($event['eventDateTimeZone'] ?? null) !== $timezone
            || ! is_string($id) || ! preg_match('/^\d{3,12}$/D', $id)
            || ! is_string($title) || trim($title) === '' || mb_strlen($title) > 191
            || ! is_string($clock) || ! preg_match('/^20\d\d-\d\d-\d\dT\d\d:\d\d:\d\d[+-]\d\d:\d\d$/D', $clock)
            || ! is_string($ticket) || ! preg_match('~^https://www\.axs\.com/events/'.preg_quote($id, '~').'/[a-z0-9-]+-tickets$~D', $ticket)
            || ! is_string($image) || ! preg_match('~^https://images\.discovery-prod\.axs\.com/20\d\d/\d\d/[a-zA-Z0-9_-]+\.(?:jpe?g|png)$~D', $image)) {
            return null;
        }
        try {
            $start = CarbonImmutable::parse($clock);
            $utc = $event['eventDateTimeUTC'] ?? null;
            if ($start->timezone($timezone)->format('Y-m-d\TH:i:sP') !== $clock
                || ! is_string($utc) || $start->utc()->format('Y-m-d\TH:i:s') !== $utc
                || $start->lte(now())) {
                return null;
            }
        } catch (\Throwable) {
            return null;
        }

        return [
            'id' => 'aeg-'.$venueId.'-'.$id, 'source_url' => $calendar,
            'title' => $title, 'summary' => 'Live at '.$venueName.' in '.$city.'.',
            'start_date' => $clock,
            'end_date' => $start->format('Y-m-d'), 'end_time_to_be_confirmed' => true,
            'timezone' => $timezone, 'location_type' => 'venue',
            'venue_name' => $venueName, 'venue_address' => $address.', United States',
            'city' => $city, 'country_code' => 'US', 'event_status' => 'scheduled',
            'artwork_url' => $image, 'external_ticket_url' => $ticket,
        ];
    }
}
