<?php

namespace App\Services\EventSources;

use DateTimeImmutable;
use DateTimeZone;
use RuntimeException;

/** A bounded projection of The Events Calendar's public, official-site REST feed. */
final class TribeRestCalendar
{
    // A verified official venue can legitimately publish more than 200
    // upcoming events. Keep the crawl bounded while allowing its current
    // 21-page calendar to finish a refresh cycle.
    public const MAX_PAGES = 50;

    private array $issues = [];
    private array $next = [];

    public function reviewIssues(): array { return $this->issues; }
    public function nextPageUrls(): array { return $this->next; }

    public function pageUrl(string $url, string $host): string
    {
        $parts = parse_url($url);
        if (! is_array($parts) || ($parts['scheme'] ?? '') !== 'https' || ($parts['host'] ?? '') !== $host
            || ($parts['path'] ?? '') !== '/wp-json/tribe/events/v1/events' || isset($parts['port'])
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])) {
            throw new RuntimeException('The official calendar REST endpoint changed origin or path.');
        }
        parse_str($parts['query'] ?? '', $query);
        if (array_diff(array_keys($query), ['start_date', 'per_page', 'page']) || ($query['start_date'] ?? null) !== 'now'
            || (isset($query['per_page']) && $query['per_page'] !== '50')
            || (isset($query['page']) && (! is_string($query['page']) || ! ctype_digit($query['page'])
                || (int) $query['page'] < 2 || (int) $query['page'] > self::MAX_PAGES))) {
            throw new RuntimeException('The official calendar REST query is outside its bounded scope.');
        }

        return 'https://'.$host.'/wp-json/tribe/events/v1/events?start_date=now'
            .(isset($query['per_page']) ? '&per_page=50' : '')
            .(isset($query['page']) ? '&page='.(int) $query['page'] : '');
    }

    public function parse(string $body, string $url, array $defaults): array
    {
        $this->issues = $this->next = [];
        $hosts = $defaults['allowed_hosts'] ?? [];
        $host = count($hosts) === 1 ? $hosts[0] : null;
        if (! is_string($host) || $this->pageUrl($url, $host) !== $url
            || ! in_array($defaults['timezone'] ?? null, DateTimeZone::listIdentifiers(), true)
            || ! preg_match('/^[A-Z]{2}$/D', $defaults['country_code'] ?? '')) {
            throw new RuntimeException('The REST feed needs one verified host, country and IANA timezone.');
        }
        $fixedOffset = $defaults['verified_fixed_offset'] ?? null;
        if ($fixedOffset !== null && ($defaults['timezone'] !== 'America/Vancouver'
            || $defaults['country_code'] !== 'CA' || $fixedOffset !== '-07:00')) {
            throw new RuntimeException('The verified Pacific time offset is outside its reviewed scope.');
        }
        $data = json_decode($body, true, 48, JSON_THROW_ON_ERROR);
        if (! is_array($data) || ! is_array($data['events'] ?? null) || ! array_is_list($data['events'])
            || count($data['events']) > (str_contains($url, '&per_page=50') ? 50 : 20)
            || (! is_int($data['total_pages'] ?? null)
                && ! (is_string($data['total_pages'] ?? null) && ctype_digit($data['total_pages'])))
            || $data['total_pages'] < 0 || $data['total_pages'] > self::MAX_PAGES) {
            throw new RuntimeException('The REST feed structure or page count is outside its bounded scope.');
        }
        parse_str(parse_url($url, PHP_URL_QUERY), $query);
        $page = (int) ($query['page'] ?? 1);
        // The Events Calendar returns an empty first page with total_pages=0
        // when a venue has no future announcements. This is a valid dormant
        // calendar, never evidence for a healthy active-source count.
        if ((int) $data['total_pages'] === 0) {
            if ($page !== 1 || ($data['total'] ?? null) !== 0 || $data['events'] !== []) {
                throw new RuntimeException('The REST feed structure or page count is outside its bounded scope.');
            }

            return [];
        }
        if ($page > $data['total_pages']) {
            throw new RuntimeException('The REST feed page exceeds its announced total.');
        }
        if ($page < $data['total_pages']) {
            $this->next[] = $this->pageUrl('https://'.$host.'/wp-json/tribe/events/v1/events?start_date=now'
                .(str_contains($url, '&per_page=50') ? '&per_page=50' : '').'&page='.($page + 1), $host);
        }
        $rows = [];
        foreach ($data['events'] as $event) {
            try {
                if (! is_array($event) || ($event['status'] ?? null) !== 'publish'
                    || ($event['all_day'] ?? null) !== false || ! is_int($event['id'] ?? null) || $event['id'] <= 0
                    || ! is_string($event['title'] ?? null) || trim(strip_tags($event['title'])) === '') {
                    throw new RuntimeException('Unpublished, all-day or incomplete announcement.');
                }
                $eventUrl = $event['url'] ?? '';
                if (! is_string($eventUrl) || ! preg_match('~^https://'.preg_quote($host, '~').'/(?:event|show|atividade|termin|live-event|veranstaltung|evenement)/[a-z0-9][a-z0-9-]*(?:/[12][0-9]{3}-[01][0-9]-[0-3][0-9](?:/[2-9][0-9]{0,2})?)?/?$~iD', $eventUrl)) {
                    throw new RuntimeException('Event URL is not on the verified official site.');
                }
                if (($defaults['include_categories'] ?? []) !== []) {
                    $categories = array_map(static fn ($category) => mb_strtolower(trim((string) ($category['name'] ?? ''))),
                        array_filter((array) ($event['categories'] ?? []), 'is_array'));
                    $allowed = array_map(static fn ($name) => mb_strtolower(trim((string) $name)), $defaults['include_categories']);
                    if (array_intersect($categories, $allowed) === []) {
                        throw new RuntimeException('Event category is outside the reviewed cultural programme.');
                    }
                }
                $venue = $event['venue'] ?? null;
                if (! is_array($venue) || ! is_string($venue['venue'] ?? null) || ! is_string($venue['address'] ?? null)
                    || ! is_string($venue['city'] ?? null) || trim($venue['venue']) === '' || trim($venue['address']) === ''
                    || trim($venue['city']) === '' || ! in_array(mb_strtolower(trim((string) ($venue['country'] ?? ''))),
                        array_map('mb_strtolower', $defaults['country_names'] ?? []), true)) {
                    throw new RuntimeException('Event has no complete physical venue in the verified country.');
                }
                if (isset($defaults['verified_venue_street'])
                    && VerifiedVenueIdentity::name($venue['address']) !== VerifiedVenueIdentity::name($defaults['verified_venue_street'])) {
                    throw new RuntimeException('Event street address conflicts with the verified venue.');
                }
                if (isset($defaults['verified_venue_city'])
                    && VerifiedVenueIdentity::name($venue['city']) !== VerifiedVenueIdentity::name($defaults['verified_venue_city'])) {
                    throw new RuntimeException('Event city conflicts with the verified venue.');
                }
                $zone = $defaults['timezone'];
                $announcedZone = $event['timezone'] ?? null;
                if (! is_string($announcedZone) || ($announcedZone !== $zone
                    && ! preg_match('/^UTC[+-](?:[0-9]|1[0-4])(?:\.5)?$/D', $announcedZone))) {
                    throw new RuntimeException('Event timezone conflicts with the verified venue timezone.');
                }
                $eventZone = $fixedOffset && ($event['start_date'] ?? '') >= '2026-03-08 03:00:00'
                    ? $fixedOffset : $zone;
                $start = $this->time($event['start_date'] ?? null, $event['utc_start_date'] ?? null, $eventZone);
                $end = $this->time($event['end_date'] ?? null, $event['utc_end_date'] ?? null, $eventZone);
                if ($announcedZone !== $zone) {
                    preg_match('/^UTC([+-])([0-9]{1,2})(?:\.(5))?$/D', $announcedZone, $offsetParts);
                    $offset = ($offsetParts[1] === '-' ? -1 : 1)
                        * ((int) $offsetParts[2] * 3600 + (isset($offsetParts[3]) ? 1800 : 0));
                    if ($start->getOffset() !== $offset || $end->getOffset() !== $offset) {
                        throw new RuntimeException('Announced UTC offset conflicts with the verified local timezone.');
                    }
                }
                if ($end <= $start || $end->getTimestamp() <= time()) {
                    throw new RuntimeException('Event has ended or has an invalid time range.');
                }
                $image = $event['image']['url'] ?? null;
                if (! is_string($image) || parse_url($image, PHP_URL_SCHEME) !== 'https'
                    || parse_url($image, PHP_URL_HOST) !== $host) {
                    $image = null;
                }
                // An already verified JSON-LD venue source used canonical event
                // URLs as external IDs. Keep those IDs when upgrading that same
                // source to REST, so existing listings update in place.
                $id = ($defaults['event_id_from_url'] ?? false) === true ? $eventUrl : 'tribe-'.$host.'-'.$event['id'];
                if (mb_strlen($id) > 191) {
                    throw new RuntimeException('Event identity exceeds the import limit.');
                }
                $rows[] = ['id' => $id, 'source_url' => $eventUrl,
                    'title' => html_entity_decode(strip_tags($event['title']), ENT_QUOTES | ENT_HTML5, 'UTF-8'),
                    'summary' => mb_substr(trim(strip_tags((string) ($event['excerpt'] ?? ''))), 0, 500),
                    'start_date' => $start->format('Y-m-d\TH:i:sP'), 'end_date' => $end->format('Y-m-d\TH:i:sP'),
                    'timezone' => $eventZone, 'location_type' => 'venue', 'venue_name' => $venue['venue'],
                    'venue_address' => trim($venue['address'].', '.$venue['city']), 'city' => $venue['city'],
                    'region' => $venue['stateprovince'] ?? $venue['state'] ?? null,
                    'country_code' => $defaults['country_code'], 'external_ticket_url' => $eventUrl,
                    'artwork_url' => $image];
            } catch (RuntimeException $exception) {
                if (count($this->issues) < 20) {
                    $this->issues[] = 'Official REST announcement held: '.$exception->getMessage();
                }
            }
        }

        return $rows;
    }

    private function time(mixed $local, mixed $utc, string $zone): DateTimeImmutable
    {
        if (! is_string($local) || ! is_string($utc)
            || ! preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D', $local)
            || ! preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D', $utc)) {
            throw new RuntimeException('Event has no explicit local and UTC timestamps.');
        }
        $date = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $local, new DateTimeZone($zone));
        $check = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $utc, new DateTimeZone('UTC'));
        if (! $date || ! $check || $date->format('Y-m-d H:i:s') !== $local
            || $check->format('Y-m-d H:i:s') !== $utc || $date->getTimestamp() !== $check->getTimestamp()) {
            throw new RuntimeException('Event local and UTC timestamps conflict.');
        }

        return $date;
    }
}
