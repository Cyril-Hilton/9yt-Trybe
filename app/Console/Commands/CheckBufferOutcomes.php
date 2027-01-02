<?php

namespace App\Console\Commands;

use App\Services\Growth\BufferOutcomes;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

final class CheckBufferOutcomes extends Command
{
    protected $signature = 'growth:check-social-outcomes';

    protected $description = 'Read seven completed days of owned-channel Buffer outcomes; never publishes posts.';

    public function handle(BufferOutcomes $outcomes): int
    {
        $lock = Cache::lock('growth:check-social-outcomes', 120);
        if (! $lock->get()) return self::SUCCESS;
        try {
            $result = $outcomes->collect();
            Cache::put(BufferOutcomes::CACHE_KEY, $result, now()->addDays(2));
            $this->info('Read-only social outcomes: '.($result['status'] ?? 'unavailable'));
            return self::SUCCESS;
        } finally {
            $lock->release();
        }
    }
}
