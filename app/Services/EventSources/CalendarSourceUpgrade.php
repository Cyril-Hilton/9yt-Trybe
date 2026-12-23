<?php

namespace App\Services\EventSources;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

/** Revisit attested single-event sources without broadening their trust from feed data. */
final class CalendarSourceUpgrade
{
    public const HEALTH_KEY = 'events:calendar-upgrade:health';

    public function __construct(private VenueCalendarVerifier $verifier, private DiscoveredSourceTrust $trust,
        private VerifiedTribeRestUpgrade $restUpgrade) {}

    public function run(int $seconds = 35, ?string $onlyKey = null): array
    {
        $seconds = max(1, min(45, $seconds));
        $deadline = microtime(true) + $seconds;
        $report = ['at' => now()->toIso8601String(), 'status' => 'no_candidate', 'attempted' => 0,
            'upgraded' => 0, 'held' => 0, 'source_key' => null];
        $trusted = $this->trust->definitions();
        $query = DB::table('event_sources')->where('discovery_status', 'verified')
            ->where('enabled', true)->where('is_official', true)->where('format', 'jsonld')
            ->orderBy('id');
        if ($onlyKey !== null) {
            $query->where('key', $onlyKey);
        }

        foreach ($query->get() as $source) {
            if (($trusted[$source->key]['format'] ?? null) !== 'jsonld') {
                continue;
            }
            $cooldown = 'events:calendar-upgrade:attempt:'.$source->id;
            if ($onlyKey === null && Cache::has($cooldown)) {
                continue;
            }
            $candidate = DB::table('venue_calendar_candidates')->where('event_source_id', $source->id)
                ->where('status', 'verified')->first();
            $venue = $candidate ? json_decode((string) $candidate->provider_evidence, true) : null;
            $oldEvidence = json_decode((string) $source->verification_evidence, true);
            if (! is_array($venue) || ! is_array($oldEvidence)
                || ($venue['id'] ?? null) !== ($oldEvidence['provider_item'] ?? null)
                || ($venue['website'] ?? null) !== ($oldEvidence['claim_website'] ?? null)) {
                continue;
            }
            // One bounded remote verification per run. Retry after a day;
            // a new announcement or repaired venue site may change the result.
            Cache::put($cooldown, true, now()->addDay());
            $report['attempted'] = 1;
            $report['source_key'] = $source->key;
            try {
                // A verified venue's own Events Calendar REST feed can expose
                // future announcements even when its HTML calendar has no
                // complete JSON-LD. Verify the same venue on every feed row.
                try {
                    $result = $this->restUpgrade->verify($venue, $trusted[$source->key], $oldEvidence, $deadline);
                } catch (Throwable) {
                    $result = $this->verifier->verify($venue, $deadline, true);
                }
                $definition = $result['definition'];
                $evidence = $result['evidence'];
                if (! in_array($definition['format'] ?? null, ['venue-index-jsonld', 'venue-index-rows-jsonld', 'venue-jsonld-calendar', 'ics', 'tribe-rest'], true)
                    || ($evidence['provider_item'] ?? null) !== ($oldEvidence['provider_item'] ?? null)) {
                    throw new \RuntimeException('No repeatable official calendar was verified.');
                }
                $signature = $this->trust->signature($definition, $evidence);
                DB::transaction(function () use ($source, $candidate, $definition, $evidence, $signature): void {
                    $changed = DB::table('event_sources')->where('id', $source->id)
                        ->where('discovery_signature', $source->discovery_signature)
                        ->where('enabled', true)->where('format', 'jsonld')->update([
                            'url' => $definition['url'], 'format' => $definition['format'],
                            'discovery_definition' => json_encode($definition, JSON_THROW_ON_ERROR),
                            'verification_evidence' => json_encode($evidence, JSON_THROW_ON_ERROR),
                            'discovery_signature' => $signature, 'verified_at' => now(), 'updated_at' => now(),
                        ]);
                    if ($changed !== 1) {
                        throw new \RuntimeException('Source changed during verification.');
                    }
                    DB::table('venue_calendar_candidates')->where('id', $candidate->id)
                        ->where('event_source_id', $source->id)->update([
                            'verification_evidence' => json_encode($evidence, JSON_THROW_ON_ERROR),
                            'review_reason' => null, 'updated_at' => now(),
                        ]);
                });
                $report['status'] = 'upgraded';
                $report['upgraded'] = 1;
            } catch (Throwable) {
                // The existing signed source remains available. A missing
                // index, timeout or changed site is not permission to invent one.
                $report['status'] = 'held';
                $report['held'] = 1;
            }
            break;
        }
        Cache::put(self::HEALTH_KEY, $report, now()->addDays(7));

        return $report;
    }
}
