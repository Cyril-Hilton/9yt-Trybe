<?php

namespace App\Services\EventSources;

use App\Models\Event;
use App\Models\EventSourceRecord;
use App\Services\Operations\OperationsAgent;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Throwable;

/** Quiet, bounded follow-up of missing imported flyers; never infer artwork from a venue logo. */
class EventArtworkRecovery
{
    public const HEALTH_KEY = 'events:artwork-recovery:last-run';

    private const OPEN = ['pending', 'needs_review'];

    /** A bounded run checks at most eight cases; recurring performances share one official page. */
    private array $hdkPages = [];

    public function __construct(
        private ConfiguredEventSources $sources,
        private SourceUrlPolicy $urls,
        private EventSourceFetcher $fetcher,
        private EventFeedParser $parser,
        private SourceArtworkCache $artwork,
        private AnnouncedEventImporter $importer,
    ) {}

    public function run(int $limit = 3, int $seconds = 25, ?string $sourceKey = null): array
    {
        $this->hdkPages = [];
        if (! Schema::hasTable('event_artwork_cases')) {
            throw new RuntimeException('The artwork follow-up migration must be installed.');
        }
        $deadline = microtime(true) + min(45, max(1, $seconds));
        $report = ['at' => now()->toIso8601String(), 'scanned' => 0, 'queued' => 0, 'attempted' => 0, 'recovered' => 0, 'needs_review' => 0, 'protected' => 0];
        $this->audit($report, $deadline, $sourceKey);
        $cases = DB::table('event_artwork_cases')->whereIn('status', self::OPEN)
            ->when($sourceKey !== null, fn ($query) => $query->whereIn('event_source_record_id', $this->recordIds($sourceKey)))
            ->where(fn ($query) => $query->whereNull('next_attempt_at')->orWhere('next_attempt_at', '<=', now()))
            ->orderBy('next_attempt_at')->orderBy('id')->limit(min(8, max(1, $limit)))->get();
        foreach ($cases as $case) {
            if (microtime(true) >= $deadline - 1) {
                break;
            }
            $report['attempted']++;
            $result = $this->recover($case, $deadline);
            $report[$result]++;
        }
        $report['open_cases'] = DB::table('event_artwork_cases')->whereIn('status', self::OPEN)->count();
        $report['by_source'] = DB::table('event_artwork_cases as cases')->join('event_source_records as records', 'records.id', '=', 'cases.event_source_record_id')
            ->join('event_sources as sources', 'sources.id', '=', 'records.event_source_id')->whereIn('cases.status', self::OPEN)
            ->groupBy('sources.key')->orderByDesc('total')->limit(30)->selectRaw('sources.key, COUNT(*) as total')->pluck('total', 'key')->all();
        $report['by_city'] = DB::table('event_artwork_cases as cases')->join('events', 'events.id', '=', 'cases.event_id')->whereIn('cases.status', self::OPEN)
            ->groupBy('events.country_code', 'events.city')->orderByDesc('total')->limit(30)->selectRaw('events.country_code, events.city, COUNT(*) as total')->get()->all();
        $cacheRun = Cache::get('events:cache-artwork:last-run', []);
        $report['latest_cache_failures'] = (int) ($cacheRun['failed'] ?? 0);
        $this->incident($report['open_cases'], ! $report['audit_partial']);
        Cache::put(self::HEALTH_KEY, $report, now()->addDays(7));

        return $report;
    }

    private function recordIds(string $sourceKey)
    {
        return DB::table('event_source_records as records')->join('event_sources as sources', 'sources.id', '=', 'records.event_source_id')
            ->where('sources.key', $sourceKey)->select('records.id');
    }

    private function upcoming(?string $sourceKey = null)
    {
        return Event::query()->where('status', 'approved')->where('is_external', true)
            ->whereNotNull('event_source_record_id')->where('end_date', '>=', now())
            ->when($sourceKey !== null, fn ($query) => $query->whereIn('event_source_record_id', $this->recordIds($sourceKey)));
    }

