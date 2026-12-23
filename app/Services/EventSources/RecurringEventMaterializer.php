<?php

namespace App\Services\EventSources;

use App\Models\Event;
use App\Models\EventSourceRecord;
use Carbon\CarbonImmutable;

class RecurringEventMaterializer
{
    public function __construct(private ConfiguredEventSources $sources) {}

    public function previewCount(array $payload, ?int $days = null): int
    {
        return count($this->dates($payload, $days));
    }

    /** Materialize only source-owned, officially confirmed occurrences within a bounded window. */
    public function materialize(EventSourceRecord $record, ?int $days = null, bool $dryRun = false): int
    {
        $event = $record->event;
        if (! $event || $event->trashed() || ! $record->imported_at || ! is_array($record->payload)
            || ! in_array($record->review_status, ['imported', 'needs_review'], true)) {
            return 0;
        }
        $source = $this->sources->model($record->source->key, ! $dryRun);
        $importer = app(AnnouncedEventImporter::class);
        if (! $source->canAutoPublish() || ! $importer->isManaged($event, $record) || ! in_array($event->status, ['approved', 'cancelled'], true)) {
            return 0;
        }
        $payload = $record->payload;
        $dates = $this->dates($payload, $days);
        if ($dryRun) {
            return count($dates);
        }
        $expectedKeys = [];
        $count = 0;
        $changed = false;
        foreach ($dates as [$start, $end]) {
            $key = hash('sha256', $source->key."\0".$record->external_id."\0".$start->toIso8601String());
            $expectedKeys[] = $key;
            $occurrence = Event::withTrashed()->where('source_import_key', $key)->first();
            if ($occurrence && (! $importer->isManaged($occurrence, $record) || $occurrence->status === 'rejected')) {
                continue;
            }
            if (! $occurrence && Event::where('start_date', $start->format('Y-m-d H:i:s'))
                ->whereRaw('LOWER(title) = ?', [mb_strtolower($payload['title'])])
                ->where('venue_name', $payload['venue_name'])->exists()) {
                continue;
            }
            $attributes = $importer->eventAttributes($payload, $event->status, $occurrence);
            $attributes['start_date'] = $start;
            $attributes['end_date'] = $end;
            $attributes['event_type'] = 'single';
            $attributes['recurrence_pattern'] = null;
            $attributes['recurrence_config'] = null;
            $attributes['recurrence_end_date'] = null;
            // Use the reviewed parent's flyer, including any editorial upload.
            $attributes['banner_image'] = $event->banner_image;
            $occurrence ??= new Event([
                'is_external' => true,
                'source_import_key' => $key,
                'event_source_record_id' => $record->id,
                'recurrence_parent_id' => $event->id,
            ]);
            if ($occurrence->banner_image && ! str_starts_with($occurrence->banner_image, 'https://')) {
                unset($attributes['banner_image']);
            }
            $occurrence->fill($attributes)->save();
            $changed = $changed || $occurrence->wasRecentlyCreated || $occurrence->wasChanged();
            $count++;
        }
        // An explicit change to a source rule retracts only its own generated future dates.
        // Paid/local events and past occurrences remain untouched, and no records are deleted.
        $event->occurrences()->where('start_date', '>=', now())
            ->where('start_date', '<=', $this->horizon($days))->whereNotIn('source_import_key', $expectedKeys)
            ->get()->each(function (Event $child) use ($record, $importer, &$changed) {
                if ($importer->isManaged($child, $record)) {
                    $child->update(['status' => 'cancelled']);
                    $changed = $changed || $child->wasChanged();
                }
            });
        if ($changed) {
            $importer->invalidatePublicCache();
        }

        return $count;
    }

    private function dates(array $payload, ?int $days = null): array
    {
        $rule = $payload['recurrence'] ?? null;
        if (! $rule || ! in_array($rule['frequency'] ?? null, ['daily', 'weekly'], true)
            || ! isset($rule['until'], $payload['start_date'], $payload['end_date'], $payload['timezone'])
            || ! is_int($rule['interval'] ?? null) || $rule['interval'] < 1 || $rule['interval'] > 12) {
            return [];
        }
        $anchor = CarbonImmutable::parse($payload['start_date'])->setTimezone($payload['timezone']);
        $anchorEnd = CarbonImmutable::parse($payload['end_date'])->setTimezone($payload['timezone']);
        $endDayOffset = (int) $anchor->startOfDay()->diffInDays($anchorEnd->startOfDay());
        $limit = $this->horizon($days)->setTimezone($payload['timezone'])->min(CarbonImmutable::parse($rule['until'], $payload['timezone'])->endOfDay());
        $step = $rule['interval'] * ($rule['frequency'] === 'weekly' ? 7 : 1);
        $now = CarbonImmutable::now();
        $first = max(1, (int) floor($anchor->startOfDay()->diffInDays($now->setTimezone($payload['timezone'])->startOfDay(), false) / $step));
        $dates = [];
        // At most 180 daily occurrences; old anchors cannot cause unbounded iteration.
        for ($index = $first; $index <= $first + 181; $index++) {
            $start = $anchor->addDays($index * $step);
            if ($start->gt($limit)) {
                break;
            }
            $end = $start->startOfDay()->addDays($endDayOffset)->setTime($anchorEnd->hour, $anchorEnd->minute, $anchorEnd->second);
            if ($start->lt($now) || $start->format('H:i:s') !== $anchor->format('H:i:s') || $end->lte($start)) {
                continue;
            }
            $dates[] = [$start->utc(), $end->utc()];
        }

        return $dates;
    }

    private function horizon(?int $days): CarbonImmutable
    {
        $configured = max(1, min(180, (int) config('event_sources.horizon_days', 180)));

        return CarbonImmutable::now()->addDays(max(1, min($configured, $days ?? $configured)));
    }
}
