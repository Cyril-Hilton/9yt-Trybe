<?php

namespace App\Console\Commands;

use App\Services\Discovery\WorldLocationCatalog;
use App\Services\EventSources\ConfiguredEventSources;
use App\Services\EventSources\DiscoveredSourceTrust;
use App\Services\EventSources\SourceRefreshCheckpoint;
use App\Services\EventSources\SourceUrlPolicy;
use App\Services\EventSources\VerifiedVenueIdentity;
use App\Services\EventSources\VenueCalendarVerifier;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/** Recover an attested venue whose former index has stopped yielding current shows. */
final class ReattestDiscoveredVenueSource extends Command
{
    protected $signature = 'events:reattest-discovered-venue
        {--source= : Exact existing dynamic venue source key}
        {--max-seconds=45 : Official-site verification budget, 1-60 seconds}
        {--apply : Replace the signed index after successful verification}';

    protected $description = 'Reverify a failing discovered venue from its already attested official identity page.';

    public function handle(DiscoveredSourceTrust $trust, VenueCalendarVerifier $verifier,
        SourceUrlPolicy $urls, WorldLocationCatalog $locations): int
    {
        $key = trim((string) $this->option('source'));
        $seconds = (string) $this->option('max-seconds');
        if (! preg_match('/^venue-q\d+-[a-f0-9]{8}$/D', $key)
            || ! ctype_digit($seconds) || (int) $seconds < 1 || (int) $seconds > 60) {
            $this->error('Provide one dynamic venue source key and a 1-60 second budget.');
            return self::FAILURE;
        }
        $lock = Cache::lock('events:reattest-discovered-venue:'.$key, (int) $seconds + 30);
        if (! $lock->get()) {
            $this->error('This venue re-attestation is already running.');
            return self::FAILURE;
        }
        try {
            $source = DB::table('event_sources')->where('key', $key)->first();
            if (! $source || $source->discovery_status !== 'verified' || ! $source->enabled
                || ! $source->is_official || ! $source->auto_publish
                || is_array(config('event_sources.sources.'.$key))) {
                throw new RuntimeException('An enabled, signed dynamic venue source is required.');
            }
            if (trim((string) $source->last_error) === ''
                || ($source->last_succeeded_at !== null && $source->last_succeeded_at >= now()->subDay()->toDateTimeString())) {
                throw new RuntimeException('This source has no confirmed stale-calendar failure.');
            }
            $retry = app(SourceRefreshCheckpoint::class)->get('events:source-refresh:retry:'.hash('sha256', $key), []);
            if ((int) ($retry['until'] ?? 0) > now()->timestamp) {
                throw new RuntimeException('The ordinary source cooldown is still active.');
            }
            $old = json_decode((string) $source->discovery_definition, true, 32, JSON_THROW_ON_ERROR);
            $evidence = json_decode((string) $source->verification_evidence, true, 32, JSON_THROW_ON_ERROR);
            if (! is_array($old) || ! is_array($evidence)
                || ! hash_equals($trust->signature($old, $evidence), (string) $source->discovery_signature)
                || ($evidence['authority'] ?? null) !== 'wikidata-venue-worker-v1'
                || ! preg_match('/^Q\d+$/D', (string) ($evidence['provider_item'] ?? ''))
                || ! in_array($old['format'] ?? '', ['venue-index-jsonld', 'venue-index-rows-jsonld', 'venue-jsonld-calendar'], true)
                || ! is_string($evidence['origin_host'] ?? null)
                || ($old['allowed_hosts'] ?? null) !== [$evidence['origin_host']]
                || ! preg_match('/^[A-Z]{2}$/D', (string) ($old['default_country_code'] ?? ''))
                || ($old['default_country_code'] ?? null) !== ($old['verified_venue_identity']['country_code'] ?? null)
                || ! is_numeric($evidence['claim_latitude'] ?? null)
                || ! is_numeric($evidence['claim_longitude'] ?? null)) {
                throw new RuntimeException('The old venue attestation is incomplete or changed.');
            }
            $host = $evidence['origin_host'];
            $document = (string) ($evidence['identity']['document_url'] ?? '');
            $urls->validate($document, [$host]);
            if ((string) parse_url($document, PHP_URL_HOST) !== $host) {
                throw new RuntimeException('The attested identity document changed host.');
            }
            $countryCode = $old['default_country_code'];
            $country = collect($locations->countries())->firstWhere('code', $countryCode);
            if (! is_array($country) || ! is_string($country['name'] ?? null)) {
                throw new RuntimeException('The verified venue country is missing from the offline catalog.');
            }
            $venue = [
                'id' => $evidence['provider_item'], 'name' => (string) ($old['verified_venue_identity']['name'] ?? $old['name']),
                'aliases' => [], 'website' => $document,
                'country_code' => $countryCode, 'country_name' => $country['name'],
                'latitude' => (float) $evidence['claim_latitude'],
                'longitude' => (float) $evidence['claim_longitude'],
            ];
            $proof = $verifier->verify($venue, microtime(true) + (int) $seconds, true);
            $new = $proof['definition'];
            $newEvidence = $proof['evidence'];
            $newIdentity = $new['verified_venue_identity'] ?? [];
            if (! in_array($new['format'] ?? '', ['venue-index-jsonld', 'venue-index-rows-jsonld', 'venue-jsonld-calendar'], true)
                || ($new['allowed_hosts'] ?? null) !== [$host]
                || ($new['default_country_code'] ?? null) !== $countryCode
                || ($newIdentity['country_code'] ?? null) !== $countryCode
                || ($newEvidence['origin_host'] ?? null) !== $host
                || ($newEvidence['provider_item'] ?? null) !== $evidence['provider_item']
                || count($proof['rows'] ?? []) < 2
                || ! is_numeric($newIdentity['latitude'] ?? null)
                || ! is_numeric($newIdentity['longitude'] ?? null)
                || VerifiedVenueIdentity::distance((float) $evidence['claim_latitude'],
                    (float) $evidence['claim_longitude'], (float) $newIdentity['latitude'],
                    (float) $newIdentity['longitude']) > 2) {
                throw new RuntimeException('The new official index did not prove two future shows at the same venue.');
            }
            $urls->validate((string) ($new['url'] ?? ''), [$host]);
            $this->line(json_encode(['source' => $key, 'old_index' => $old['url'],
                'verified_index' => $new['url'], 'future_rows' => count($proof['rows']),
                'status' => $this->option('apply') ? 'reattested_pending_refresh' : 'verified_preview'],
                JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
            if (! $this->option('apply')) {
                return self::SUCCESS;
            }
            $oldSignature = (string) $source->discovery_signature;
            DB::transaction(function () use ($key, $oldSignature, $new, $newEvidence, $trust): void {
                $current = DB::table('event_sources')->where('key', $key)->lockForUpdate()->first();
                if (! $current || $current->discovery_status !== 'verified' || ! $current->enabled
                    || ! $current->is_official || ! $current->auto_publish
                    || ! hash_equals($oldSignature, (string) $current->discovery_signature)) {
                    throw new RuntimeException('The source changed during re-attestation.');
                }
                DB::table('event_sources')->where('key', $key)->update([
                    'url' => $new['url'], 'format' => $new['format'],
                    'discovery_definition' => json_encode($new, JSON_THROW_ON_ERROR),
                    'verification_evidence' => json_encode($newEvidence, JSON_THROW_ON_ERROR),
                    'discovery_signature' => $trust->signature($new, $newEvidence),
                    'verified_at' => now(), 'updated_at' => now(),
                    // Keep last_error and last_succeeded_at until an actual refresh succeeds.
                ]);
            });
            return self::SUCCESS;
        } catch (Throwable $exception) {
            $this->error($exception->getMessage());
            return self::FAILURE;
        } finally {
            $lock->release();
        }
    }
}
