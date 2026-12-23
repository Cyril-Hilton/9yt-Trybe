<?php

namespace App\Services\EventSources;

use App\Models\Event;
use App\Models\EventSource;
use App\Models\EventSourceRecord;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

class AnnouncedEventImporter
{
    public function __construct(
        private ConfiguredEventSources $sources,
        private AnnouncedEventNormalizer $normalizer,
        private RecurringEventMaterializer $recurring,
        private ExternalEventDuplicateMatcher $duplicates,
    ) {}

    public function import(string $key, array $rows, bool $dryRun = false): array
    {
        $connection = DB::connection();
        $pdo = $connection->getDriverName() === 'sqlite' ? $connection->getPdo() : null;
        $originalTimeout = $pdo ? (int) $pdo->query('PRAGMA busy_timeout')->fetchColumn() : null;
        $clampTimeout = $originalTimeout !== null && $originalTimeout > 250;

        try {
            if ($clampTimeout) {
                $pdo->exec('PRAGMA busy_timeout = 250');
            }

            return $this->importRows($key, $rows, $dryRun);
        } finally {
            if ($clampTimeout) {
                $pdo->exec('PRAGMA busy_timeout = '.$originalTimeout);
            }
        }
    }

    private function importRows(string $key, array $rows, bool $dryRun): array
    {
        $definition = $this->sources->definition($key);
        $source = $this->sources->model($key, ! $dryRun);
        $report = ['created' => 0, 'updated' => 0, 'review' => 0, 'duplicates' => 0, 'protected' => 0, 'occurrences' => 0, 'errors' => []];
        $seen = [];
        foreach ($rows as $row) {
            $externalId = is_array($row) && (is_string($row['id'] ?? null) || is_int($row['id'] ?? null)) ? trim((string) $row['id']) : '';
            try {
                if (! is_array($row)) {
                    throw new InvalidArgumentException('Each event must be an object.');
                }
                if (isset($seen[$externalId])) {
                    throw new InvalidArgumentException('The feed repeats an external event ID.');
                }
                $seen[$externalId] = true;
                $payload = $this->normalizer->normalize($row, $definition);
                // Retry the entire row on Laravel-recognized busy/deadlock errors,
                // so ownership checks and provenance are re-read in a fresh snapshot.
                $result = DB::transaction(fn () => $this->upsert($source, $payload, $dryRun), 3);
                $report[$result['status']]++;
                $report['occurrences'] += $result['occurrences'];
            } catch (InvalidArgumentException $exception) {
                $report['review']++;
                $report['errors'][] = ($externalId ?: 'Unidentified event').': '.$exception->getMessage();
                if (! $dryRun && $externalId !== '' && mb_strlen($externalId) <= 191 && ! isset($payload)) {
                    $record = EventSourceRecord::firstOrNew(['event_source_id' => $source->id, 'external_id' => $externalId]);
                    $record->fill(['review_status' => 'needs_review', 'review_notes' => $exception->getMessage(), 'last_seen_at' => now()]);
                    if (! $record->exists) {
                        $record->payload = $row;
                    }
                    $record->save();
                }
            } finally {
                unset($payload);
            }
        }

        return $report;
    }