    /** Rotate the scan so large inventories cannot leave later events unchecked. */
    private function audit(array &$report, float $deadline, ?string $sourceKey = null): void
    {
        DB::table('event_artwork_cases')->whereIn('status', self::OPEN)
            ->when($sourceKey !== null, fn ($query) => $query->whereIn('event_source_record_id', $this->recordIds($sourceKey)))
            ->whereNotIn('event_id', $this->upcoming($sourceKey)->select('id'))
            ->update(['status' => 'resolved', 'reason' => 'listing_no_longer_upcoming', 'resolved_at' => now(), 'next_attempt_at' => null, 'updated_at' => now()]);
        $cursorKey = $sourceKey === null ? 'events:artwork-recovery:cursor' : 'events:artwork-recovery:cursor:'.hash('sha256', $sourceKey);
        $cursor = (int) Cache::get($cursorKey, 0);
        $events = $this->upcoming($sourceKey)->where('id', '>', $cursor)->with('sourceRecord.source')->orderBy('id')->limit(501)->get();
        if ($events->isEmpty() && $cursor > 0) {
            $events = $this->upcoming($sourceKey)->with('sourceRecord.source')->orderBy('id')->limit(501)->get();
        }
        $report['audit_partial'] = $events->count() > 500;
        $existingCases = DB::table('event_artwork_cases')->whereIn('event_id', $events->take(500)->pluck('id'))->get()->keyBy('event_id');
        $lastScanned = $cursor;
        foreach ($events->take(500) as $event) {
            if (microtime(true) >= $deadline - 1) {
                $report['audit_partial'] = true;
                break;
            }
            $report['scanned']++;
            $lastScanned = $event->id;
            $existing = $existingCases->get($event->id);
            if (EventArtwork::isSpecific($event->banner_image) || ! $this->sourceOwned($event, $event->sourceRecord)) {
                if ($existing && in_array($existing->status, self::OPEN, true)) {
                    DB::table('event_artwork_cases')->where('id', $existing->id)
                        ->update(['status' => 'resolved', 'reason' => 'artwork_supplied_or_editorial_control', 'resolved_at' => now(), 'next_attempt_at' => null, 'updated_at' => now()]);
                }

                continue;
            }
            if (! $existing) {
                DB::table('event_artwork_cases')->insertOrIgnore(['event_id' => $event->id, 'event_source_record_id' => $event->event_source_record_id,
                    'status' => 'pending', 'reason' => 'missing_specific_artwork', 'attempts' => 0, 'next_attempt_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
                $report['queued']++;
            } elseif (! in_array($existing->status, self::OPEN, true)) {
                DB::table('event_artwork_cases')->where('id', $existing->id)->update(['status' => 'pending', 'reason' => 'missing_specific_artwork', 'next_attempt_at' => now(), 'resolved_at' => null, 'updated_at' => now()]);
            }
        }
        Cache::put($cursorKey, $report['audit_partial'] ? $lastScanned : 0, now()->addDays(30));
    }

    private function sourceOwned(Event $event, ?EventSourceRecord $record): bool
    {
        return $record && $record->source && $record->review_status === 'imported' && $record->source->canAutoPublish()
            && ! EventArtwork::isSpecific($record->payload['artwork_url'] ?? null)
            && (! $event->banner_image || str_starts_with($event->banner_image, 'https://'))
            && $this->importer->isManaged($event, $record);
    }

    private function recover(object $case, float $deadline): string
    {
        $event = Event::with('sourceRecord.source')->find($case->event_id);
        $record = $event?->sourceRecord;
        if (! $event || $event->status !== 'approved' || $event->end_date->lt(now())
            || ! $this->sourceOwned($event, $record) || EventArtwork::isSpecific($event->banner_image)) {
            $this->finish($case->id, 'resolved', 'artwork_supplied_or_editorial_control');

            return 'protected';
        }
        $reason = 'source_page_unavailable';
        try {
            $definition = $this->sources->definition($record->source->key);
            if (empty($definition['enabled']) || empty($definition['official']) || empty($definition['auto_publish'])) {
                throw new RuntimeException('The source is paused or unverified.');
            }
            $sourceUrl = $this->urls->validate((string) $record->source_url, $definition['allowed_hosts'] ?? []);
            $isHdk = $record->source->key === 'venue-q1734009-21561734';
            $body = $isHdk && isset($this->hdkPages[$sourceUrl])
                ? $this->hdkPages[$sourceUrl]
                : $this->fetcher->fetch([...$definition, 'url' => $sourceUrl, 'format' => 'jsonld', '_timeout' => min(5, max(0.2, ($deadline - microtime(true)) / 2))]);
            if ($isHdk) {
                // Cache only a successful response, and only within this bounded
                // batch. Later runs recheck the publisher for changed artwork.
                $this->hdkPages[$sourceUrl] = $body;
            }
            $reason = 'no_exact_structured_event_artwork';
            if ($record->source->key === 'venue-q113045495-13d0a5ff') {
                $reason = 'no_exact_official_production_artwork';
                $url = app(DresdenProductionArtwork::class)->recover($body, $record->payload, $definition,
                    max(1, min(6, (int) floor($deadline - microtime(true) - 2))));
                if ($url === null) {
                    throw new RuntimeException('No matching official production image.');
                }
            } elseif ($record->source->key === 'venue-q1734009-21561734') {
                $reason = 'no_exact_official_production_artwork';
                $url = app(HdkProductionArtwork::class)->recover($sourceUrl, $body, $record->payload, $definition);
                if ($url === null) {
                    throw new RuntimeException('No matching official production image.');
                }
            } else {
                $rows = $this->parser->parse($body, 'jsonld', $sourceUrl, [
                    'timezone' => $record->payload['timezone'] ?? 'UTC', 'country_code' => $record->payload['country_code'] ?? null,
                ]);
                $images = [];
                foreach ($rows as $row) {
                    $row = app(VerifiedVenueIdentity::class)->bind($row, $definition);
                    if ($this->matches($row, $record) && EventArtwork::isSpecific($row['artwork_url'] ?? null)) {
                        $image = $this->urls->validate($row['artwork_url'], $definition['artwork_hosts'] ?? []);
                        $images[$image] = true;
                    }
                }
                if (count($images) !== 1) {
                    throw new RuntimeException('A single matching event image is required.');
                }
                $url = array_key_first($images);
            }
            $reason = 'artwork_download_or_validation_failed';
            $preview = clone $event;
            $previewRecord = clone $record;
            $preview->banner_image = $url;
            $previewRecord->payload = [...$record->payload, 'artwork_url' => $url];
            $preview->setRelation('sourceRecord', $previewRecord);
            if (microtime(true) >= $deadline - 1) {
                throw new RuntimeException('The bounded batch needs to resume later.');
            }
            $cached = $this->artwork->refresh($preview, max(1, min(5, (int) floor($deadline - microtime(true)))));
            if (! in_array($cached['status'], ['cached', 'fresh'], true) || ! $this->artwork->cachedPath($url)) {
                throw new RuntimeException('Artwork was not safely cached.');
            }
            $changed = DB::transaction(function () use ($event, $record, $url): bool {
                $current = Event::whereKey($event->id)->lockForUpdate()->first();
                $sourceRecord = EventSourceRecord::whereKey($record->id)->lockForUpdate()->with('source')->first();
                if (! $current || $current->status !== 'approved' || $current->end_date->lt(now())
                    || ! $this->sourceOwned($current, $sourceRecord) || EventArtwork::isSpecific($current->banner_image)
                    || $sourceRecord->payload !== $record->payload) {
                    return false;
                }
                $payload = [...$sourceRecord->payload, 'artwork_url' => $url];
                $sourceRecord->fill(['payload' => $payload, 'payload_hash' => hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR))])->save();
                $current->fill(['banner_image' => $url])->saveQuietly();
                $this->importer->invalidatePublicCache();

                return true;
            });
            $imageEvidence = in_array($record->source->key, ['venue-q113045495-13d0a5ff', 'venue-q1734009-21561734'], true)
                ? 'verified_official_production_image' : 'verified_structured_event_image';
            $this->finish($case->id, $changed ? 'recovered' : 'resolved', $changed ? $imageEvidence : 'editorial_change_preserved',
                ['source_url' => $sourceUrl, 'artwork_sha256' => hash('sha256', $url), 'verified_at' => now()->toIso8601String()]);

            return $changed ? 'recovered' : 'protected';
        } catch (Throwable) {
            $attempts = min(16, (int) $case->attempts + 1);
            DB::table('event_artwork_cases')->where('id', $case->id)->update(['status' => 'needs_review', 'reason' => $reason, 'attempts' => $attempts,
                'last_attempt_at' => now(), 'next_attempt_at' => now()->addSeconds(min(86400, 3600 * (2 ** ($attempts - 1)))), 'updated_at' => now()]);

            return 'needs_review';
        }
    }

