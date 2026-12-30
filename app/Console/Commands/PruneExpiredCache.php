<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class PruneExpiredCache extends Command
{
    protected $signature = 'cache:prune-expired {--limit=500 : Maximum expired entries to remove} {--max-seconds=20 : Time budget in seconds}';

    protected $description = 'Remove expired database cache entries in small, bounded batches.';

    public function handle(): int
    {
        if (config('cache.default') !== 'database' || ! Schema::hasTable('cache')) {
            $this->line('Database cache is not active.');

            return self::SUCCESS;
        }

        $limit = max(1, min(5000, (int) $this->option('limit')));
        $seconds = max(1, min(45, (int) $this->option('max-seconds')));
        $deadline = microtime(true) + $seconds;
        $removed = 0;

        while ($removed < $limit && microtime(true) < $deadline) {
            $keys = DB::table('cache')
                ->where('expiration', '<=', time())
                ->orderBy('expiration')
                ->limit(min(50, $limit - $removed))
                ->pluck('key')->all();
            if ($keys === []) {
                break;
            }

            // Recheck expiration during deletion: a concurrent request may
            // refresh a selected key between the read and the write.
            $removed += DB::table('cache')
                ->whereIn('key', $keys)
                ->where('expiration', '<=', time())
                ->delete();
        }

        $this->line('Expired cache entries removed: '.$removed);

        return self::SUCCESS;
    }
}
