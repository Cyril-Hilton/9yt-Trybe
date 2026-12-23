<?php

namespace App\Console\Commands;

use App\Models\EventSourceRecord;
use App\Services\EventSources\RecurringEventMaterializer;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

class MaterializeRecurringEvents extends Command
{
    protected $signature = 'events:materialize-recurring {--days=180 : Horizon, bounded by source configuration and 180 days} {--dry-run : Count without writing records}';
    protected $description = 'Extend explicit, verified recurring announcements into individual calendar occurrences.';

    public function handle(RecurringEventMaterializer $materializer): int
    {
        if (!ctype_digit((string) $this->option('days')) || (int) $this->option('days') < 1 || (int) $this->option('days') > 180) {
            $this->error('The recurrence horizon must be between 1 and 180 days.');

            return self::FAILURE;
        }
        $lock = Cache::lock('events:refresh-sources', 600);
        if (!$lock->get()) {
            $this->info('An event source refresh is already running.');

            return self::SUCCESS;
        }
        try {
            $count = 0;
            EventSourceRecord::where('review_status', 'imported')->whereNotNull('event_id')->with(['event', 'source'])->chunkById(100, function ($records) use ($materializer, &$count) {
                foreach ($records as $record) {
                    $count += $materializer->materialize($record, (int) $this->option('days'), (bool) $this->option('dry-run'));
                }
            });
            $this->info("Processed {$count} announced recurring occurrences.");
        } finally {
            $lock->release();
        }

        return self::SUCCESS;
    }
}
