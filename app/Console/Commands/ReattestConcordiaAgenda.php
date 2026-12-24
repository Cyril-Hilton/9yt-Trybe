<?php

namespace App\Console\Commands;

use App\Services\EventSources\DiscoveredSourceTrust;
use App\Services\EventSources\EventSourceFetcher;
use App\Services\EventSources\SourceRefreshCheckpoint;
use App\Services\EventSources\SourceUrlPolicy;
use App\Services\EventSources\VenueCalendarIndex;
use App\Services\EventSources\VenueCalendarVerifier;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/** Re-attest one known venue when its original official locale stops listing shows. */
class ReattestConcordiaAgenda extends Command
{
    private const KEY = 'venue-q13475287-f18e9751';
    private const HOST = 'www.concordia.nl';
    private const INDEX = 'https://www.concordia.nl/en/agenda';
    private const PAGE_TWO = self::INDEX.'?page=2';

    protected $signature = 'events:reattest-concordia {--apply : Save the newly verified index after review}';

    protected $description = 'Verify both official Concordia agenda pages and re-sign the existing discovered source.';

    public function handle(DiscoveredSourceTrust $trust, EventSourceFetcher $fetcher,
        VenueCalendarVerifier $verifier, VenueCalendarIndex $index, SourceUrlPolicy $urls): int
    {
        try {
            $row = DB::table('event_sources')->where('key', self::KEY)->first();
            if (! $row || $row->discovery_status !== 'verified' || ! $row->is_official) {
                throw new RuntimeException('The previously verified Concordia source is unavailable.');
            }
            $oldDefinition = json_decode((string) $row->discovery_definition, true, 32, JSON_THROW_ON_ERROR);
            $oldEvidence = json_decode((string) $row->verification_evidence, true, 32, JSON_THROW_ON_ERROR);
            if (! hash_equals($trust->signature($oldDefinition, $oldEvidence), (string) $row->discovery_signature)
                || ($oldEvidence['authority'] ?? null) !== 'wikidata-venue-worker-v1'
                || ($oldEvidence['provider_item'] ?? null) !== 'Q13475287'
                || ($oldEvidence['origin_host'] ?? null) !== self::HOST
                || ($oldDefinition['allowed_hosts'] ?? null) !== [self::HOST]) {
                throw new RuntimeException('The existing venue attestation does not match Concordia.');
            }
            $retry = app(SourceRefreshCheckpoint::class)->get('events:source-refresh:retry:'.hash('sha256', self::KEY), []);
            if ((int) ($retry['until'] ?? 0) > now()->timestamp) {
                throw new RuntimeException('The source cooldown is still active.');
            }
            $urls->validate(self::INDEX, [self::HOST]);
            $body = $fetcher->fetch(['url' => self::INDEX, 'allowed_hosts' => [self::HOST], '_timeout' => 8]);
            if (! preg_match('~<a\b[^>]*\bhref\s*=\s*["\'](?:(?:https://www\.concordia\.nl)?/en/agenda)?\?page=2["\']~i', $body)) {
                throw new RuntimeException('The official first page no longer links to page two.');
            }
            if ($index->details($body, self::INDEX, self::HOST) === []) {
                throw new RuntimeException('The official English agenda has no event detail links.');
            }
            $venue = [
                'id' => 'Q13475287',
                'name' => $oldDefinition['name'],
                'aliases' => [],
                'website' => self::INDEX,
                'country_code' => 'NL',
                'country_name' => 'Netherlands',
                'latitude' => $oldEvidence['claim_latitude'],
                'longitude' => $oldEvidence['claim_longitude'],
            ];
            $first = $verifier->verify($venue, microtime(true) + 45, true);
            $second = $verifier->verify([...$venue, 'website' => self::PAGE_TWO], microtime(true) + 45, true);
            foreach ([$first, $second] as $position => $proof) {
                $expected = $position === 0 ? self::INDEX : self::PAGE_TWO;
                if (($proof['definition']['url'] ?? null) !== $expected
                    || ($proof['definition']['format'] ?? null) !== 'venue-index-jsonld'
                    || ($proof['evidence']['origin_host'] ?? null) !== self::HOST
                    || ($proof['evidence']['provider_item'] ?? null) !== 'Q13475287'
                    || ($proof['definition']['default_country_code'] ?? null) !== 'NL'
                    || ($proof['definition']['default_city'] ?? null) !== 'Enschede'
                    || ($proof['rows'] ?? []) === []
                    || ! collect($proof['rows'])->contains(fn ($event) => is_string($event['artwork_url'] ?? null)
                        && str_starts_with($event['artwork_url'], 'https://'.self::HOST.'/'))) {
                    throw new RuntimeException('The official agenda page did not prove future Concordia events.');
                }
                $artworkUrl = collect($proof['rows'])->first(fn ($event) => is_string($event['artwork_url'] ?? null)
                    && str_starts_with($event['artwork_url'], 'https://'.self::HOST.'/'))['artwork_url'];
                $image = $fetcher->fetch(['url' => $artworkUrl, 'allowed_hosts' => [self::HOST], '_timeout' => 4]);
                $dimensions = @getimagesizefromstring($image);
                if (! is_array($dimensions) || ($dimensions[0] ?? 0) < 120 || ($dimensions[1] ?? 0) < 120
                    || ! in_array($dimensions['mime'] ?? '', ['image/jpeg', 'image/png', 'image/webp', 'image/gif', 'image/avif'], true)) {
                    throw new RuntimeException('The official agenda artwork could not be verified.');
                }
            }
            $firstUrls = array_column($first['rows'], 'source_url');
            $secondUrls = array_column($second['rows'], 'source_url');
            if (array_diff($secondUrls, $firstUrls) === []) {
                throw new RuntimeException('Page two did not prove a distinct future event.');
            }
            $definition = $first['definition'];
            $definition['pages'] = [self::INDEX, self::PAGE_TWO];
            $evidence = $first['evidence'];
            $evidence['second_index_url'] = self::PAGE_TWO;
            $evidence['second_index_sha256'] = $second['evidence']['index_sha256'] ?? null;
            $evidence['second_verified_at'] = $second['evidence']['verified_at'] ?? null;
            if (! is_string($evidence['second_index_sha256']) || strlen($evidence['second_index_sha256']) !== 64) {
                throw new RuntimeException('Page two did not provide a verified index digest.');
            }
            $this->line(json_encode(['source' => self::KEY, 'pages' => $definition['pages'],
                'first_page_events' => count($first['rows']), 'second_page_events' => count($second['rows']),
                'status' => $this->option('apply') ? 'reattested' : 'verified_preview'], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
            if (! $this->option('apply')) {
                return self::SUCCESS;
            }
            $previousSignature = (string) $row->discovery_signature;
            DB::transaction(function () use ($trust, $definition, $evidence, $previousSignature): void {
                $source = DB::table('event_sources')->where('key', self::KEY)->lockForUpdate()->first();
                if (! $source || $source->discovery_status !== 'verified'
                    || ! hash_equals($previousSignature, (string) $source->discovery_signature)) {
                    throw new RuntimeException('The source changed during re-attestation.');
                }
                DB::table('event_sources')->where('key', self::KEY)->update([
                    'url' => self::INDEX,
                    'format' => 'venue-index-jsonld',
                    'discovery_definition' => json_encode($definition, JSON_THROW_ON_ERROR),
                    'verification_evidence' => json_encode($evidence, JSON_THROW_ON_ERROR),
                    'discovery_signature' => $trust->signature($definition, $evidence),
                    'verified_at' => now(), 'updated_at' => now(),
                ]);
            });
            return self::SUCCESS;
        } catch (Throwable $exception) {
            $this->error($exception->getMessage());
            return self::FAILURE;
        }
    }
}
