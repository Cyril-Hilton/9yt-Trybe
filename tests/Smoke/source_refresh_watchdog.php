<?php

use App\Console\Commands\RefreshEventSources;
use App\Services\Operations\OperationsAgent;
use App\Services\Operations\SourceRefreshScheduleWatchdog;
use App\Services\Operations\TechnicalIncidentFeed;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

$root = getenv('TRYBE_APP_ROOT') ?: dirname(__DIR__, 2);
require $root.'/vendor/autoload.php';
foreach (['APP_ENV' => 'testing', 'DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => ':memory:',
    'CACHE_STORE' => 'array', 'MAIL_MAILER' => 'array', 'SESSION_DRIVER' => 'array'] as $key => $value) {
    putenv($key.'='.$value);
}
$app = require $root.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
set_exception_handler(static function (Throwable $error): void {
    fwrite(STDERR, 'FAIL '.get_class($error).': '.$error->getMessage()."\n");
    exit(1);
});
config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:',
    'cache.default' => 'array', 'operations.enabled' => true,
    'operations.source_refresh_watchdog_enabled' => true, 'operations.incident_webhook' => null]);
DB::purge('sqlite');
DB::setDefaultConnection('sqlite');
Mail::fake();
Carbon::setTestNow('2026-12-24 05:00:00 UTC');
(require $root.'/database/migrations/2026_12_06_130000_create_operations_agent_tables.php')->up();

$assert = static function (bool $ok, string $reason): void {
    if (! $ok) throw new RuntimeException($reason);
};
$runSupervisor = static function (bool $heartbeat = true): void {
    if ($heartbeat) Cache::put('scheduler:last-heartbeat', now('UTC')->toIso8601String(), now()->addHour());
    else Cache::forget('scheduler:last-heartbeat');
    if (Artisan::call('operations:run') !== 0) throw new RuntimeException('Supervisor did not complete.');
};
$incident = static fn () => DB::table('operations_incidents')
    ->where('category', 'source-refresh')->where('summary', 'Scheduled source refresh has stopped.')->first();

try {
    $runSupervisor();
    $assert($incident() === null, 'A new installation alerted before its first scheduled opportunity.');
    Carbon::setTestNow(now()->addMinutes(16));
    $runSupervisor();
    $assert($incident() === null, 'A normal two-run delay was called a stopped job.');
    Carbon::setTestNow(now()->addMinutes(2));
    $runSupervisor();
    $stale = $incident();
    $assert($stale?->status === 'open' && json_decode($stale->context, true)['job'] === RefreshEventSources::JOB,
        'Three missed source refreshes were not reported with the trusted job key.');
    $feed = app(TechnicalIncidentFeed::class)->payload()['incidents'];
    $assert(collect($feed)->contains(fn ($item) => ($item['job'] ?? null) === RefreshEventSources::JOB
        && ($item['status'] ?? null) === 'open'), 'Codex incident feed did not expose the stopped source job.');
    app(OperationsAgent::class)->incident('source-refresh', 'A calendar source refresh failed.',
        ['job' => RefreshEventSources::JOB.' --source=reviewed-fixture']);

    $insertRun = static function (string $period, string $status, Carbon $finished): void {
        DB::table('operations_runs')->insert(['job' => SourceRefreshScheduleWatchdog::SCHEDULED_JOB,
            'period' => $period, 'status' => $status, 'started_at' => $finished->copy()->subSeconds(20),
            'finished_at' => $finished, 'created_at' => now(), 'updated_at' => now()]);
    };
    $insertRun('fresh-complete', 'completed', now());
    $runSupervisor();
    $assert($incident()?->status === 'resolved'
        && DB::table('operations_incidents')->where('category', 'source-refresh')
            ->where('summary', 'A calendar source refresh failed.')->where('status', 'open')->exists(),
        'A completed scheduled run must clear only the stopped-job alert, not a failing source.');

    DB::table('operations_runs')->where('period', 'fresh-complete')->update(['finished_at' => now()->subMinutes(18)]);
    $runSupervisor();
    $assert($incident()?->status === 'open', 'A stale recorded run did not reopen the stopped-job alert.');
    app(OperationsAgent::class)->incident('scheduled-job', 'A scheduled job failed.', ['job' => RefreshEventSources::JOB]);
    $insertRun('fresh-failed', 'failed', now());
    $runSupervisor();
    $assert($incident()?->status === 'resolved'
        && DB::table('operations_incidents')->where('category', 'scheduled-job')->where('status', 'open')->exists(),
        'A recent failed attempt must clear only the stopped-job alert, not hide the real failure.');

    DB::table('operations_runs')->where('period', 'fresh-failed')->update(['finished_at' => now()->subMinutes(18)]);
    config(['operations.source_refresh_watchdog_enabled' => false]);
    $runSupervisor();
    $assert($incident()?->status === 'resolved', 'An intentionally disabled watchdog raised an alert.');
    config(['operations.source_refresh_watchdog_enabled' => true]);
    $runSupervisor(false);
    $assert($incident()?->status === 'resolved'
        && DB::table('operations_incidents')->where('category', 'scheduler')->where('status', 'open')->exists(),
        'A dead general scheduler should raise its own alert without a duplicate source alert.');

    Mail::assertNothingSent();
    echo "PASS source refresh scheduler watchdog: grace, stale detection, recovery, feed, disabled state and scheduler separation.\n";
} finally {
    Carbon::setTestNow();
}
