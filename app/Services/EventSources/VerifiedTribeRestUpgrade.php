<?php

namespace App\Services\EventSources;

use Carbon\CarbonImmutable;
use RuntimeException;
use Throwable;

/** Promote a signed, single-event venue source only after its own REST feed proves repeatability. */
final class VerifiedTribeRestUpgrade
{
    private const CULTURAL_CATEGORIES = ['Concert', 'Theater', 'Theatre', 'Comedy', 'Dance',
        'Film', 'Festival', 'Music', 'Live Music', 'Performance', 'Nightlife'];

    public function __construct(private EventSourceFetcher $fetcher, private TribeRestCalendar $calendar,
        private VerifiedVenueTimezone $timezones, private AnnouncedEventNormalizer $normalizer) {}

    public function verify(array $venue, array $old, array $evidence, float $deadline): array
    {
        $host = $evidence['origin_host'] ?? null;
        $identity = $old['verified_venue_identity'] ?? null;
        if (! is_string($host) || ($old['allowed_hosts'] ?? null) !== [$host]
            || ! is_array($identity) || ($identity['country_code'] ?? null) !== ($venue['country_code'] ?? null)
            || ($evidence['identity'] ?? null) !== $identity || $deadline - microtime(true) < 3.0) {
            throw new RuntimeException('The existing venue identity cannot authorize this calendar.');
        }
        $url = 'https://'.$host.'/wp-json/tribe/events/v1/events?start_date=now&per_page=50';
        $body = $this->fetcher->fetch(['url' => $url, 'allowed_hosts' => [$host],
            '_timeout' => min(8.0, $deadline - microtime(true))]);
        $timezone = $this->timezones->resolve((float) $identity['latitude'],
            (float) $identity['longitude'], $deadline)['name'];
        $countryNames = array_values(array_unique(array_filter([
            $venue['country_name'] ?? null, $venue['country_code'] ?? null,
        ], 'is_string')));
        $definition = [...$old, 'url' => $url, 'format' => 'tribe-rest',
            'default_timezone' => $timezone, 'timezone' => $timezone,
            'country_code' => $identity['country_code'], 'country_names' => $countryNames,
            'include_categories' => self::CULTURAL_CATEGORIES,
            'event_id_from_url' => true, 'verified_at' => now()->toIso8601String()];
        $rows = $this->calendar->parse($body, $url, $definition);
        $eligible = [];
        foreach ($rows as $row) {
            try {
                $facts = $this->normalizer->normalize($row, $definition);
                if (! $facts['cancelled'] && CarbonImmutable::parse($facts['end_date'])->isFuture()
                    && CarbonImmutable::parse($facts['start_date'])->lte(AnnouncedEventHorizon::limit())) {
                    $eligible[$row['source_url']] = $row;
                }
            } catch (Throwable) {
                // A mixed-venue feed never widens the attested venue identity.
            }
        }
        if (count($eligible) < 2) {
            throw new RuntimeException('The official REST feed has fewer than two future cultural events at this venue.');
        }
        $proof = [...$evidence, 'calendar_url' => $url, 'calendar_sha256' => hash('sha256', $body),
            'verified_at' => now()->toIso8601String(), 'verified_timezone' => $timezone,
            'rest_venue_event_count' => count($eligible)];

        return ['definition' => $definition, 'evidence' => $proof, 'rows' => array_values($eligible)];
    }
}
