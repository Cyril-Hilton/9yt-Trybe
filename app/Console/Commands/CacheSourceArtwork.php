<?php

namespace App\Console\Commands;

use App\Models\Event;
use App\Services\EventSources\SourceArtworkCache;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

class CacheSourceArtwork extends Command
{
    protected $signature = 'events:cache-artwork {--limit=8 : Maximum images to attempt} {--max-seconds=35 : Maximum time for this batch}';
    protected $description = 'Prepare compact, source-verified local event flyers in a bounded rotating background batch.';

    public function handle(SourceArtworkCache $artwork): int
    {
        $limit = min(16, max(1, (int) $this->option('limit')));
        $seconds = min(55, max(1, (int) $this->option('max-seconds')));
        $lock = Cache::lock('events:cache-artwork', $seconds + 30);
        if (!$lock->get()) {
            $this->info('An artwork cache batch is already running.');

            return self::SUCCESS;
        }
        $deadline = microtime(true) + $seconds;
        $report = ['scanned' => 0, 'cached' => 0, 'fresh' => 0, 'backoff' => 0, 'failed' => 0, 'source_bytes' => 0, 'cached_bytes' => 0];
        $attempted = 0;
        try {
            $query = Event::query()->where('status', 'approved')->where('is_external', true)
                ->whereNotNull('event_source_record_id')->where('banner_image', 'like', 'https://%')
                ->where('end_date', '>=', now());
            $cursor = (int) Cache::get('events:cache-artwork:cursor', 0);
            $events = (clone $query)->where('id', '>', $cursor)->orderBy('id')->with('sourceRecord.source')->limit(500)->get();
            if ($events->isEmpty() && $cursor > 0) {
                $events = $query->orderBy('id')->with('sourceRecord.source')->limit(500)->get();
            }
            foreach ($events as $event) {
                if ($attempted >= $limit || microtime(true) >= $deadline - 0.5) {
                    break;
                }
                Cache::put('events:cache-artwork:cursor', $event->id, now()->addDays(30));
                $report['scanned']++;
                if (!$artwork->isDue((string) $event->banner_image)) {
                    $report[$artwork->cachedPath((string) $event->banner_image) ? 'fresh' : 'backoff']++;
                    continue;
                }
                $attempted++;
                $result = $artwork->refresh($event, max(1, min(8, (int) floor($deadline - microtime(true)))));
                $report[$result['status']]++;
                $report['source_bytes'] += $result['source_bytes'] ?? 0;
                $report['cached_bytes'] += $result['cached_bytes'] ?? 0;
            }
            Cache::put('events:cache-artwork:last-run', ['at' => now()->toIso8601String(), ...$report], now()->addDays(7));
            if ($report['cached'] > 0) {
                Cache::forever('public:events:revision', (string) \Illuminate\Support\Str::uuid());
            }
            $this->line(json_encode($report, JSON_UNESCAPED_SLASHES));
        } finally {
            $lock->release();
        }

        // Upstream failures remain eligible after backoff; one missing flyer must not stop other scheduled work.
        return self::SUCCESS;
    }
}