    private function matches(array $row, EventSourceRecord $record): bool
    {
        $payload = $record->payload;
        if (($row['id'] ?? null) !== $record->external_id && ($row['source_url'] ?? null) !== $record->source_url) {
            return false;
        }
        if (VerifiedVenueIdentity::name($row['title'] ?? '') !== VerifiedVenueIdentity::name($payload['title'] ?? '')
            || ! empty($row['recurrence']) || ! in_array($row['event_status'] ?? null, [null, 'scheduled', 'EventScheduled', 'https://schema.org/EventScheduled', 'http://schema.org/EventScheduled'], true)) {
            return false;
        }
        if (! empty($row['venue_name']) && ! empty($payload['venue_name'])
            && VerifiedVenueIdentity::name($row['venue_name']) !== VerifiedVenueIdentity::name($payload['venue_name'])) {
            return false;
        }
        if (! empty($row['country_code']) && ! empty($payload['country_code']) && strtoupper($row['country_code']) !== strtoupper($payload['country_code'])) {
            return false;
        }
        if (! empty($row['announced_country']) && ! empty($payload['country_code'])) {
            $countries = json_decode(is_file(public_path('data/event-locations/countries.json')) ? file_get_contents(public_path('data/event-locations/countries.json')) : '[]', true);
            $countryName = collect(is_array($countries) ? $countries : [])->firstWhere('code', strtoupper($payload['country_code']))['name'] ?? '';
            if (! in_array(VerifiedVenueIdentity::name($row['announced_country']), [VerifiedVenueIdentity::name($payload['country_code']), VerifiedVenueIdentity::name($countryName)], true)) {
                return false;
            }
        }
        $start = CarbonImmutable::parse($row['start_date']);
        $expected = CarbonImmutable::parse($payload['start_date']);

        return ! empty($payload['time_to_be_confirmed'])
            ? $start->setTimezone($payload['timezone'])->toDateString() === $expected->setTimezone($payload['timezone'])->toDateString()
            : $start->equalTo($expected);
    }

    private function finish(int $id, string $status, string $reason, array $evidence = []): void
    {
        DB::table('event_artwork_cases')->where('id', $id)->update(['status' => $status, 'reason' => $reason, 'attempts' => DB::raw('attempts + 1'), 'last_attempt_at' => now(),
            'next_attempt_at' => null, 'resolved_at' => now(), 'evidence' => json_encode($evidence), 'updated_at' => now()]);
    }

    private function incident(int $open, bool $completeSweep): void
    {
        if (! Schema::hasTable('operations_incidents')) {
            return;
        }
        if ($open > 0) {
            if (! DB::table('operations_incidents')->where('category', 'artwork-coverage')->where('status', 'open')->exists()) {
                app(OperationsAgent::class)->incident('artwork-coverage', 'Upcoming imported events need verified event flyers; the artwork follow-up queue is checking official announcements.', ['job' => 'events:recover-artwork', 'path' => '/admin/operations']);
            }
        } elseif ($completeSweep) {
            app(OperationsAgent::class)->resolve('artwork-coverage', job: 'events:recover-artwork');
        }
    }
}