    private function upsert(EventSource $source, array $payload, bool $dryRun): array
    {
        $sourceId = $source->id ?? EventSource::where('key', $source->key)->value('id');
        $record = EventSourceRecord::where('event_source_id', $sourceId)->where('external_id', $payload['id'])->lockForUpdate()->first();
        $record ??= new EventSourceRecord(['event_source_id' => $sourceId, 'external_id' => $payload['id']]);
        $fingerprint = $this->fingerprint($payload);
        $event = $record->event_id ? Event::withTrashed()->find($record->event_id) : null;
        $previousArtwork = is_array($record->payload) ? ($record->payload['artwork_url'] ?? null) : null;
        if ($event && $this->isManaged($event, $record) && empty($payload['artwork_url'])
            && is_string($previousArtwork) && str_starts_with($previousArtwork, 'https://')
            && EventArtwork::isSpecific($previousArtwork) && $event->banner_image === $previousArtwork) {
            // Preserve the proven source URL as well as its display value, so the
            // artwork worker can still verify ownership after a temporary feed omission.
            $payload['artwork_url'] = $previousArtwork;
        }
        $record->fill([
            'source_url' => $payload['source_url'],
            'fingerprint' => $fingerprint,
            'payload_hash' => hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR)),
            'last_seen_at' => now(),
        ]);
        if ($event && ! $this->isManaged($event, $record)) {
            return $this->review($record, $payload, 'protected', 'Local, paid, deleted or reassigned events are never overwritten by source imports.', $dryRun);
        }
        if (! $event) {
            $duplicate = EventSourceRecord::where('fingerprint', $fingerprint)->whereNotNull('event_id')->where('id', '!=', $record->id ?? 0)
                ->whereHas('event', fn ($query) => $query->where('status', '!=', 'cancelled'))->first();
            $duplicateEvent = $duplicate?->event ?? $this->duplicates->find($payload);
            if ($duplicateEvent) {
                return $this->review($record, $payload, 'duplicates', 'A matching event already exists (listing '.$duplicateEvent->id.'); its original ownership and booking details were preserved.', $dryRun);
            }
        }

        $canPublish = $source->canAutoPublish();
        $status = $canPublish ? ($payload['cancelled'] ? 'cancelled' : 'approved') : 'draft';
        // Rejected/cancelled listings remain under editorial control unless the official feed cancels them.
        if ($event && in_array($event->status, ['rejected', 'cancelled'], true) && ! $payload['cancelled']) {
            return $this->review($record, $payload, 'review', 'This event was rejected or cancelled and needs an editorial decision before re-publication.', $dryRun);
        }
        if ($event && ! $canPublish && $event->status === 'approved') {
            return $this->review($record, $payload, 'review', 'Source verification is missing; the existing approved listing was preserved for review.', $dryRun);
        }
        $created = ! $event;
        $attributes = $this->eventAttributes($payload, $status, $event);
        if ($event && !$payload['artwork_url'] && EventArtwork::isSpecific($event->banner_image)) {
            // A temporary omission in the feed must not erase a previously verified flyer.
            unset($attributes['banner_image']);
        }
        if ($event && $event->banner_image && ! str_starts_with($event->banner_image, 'https://')) {
            // An uploaded editorial flyer takes precedence over remote source artwork.
            unset($attributes['banner_image']);
        }
        if ($dryRun) {
            return ['status' => $canPublish ? ($created ? 'created' : 'updated') : 'review', 'occurrences' => $canPublish ? $this->recurring->previewCount($payload) : 0];
        }
        $record->payload = $payload;
        $record->review_status = $canPublish ? 'imported' : 'needs_review';
        $record->review_notes = $canPublish ? null : 'Draft: this source is not enabled, verified as official, and authorized for automatic publication.';
        $record->imported_at = now();
        $record->save();
        $event ??= new Event([
            'is_external' => true,
            'source_import_key' => hash('sha256', $source->key."\0".$payload['id']."\0primary"),
            'event_source_record_id' => $record->id,
        ]);
        $event->fill($attributes)->save();
        if ($event->wasRecentlyCreated || $event->wasChanged()) {
            $this->invalidatePublicCache();
        }
        $record->event_id = $event->id;
        $record->save();
        $occurrences = $this->recurring->materialize($record);

        return ['status' => $canPublish ? ($created ? 'created' : 'updated') : 'review', 'occurrences' => $occurrences];
    }

    public function eventAttributes(array $payload, string $status, ?Event $existingEvent = null): array
    {
        return [
            'title' => $payload['title'],
            'summary' => $payload['summary'],
            'overview' => $payload['overview'],
            'start_date' => CarbonImmutable::parse($payload['start_date'])->utc(),
            'end_date' => CarbonImmutable::parse($payload['end_date'])->utc(),
            'timezone' => $payload['timezone'],
            'time_to_be_confirmed' => $payload['time_to_be_confirmed'] ?? false,
            'end_time_to_be_confirmed' => $payload['end_time_to_be_confirmed'] ?? false,
            'event_type' => $payload['recurrence'] ? 'recurring' : 'single',
            'recurrence_pattern' => $payload['recurrence']['frequency'] ?? null,
            'recurrence_config' => $payload['recurrence'],
            'recurrence_end_date' => $payload['recurrence']['until'] ?? null,
            'location_type' => $payload['location_type'],
            'venue_name' => $payload['venue_name'],
            'venue_address' => $payload['venue_address'],
            'venue_latitude' => $payload['venue_latitude'] ?? null,
            'venue_longitude' => $payload['venue_longitude'] ?? null,
            'country_code' => $payload['country_code'],
            'city' => $payload['city'],
            'region' => $payload['region'],
            'external_ticket_url' => $payload['external_ticket_url'],
            'external_ussd_code' => $payload['external_ussd_code'],
            'external_reservation_phone' => $payload['external_reservation_phone'],
            'online_link' => $payload['online_link'],
            'banner_image' => $payload['artwork_url'],
            'status' => $status,
            'approved_at' => $status === 'approved' ? ($existingEvent?->approved_at ?? now()) : null,
        ];
    }

    public function isManaged(Event $event, EventSourceRecord $record): bool
    {
        return ! $event->trashed() && $event->is_external && $event->company_id === null
            && (int) $event->event_source_record_id === (int) $record->id
            && $event->tickets_sold === 0 && (float) $event->total_revenue === 0.0
            && ! $event->tickets()->exists() && ! $event->orders()->exists();
    }

    public function invalidatePublicCache(): void
    {
        DB::afterCommit(function (): void {
            // The route cache varies by this revision, while the sitemap has
            // its own cache key. Invalidate the inner XML before advertising
            // the new revision or a fresh route entry can wrap stale XML.
            Cache::forget('seo:sitemap:xml:v3');
            Cache::forever('public:events:revision', (string) Str::uuid());
        });
    }

    private function review(EventSourceRecord $record, array $payload, string $status, string $note, bool $dryRun): array
    {
        if (! $dryRun) {
            $record->fill(['review_status' => $status === 'review' ? 'needs_review' : $status, 'review_notes' => $note]);
            if (! $record->exists) {
                $record->payload = $payload;
            }
            $record->save();
        }

        return ['status' => $status, 'occurrences' => 0];
    }

    private function fingerprint(array $payload): string
    {
        return hash('sha256', implode('|', [
            Str::lower(trim($payload['title'])),
            CarbonImmutable::parse($payload['start_date'])->toIso8601String(),
            Str::lower(trim($payload['venue_name'] ?? '')),
            Str::lower(trim($payload['city'] ?? '')),
            $payload['country_code'] ?? '',
        ]));
    }
}
