<?php

namespace App\Services\EventSources;

use DateTimeImmutable;
use DateTimeZone;
use RuntimeException;

/** Structured first-party Squarespace calendar, pinned to one verified physical venue. */
final class SquarespaceVenueJsonCalendar
{
    private array $issues = [];

    public function reviewIssues(): array { return $this->issues; }

    public function parse(string $body, string $url, array $defaults): array
    {
        $identity = $defaults['verified_venue_identity'] ?? null;
        $hosts = $defaults['allowed_hosts'] ?? [];
        if (! is_array($identity) || count($hosts) !== 1 || ! is_string($hosts[0])
            || $url !== 'https://'.$hosts[0].'/'.($identity['calendar_path'] ?? '').'?format=json'
            || ! preg_match('/^[a-f0-9]{24}$/D', (string) ($identity['squarespace_site_id'] ?? ''))
            || ! preg_match('/^[a-f0-9]{24}$/D', (string) ($identity['squarespace_collection_id'] ?? ''))
            || ! is_string($identity['name'] ?? null) || ! is_string($identity['address_line1'] ?? null)
            || ! is_array($identity['address_line2_contains'] ?? null)
            || ! is_numeric($identity['latitude'] ?? null) || ! is_numeric($identity['longitude'] ?? null)
            || ($defaults['timezone'] ?? $defaults['default_timezone'] ?? null) !== ($identity['timezone'] ?? null)
            || ($defaults['country_code'] ?? $defaults['default_country_code'] ?? null) !== ($identity['country_code'] ?? null)) {
            throw new RuntimeException('The vetted Squarespace venue calendar identity changed.');
        }
        $this->issues = [];
        $data = json_decode($body, true, 32, JSON_THROW_ON_ERROR);
        $website = $data['website'] ?? null;
        $collection = $data['collection'] ?? null;
        $upcoming = $data['upcoming'] ?? null;
        if (! is_array($website) || ! is_array($collection) || ! is_array($upcoming)
            || ! array_is_list($upcoming) || count($upcoming) > 300
            || ($website['id'] ?? null) !== $identity['squarespace_site_id']
            || ($website['primaryDomain'] ?? null) !== $hosts[0]
            || ($website['timeZone'] ?? null) !== $identity['timezone']
            || ($collection['id'] ?? null) !== $identity['squarespace_collection_id']
            || ($collection['urlId'] ?? null) !== $identity['calendar_path']) {
            throw new RuntimeException('The first-party Squarespace calendar changed publisher or shape.');
        }
        $zone = new DateTimeZone($identity['timezone']);
        $artPrefix = 'https://images.squarespace-cdn.com/content/v1/'.$identity['squarespace_site_id'].'/';
        $rows = [];
        foreach ($upcoming as $event) {
            if (! is_array($event) || ($event['recordType'] ?? null) !== 12 || ($event['workflowState'] ?? null) !== 1) continue;
            $location = $event['location'] ?? null;
            if (! is_array($location)
                || (! $this->isPinnedVenueDefault($location, $identity) && (
                VerifiedVenueIdentity::name((string) ($location['addressTitle'] ?? '')) !== VerifiedVenueIdentity::name($identity['name'])
                || VerifiedVenueIdentity::name((string) ($location['addressLine1'] ?? '')) !== VerifiedVenueIdentity::name($identity['address_line1'])
                || ! is_string($location['addressLine2'] ?? null)
                || collect($identity['address_line2_contains'])->contains(fn ($part) => ! is_string($part) || ! str_contains(
                    VerifiedVenueIdentity::name($location['addressLine2']), VerifiedVenueIdentity::name($part)))
                || VerifiedVenueIdentity::name((string) ($location['addressCountry'] ?? '')) !== VerifiedVenueIdentity::name($identity['address_country'])
                || ! is_numeric($location['mapLat'] ?? null) || ! is_numeric($location['mapLng'] ?? null)
                || VerifiedVenueIdentity::distance((float) $location['mapLat'], (float) $location['mapLng'],
                    (float) $identity['latitude'], (float) $identity['longitude']) > .25))) {
                $this->issue('A dated publisher item has an offsite or incomplete physical venue.');
                continue;
            }
            $id = (string) ($event['id'] ?? '');
            $path = (string) ($event['fullUrl'] ?? '');
            $title = trim(html_entity_decode(strip_tags((string) ($event['title'] ?? '')), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            $title = trim(preg_replace('/[\x{1F000}-\x{1FAFF}\x{2600}-\x{27BF}\x{FE0F}]/u', '', $title));
            $art = (string) ($event['assetUrl'] ?? '');
            $startMs = $event['startDate'] ?? null;
            $endMs = $event['endDate'] ?? null;
            if (! preg_match('/^[a-f0-9]{24}$/D', $id)
                || ! preg_match('~^/'.preg_quote($identity['calendar_path'], '~').'/(?:[0-9]{4}/[0-9]{1,2}/[0-9]{1,2}/)?[a-z0-9-]+/?$~D', $path)
                || $title === '' || mb_strlen($title) > 190
                || ! is_int($startMs) || ! is_int($endMs)
                || $endMs <= $startMs || $endMs - $startMs > 24 * 3600000
                || ! str_starts_with($art, $artPrefix) || ! EventArtwork::isSpecific($art)
                || preg_match('/[\s<>"\']/', $art)) {
                $this->issue('A venue event needs its stable ID, time, detail or specific artwork reviewed.');
                continue;
            }
            $start = (new DateTimeImmutable('@'.intdiv($startMs, 1000)))->setTimezone($zone);
            $end = (new DateTimeImmutable('@'.intdiv($endMs, 1000)))->setTimezone($zone);
            if ($start->getTimestamp() <= time() || $start->getTimestamp() > time() + 1095 * 86400) continue;
            if (isset($rows[$id])) {
                $this->issue('The venue calendar repeats an event identity.');
                continue;
            }
            $rows[$id] = [
                'id' => 'squarespace-'.$id, 'source_url' => 'https://'.$hosts[0].$path,
                'title' => $title, 'start_date' => $start->format(DATE_ATOM),
                'end_date' => $end->format('Y-m-d'), 'end_time_to_be_confirmed' => true,
                'timezone' => $identity['timezone'], 'location_type' => 'venue',
                'venue_name' => $identity['name'], 'venue_address' => $identity['venue_address'],
                'city' => $identity['city'], 'country_code' => $identity['country_code'],
                'external_ticket_url' => null, 'artwork_url' => $art,
            ];
        }
        if ($rows === []) throw new RuntimeException('No complete upcoming venue-bound shows remain on this calendar.');

        return array_values($rows);
    }

    private function issue(string $reason): void
    {
        if (count($this->issues) < 20) $this->issues[] = $reason;
    }

    /** A verified single-venue publisher can leave Squarespace's untouched NYC map placeholder. */
    private function isPinnedVenueDefault(array $location, array $identity): bool
    {
        if (($identity['venue_only_calendar'] ?? false) !== true
            || ($identity['venue_address'] ?? '') === ''
            || ($identity['address_line1'] ?? '') === '') return false;
        foreach (['addressTitle', 'addressLine1', 'addressLine2', 'addressCountry'] as $key) {
            if (trim((string) ($location[$key] ?? '')) !== '') return false;
        }
        return is_numeric($location['mapLat'] ?? null) && is_numeric($location['mapLng'] ?? null)
            && abs((float) $location['mapLat'] - 40.7207559) < .00001
            && abs((float) $location['mapLng'] + 74.0007613) < .00001;
    }
}
