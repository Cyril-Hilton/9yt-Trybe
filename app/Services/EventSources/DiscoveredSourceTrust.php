<?php

namespace App\Services\EventSources;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Throwable;

/** Only a server-side verifier can attest a dynamic definition; a feed cannot grant trust. */
class DiscoveredSourceTrust
{
    public function signature(array $definition, array $evidence): string
    {
        $key = (string) config('app.key');
        if ($key === '') {
            throw new RuntimeException('A configured application key is required to verify discovered calendars.');
        }

        return hash_hmac('sha256', json_encode($this->canonical([$definition, $evidence]), JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), $key);
    }

    public function definitions(): array
    {
        if (! Schema::hasTable('event_sources') || ! Schema::hasColumn('event_sources', 'discovery_definition')) {
            return [];
        }
        $definitions = [];
        foreach (DB::table('event_sources')->where('discovery_status', 'verified')->whereNotNull('discovery_signature')->get() as $row) {
            try {
                $definition = json_decode($row->discovery_definition ?? '', true, 32, JSON_THROW_ON_ERROR);
                $evidence = json_decode($row->verification_evidence ?? '', true, 32, JSON_THROW_ON_ERROR);
                $venueAuthority = ($evidence['authority'] ?? '') === 'wikidata-venue-worker-v1';
                $geoPlaceId = $evidence['provider_place_id'] ?? null;
                $geoAuthority = ($evidence['authority'] ?? '') === 'geoapify-venue-worker-v1'
                    && is_string($geoPlaceId) && $geoPlaceId !== '' && strlen($geoPlaceId) <= 200
                    && ($evidence['provider_item'] ?? '') === 'gp-'.substr(hash('sha256', $geoPlaceId), 0, 24)
                    && is_array($evidence['identity'] ?? null)
                    && (isset($evidence['identity']['verified_address'])
                        || ($evidence['identity']['publisher_geo_100m'] ?? false) === true)
                    && ($definition['verified_venue_identity'] ?? null) === $evidence['identity']
                    && ($definition['allowed_hosts'] ?? []) === [$evidence['origin_host'] ?? '']
                    && ($definition['default_country_code'] ?? null) === ($evidence['claim_country'] ?? null)
                    && preg_replace('/^www\./', '', strtolower((string) parse_url((string) ($evidence['claim_website'] ?? ''), PHP_URL_HOST)))
                        === preg_replace('/^www\./', '', strtolower((string) ($evidence['origin_host'] ?? '')));
                $organizerAuthority = ($evidence['authority'] ?? '') === 'official-organizer-ics-v1'
                    && ($definition['organizer_calendar'] ?? false) === true
                    && ($definition['format'] ?? '') === 'ics'
                    && ($definition['url'] ?? null) === ($evidence['feed_url'] ?? null)
                    && ($definition['allowed_hosts'] ?? null) === ($evidence['allowed_hosts'] ?? null)
                    && ($definition['default_country_code'] ?? null) === ($evidence['country_code'] ?? null)
                    && ($definition['organizer_geo_anchor'] ?? null) === ($evidence['organizer_geo_anchor'] ?? null)
                    && ($definition['verified_organizer_identity']['provider_item'] ?? null) === ($evidence['provider_item'] ?? null);
                if (! is_array($definition) || ! is_array($evidence) || (! $venueAuthority && ! $geoAuthority && ! $organizerAuthority)
                    || ! $row->verified_at || CarbonImmutable::parse($row->verified_at)->isFuture()
                    || ! hash_equals($this->signature($definition, $evidence), $row->discovery_signature)
                    || ! in_array($definition['format'] ?? null, ['jsonld', 'venue-index-jsonld', 'venue-index-rows-jsonld', 'venue-jsonld-calendar', 'ics', 'tribe-rest', 'act-calendar', 'aeg-official-calendar'], true)
                    || (($definition['format'] ?? null) === 'aeg-official-calendar'
                        && (! $venueAuthority
                            || ($definition['aeg_feed_url'] ?? null) !== ($evidence['aeg_feed_url'] ?? null)
                            || ($definition['aeg_venue_id'] ?? null) !== ($evidence['aeg_venue_id'] ?? null)
                            || ($definition['default_timezone'] ?? null) !== ($evidence['verified_timezone']['name'] ?? null)
                            || ($definition['default_country_code'] ?? null) !== 'US'
                            || ($definition['ticket_hosts'] ?? null) !== ['www.axs.com']
                            || ($definition['artwork_hosts'] ?? null) !== ['images.discovery-prod.axs.com']
                            || ! isset($evidence['identity']['verified_address'])))
                    || ($geoAuthority && ($definition['format'] ?? null) === 'aeg-official-calendar')
                    || ($venueAuthority && (empty($definition['verified_venue_identity'])
                        || ($definition['allowed_hosts'] ?? []) !== [$evidence['origin_host'] ?? '']))) {
                    continue;
                }
                app(SourceUrlPolicy::class)->validate($definition['url'], $definition['allowed_hosts']);
                // Human pauses may reduce authority; the attested definition cannot undo them.
                $definition['enabled'] = (bool) $row->enabled && (bool) ($definition['enabled'] ?? false);
                $definition['auto_publish'] = (bool) $row->auto_publish && (bool) ($definition['auto_publish'] ?? false);
                $definition['official'] = (bool) $row->is_official && (bool) ($definition['official'] ?? false);
                $definitions[$row->key] = $definition;
            } catch (Throwable) {
                continue;
            }
        }

        return $definitions;
    }

    private function canonical(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }
        if (! array_is_list($value)) {
            ksort($value);
        }
        foreach ($value as $key => $child) {
            $value[$key] = $this->canonical($child);
        }

        return $value;
    }
}
