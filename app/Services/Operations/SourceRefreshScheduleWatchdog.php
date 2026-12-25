<?php

namespace App\Services\Operations;

use App\Console\Commands\RefreshEventSources;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/** Detect a skipped source-refresh callback even while the general scheduler runs. */
final class SourceRefreshScheduleWatchdog
{
    public const SCHEDULED_JOB = 'events:refresh-sources --max-sources=4 --max-seconds=55';

    private const FIRST_OBSERVED_KEY = 'operations:source-refresh-watchdog:first-observed';

    // Three five-minute opportunities plus two minutes for jitter and the
    // bounded 55-second command. The default overlap mutex used to last a day.
    private const STALE_AFTER_SECONDS = 17 * 60;

    public function inspect(OperationsAgent $operations): void
    {
        if (! config('operations.source_refresh_watchdog_enabled', true)
            || app()->isDownForMaintenance() || ! Schema::hasTable('operations_runs')) {
            return;
        }

        $run = DB::table('operations_runs')->where('job', self::SCHEDULED_JOB)
            ->orderByDesc('id')->first(['finished_at']);
        $finishedAt = null;
        if ($run?->finished_at) {
            try {
                $finishedAt = Carbon::parse($run->finished_at, config('app.timezone', 'UTC'))->timestamp;
            } catch (Throwable) {
                // A malformed run timestamp must not be treated as fresh.
            }
        }
        $now = now()->timestamp;
        if ($finishedAt !== null && $finishedAt >= $now - self::STALE_AFTER_SECONDS
            && $finishedAt <= $now + 120) {
            Cache::forget(self::FIRST_OBSERVED_KEY);
            // This job key is distinct from every per-source failure key.
            $operations->resolve('source-refresh', null, RefreshEventSources::JOB);

            return;
        }

        // A new installation gets the same grace period as an existing job.
        // Do not report a missing historical row on the first supervisor pass.
        if ($run === null) {
            $firstObserved = Cache::get(self::FIRST_OBSERVED_KEY);
            if (! is_int($firstObserved)) {
                Cache::put(self::FIRST_OBSERVED_KEY, $now, now()->addDays(2));

                return;
            }
            if ($firstObserved > $now - self::STALE_AFTER_SECONDS) {
                return;
            }
        }

        $operations->incident('source-refresh', 'Scheduled source refresh has stopped.',
            ['job' => RefreshEventSources::JOB]);
    }
}
