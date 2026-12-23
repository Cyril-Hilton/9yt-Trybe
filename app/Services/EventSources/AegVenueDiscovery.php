<?php

namespace App\Services\EventSources;

use Carbon\CarbonImmutable;
use RuntimeException;

/** Admit only an official venue-linked AEG calendar with independent place proof. */
final class AegVenueDiscovery
{
    public function __construct(private EventSourceFetcher $fetcher, private AegOfficialCalendar $calendar,
        private VerifiedVenueTimezone $timezones, private AnnouncedEventNormalizer $normalizer) {}

    public function verify(array $venue, array $identity, string $page, string $pageBody,
        string $feedUrl, float $deadline): array
    {
        if (($venue['country_code'] ?? null) !== 'US' || ($identity['country_code'] ?? null) !== 'US'
            || AegOfficialCalendar::linkedFeed($pageBody) !== $feedUrl
            || ! is_array($identity['verified_address'] ?? null)
            || $deadline - microtime(true) < 8.0) {
            throw new RuntimeException('AEG discovery needs an official linked feed, verified US address and time budget.');
        }
        $feedBody = $this->fetcher->fetch(['url' => $feedUrl, 'allowed_hosts' => ['aegwebprod.blob.core.windows.net'],
            '_timeout' => min(8.0, $deadline - microtime(true) - 4.0)]);
        $feed = json_decode($feedBody, true, 32, JSON_THROW_ON_ERROR);
        $items = $feed['events'] ?? null;
        if (! is_array($items) || ! array_is_list($items) || count($items) < 2 || count($items) > 200
            || ! is_numeric($feed['meta']['total'] ?? null) || (int) $feed['meta']['total'] > 200) {
            throw new RuntimeException('Official AEG feed has no bounded repeatable event list.');
        }
        $target = null;
        foreach ($items as $item) {
            $candidate = is_array($item) ? ($item['venue'] ?? null) : null;
            if (is_array($candidate) && in_array(VerifiedVenueIdentity::name((string) ($candidate['title'] ?? '')),
                $identity['names'] ?? [], true) && ($candidate['countryCode'] ?? null) === 'US') {
                $target = $candidate;
                break;
            }
        }
        if (! is_array($target) || ! preg_match('/^\d{3,12}$/D', (string) ($target['venueId'] ?? ''))
            || ! is_string($target['address_line'] ?? null) || ! is_string($target['city'] ?? null)
            || VerifiedVenueIdentity::name($target['city']) !== VerifiedVenueIdentity::name((string) ($identity['city'] ?? ''))
            || ! $this->matchesAddress($target['address_line'], $identity)) {
            throw new RuntimeException('AEG venue identity or address differs from independent place proof.');
        }
        $verifiedZone = $this->timezones->resolve((float) $identity['latitude'],
            (float) $identity['longitude'], $deadline);
        $timezone = $verifiedZone['name'];
        if (($target['timezone'] ?? null) !== $timezone) {
            throw new RuntimeException('AEG timezone differs from independent venue timezone.');
        }
        $host = strtolower((string) parse_url($page, PHP_URL_HOST));
        $definition = [
            'enabled' => true, 'fetch_enabled' => true, 'official' => true, 'auto_publish' => true,
            'verified_at' => now()->toIso8601String(), 'name' => $venue['name'],
            'url' => $page, 'format' => 'aeg-official-calendar', 'aeg_feed_url' => $feedUrl,
            'aeg_venue_id' => (string) $target['venueId'],
            'aeg_feed_address_line' => $target['address_line'],
            'allowed_hosts' => [$host], 'ticket_hosts' => ['www.axs.com'],
            'artwork_hosts' => ['images.discovery-prod.axs.com'],
            'default_country_code' => 'US', 'default_city' => $identity['city'],
            'default_timezone' => $timezone, 'default_venue_name' => $target['title'],
            'verified_venue_identity' => $identity,
        ];
        $rows = $this->calendar->parse($feedBody, $page, [
            'aeg_calendar_url' => $page, 'aeg_venue_id' => $definition['aeg_venue_id'],
            'aeg_feed_address_line' => $definition['aeg_feed_address_line'],
            'country_code' => 'US', 'city' => $identity['city'],
            'timezone' => $timezone, 'venue_name' => $target['title'],
        ]);
        $valid = [];
        $titles = [];
        foreach ($rows as $row) {
            try {
                $facts = $this->normalizer->normalize($row, $definition);
                if ($facts['cancelled'] || CarbonImmutable::parse($facts['end_date'])->lte(now())
                    || ! is_string($facts['artwork_url']) || ! is_string($facts['external_ticket_url'])) {
                    continue;
                }
                $valid[] = $row;
                $titles[VerifiedVenueIdentity::name($facts['title'])] = true;
            } catch (\Throwable) {
                continue;
            }
        }
        if (count($valid) < 2 || count($titles) < 2) {
            throw new RuntimeException('AEG calendar needs two distinct complete future venue-bound announcements.');
        }

        return ['definition' => $definition, 'rows' => $valid, 'evidence' => [
            'authority' => 'wikidata-venue-worker-v1', 'provider_item' => $venue['id'],
            'provider_url' => 'https://www.wikidata.org/wiki/'.$venue['id'],
            'origin_host' => $host, 'claim_website' => $venue['website'],
            'claim_country' => $venue['country_code'], 'claim_latitude' => $venue['latitude'],
            'claim_longitude' => $venue['longitude'], 'identity' => $identity,
            'calendar_url' => $page, 'calendar_sha256' => hash('sha256', $pageBody),
            'aeg_feed_url' => $feedUrl, 'aeg_feed_sha256' => hash('sha256', $feedBody),
            'aeg_venue_id' => $definition['aeg_venue_id'],
            'verified_timezone' => $verifiedZone, 'verified_at' => now()->toIso8601String(),
            'raster_hosts' => $definition['artwork_hosts'],
            'explicit_ticket_hosts' => $definition['ticket_hosts'],
            'reviewed_exclusions' => $this->calendar->reviewIssues(),
        ]];
    }

    private function matchesAddress(string $line, array $identity): bool
    {
        if (! preg_match('/^([1-9]\d{0,5})\s+(.+),\s*([^,]+),\s*([A-Z]{2})\s+(\d{5}(?:-\d{4})?)$/D', $line, $parts)) {
            return false;
        }
        $map = $identity['verified_address'];
        $postcode = substr((string) ($map['postcode'] ?? ''), 0, 5);
        $state = strtoupper(trim((string) ($map['state_code'] ?? '')));

        return trim((string) ($map['housenumber'] ?? '')) === $parts[1]
            && $this->street((string) ($map['street'] ?? '')) === $this->street($parts[2])
            && VerifiedVenueIdentity::name($parts[3]) === VerifiedVenueIdentity::name((string) ($identity['city'] ?? ''))
            && $postcode !== '' && $postcode === substr($parts[5], 0, 5)
            && ($state === '' || $state === $parts[4]);
    }

    private function street(string $value): string
    {
        $aliases = ['w' => 'west', 'e' => 'east', 'n' => 'north', 's' => 'south',
            'blvd' => 'boulevard', 'st' => 'street', 'rd' => 'road', 'ave' => 'avenue',
            'dr' => 'drive', 'ln' => 'lane', 'pkwy' => 'parkway', 'pl' => 'place'];
        $words = preg_split('/[^a-z0-9]+/', strtolower($value), -1, PREG_SPLIT_NO_EMPTY);

        return implode(' ', array_map(static fn ($word) => $aliases[$word] ?? $word, $words));
    }
}
