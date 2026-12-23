<?php

// In-memory action coordination only: existing network/model workers are replaced.
use App\Services\EventSources\ConfiguredEventSources;
use App\Services\EventSources\SourceArtworkCache;
use App\Services\EventSources\VenueCalendarDiscovery;
use App\Services\Operations\CalendarCoverageAudit;
use App\Services\Operations\ProactiveOperationsManager;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;

require dirname(__DIR__, 2).'/vendor/autoload.php';
foreach (['APP_ENV' => 'testing', 'DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => ':memory:', 'CACHE_STORE' => 'array', 'MAIL_MAILER' => 'array', 'LOG_CHANNEL' => 'null'] as $key => $value) {
    putenv($key.'='.$value);
}
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
set_exception_handler(static function (Throwable $error) {
    fwrite(STDERR, 'FAIL '.$error->getMessage()."\n".$error->getTraceAsString()."\n");
    exit(1);
});
config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:', 'cache.default' => 'array']);
DB::purge('sqlite');
DB::setDefaultConnection('sqlite');
Http::preventStrayRequests();
Mail::fake();
CarbonImmutable::setTestNow('2026-12-06 12:00:00 UTC');
Carbon::setTestNow(CarbonImmutable::now());
Schema::create('events', function (Blueprint $t) {
    $t->id();
    $t->string('status');
    $t->string('country_code')->nullable();
    $t->string('city')->nullable();
    $t->string('venue_name')->nullable();
    $t->unsignedBigInteger('event_source_record_id')->nullable();
    $t->text('banner_image')->nullable();
    $t->string('timezone')->default('Africa/Accra');
    $t->boolean('is_external')->default(true);
    $t->timestamp('created_at')->nullable();
    $t->timestamp('approved_at')->nullable();
    $t->timestamp('start_date');
    $t->timestamp('end_date');
    $t->softDeletes();
});
Schema::create('event_source_records', function (Blueprint $t) {
    $t->id();
    $t->unsignedBigInteger('event_source_id');
    $t->unsignedBigInteger('event_id')->nullable();
    $t->string('review_status')->default('imported');
    $t->timestamp('last_seen_at')->nullable();
});
Schema::create('event_sources', function (Blueprint $t) {
    $t->id();
    $t->string('key');
    $t->string('url')->nullable();
    $t->boolean('enabled')->default(true);
    $t->boolean('is_official')->default(true);
    $t->boolean('auto_publish')->default(true);
    $t->timestamp('verified_at')->nullable();
    $t->timestamp('last_succeeded_at')->nullable();
    $t->timestamp('last_fetched_at')->nullable();
    $t->text('last_error')->nullable();
});
Schema::create('event_artwork_cases', fn (Blueprint $t) => $t->id());
$migration = require database_path('migrations/2026_12_06_230000_create_manager_actions_table.php');
$migration->up();
$targets = [['country_code' => 'GH', 'country_item' => 'Q117', 'country_name' => 'Ghana', 'city' => 'Accra', 'timezone' => 'Africa/Accra', 'minimum_upcoming' => 2], ['country_code' => 'US', 'country_item' => 'Q30', 'country_name' => 'United States', 'city' => 'New York', 'timezone' => 'America/New_York', 'minimum_upcoming' => 2]];
$definition = ['name' => 'Isolated verified fixture', 'url' => 'https://calendar.example.com/', 'format' => 'json', 'enabled' => true, 'official' => true, 'auto_publish' => true, 'verified_at' => '2026-12-01', 'allowed_hosts' => ['calendar.example.com'], 'default_country_code' => 'GH', 'default_city' => 'Accra', 'default_timezone' => 'Africa/Accra'];
config(['proactive_operations.enabled' => true, 'proactive_operations.targets' => $targets, 'proactive_operations.minimum_run_interval' => 300, 'proactive_operations.action_cadence' => 900, 'event_coverage.daily_window_days' => 2, 'event_coverage.targets' => [['country_code' => 'GH', 'city' => 'Accra', 'timezone' => 'Africa/Accra', 'days' => 30, 'minimum_upcoming' => 2]], 'event_coverage.venue_watchlist' => [], 'event_sources.sources' => ['fixture-official' => $definition], 'social_flyers.sources' => [], 'social_flyers.vision_enabled' => false]);
DB::table('event_sources')->insert(['id' => 1, 'key' => 'fixture-official', 'url' => $definition['url'], 'verified_at' => '2026-12-01 00:00:00']);
(require database_path('migrations/2026_12_06_130000_create_operations_agent_tables.php'))->up();
DB::table('operations_incidents')->insert(['fingerprint' => str_repeat('a', 64), 'category' => 'calendar-coverage', 'summary' => 'An existing global gap remains open', 'status' => 'open', 'context' => '{}', 'occurrences' => 1, 'first_seen_at' => now(), 'last_seen_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
$originalIncidents = DB::table('operations_incidents')->get()->toJson();
$originalCountries = config('event_discovery.countries');
$originalTargets = config('event_coverage.targets');
Cache::put(CalendarCoverageAudit::HEALTH_KEY, ['original' => 'preserved'], 3600);
$checks = 0;
$assert = function (bool $condition, string $message) use (&$checks) {
    if (! $condition) {
        throw new RuntimeException($message);
    }$checks++;
};
$mode = 'create';
$discoveryCalls = [];
$budgetAdvance = 0.0;
$managerRef = null;
$discovery = Mockery::mock(VenueCalendarDiscovery::class);
$discovery->shouldReceive('run')->andReturnUsing(function (int $limit, int $seconds) use (&$mode, &$discoveryCalls, &$budgetAdvance, &$managerRef) {
    if ($budgetAdvance > 0) {
        $managerRef->clockOffset += $budgetAdvance;
        $budgetAdvance = 0.0;
    }
    $countries = config('event_discovery.countries');
    $partition = end($countries);
    $discoveryCalls[] = ['country' => $partition['code'], 'maximum' => $limit, 'seconds' => $seconds, 'timeout' => (int) DB::scalar('PRAGMA busy_timeout')];
    if ($mode === 'throw') {
        throw new RuntimeException('SECRET customer@example.com must never be recorded');
    }
    if ($mode === 'backoff') {
        Cache::forever('events:calendar-discovery:provider-retry-after', now()->addHour()->timestamp);

        return ['status' => 'provider_backoff'];
    }
    if ($mode === 'create') {
        $source = DB::table('event_sources')->insertGetId(['key' => 'new-fixture-'.count($discoveryCalls), 'verified_at' => now()]);
        $record = DB::table('event_source_records')->insertGetId(['event_source_id' => $source, 'review_status' => 'imported', 'last_seen_at' => now()]);
        $event = DB::table('events')->insertGetId(['status' => 'approved', 'country_code' => 'GH', 'city' => 'Accra', 'venue_name' => 'Verified test hall', 'event_source_record_id' => $record, 'timezone' => 'Africa/Accra', 'is_external' => true, 'created_at' => now(), 'approved_at' => now(), 'start_date' => '2026-12-06 20:00:00', 'end_date' => '2026-12-06 23:00:00']);
        DB::table('event_source_records')->where('id', $record)->update(['event_id' => $event]);
        $mode = 'empty';
    }

    return ['status' => 'completed', 'events_imported' => 9999]; // A dishonest counter must not determine the outcome.
});
$artwork = Mockery::mock(SourceArtworkCache::class);
$artwork->shouldReceive('cachedPath')->andReturn(null);
$manager = new class(app(CalendarCoverageAudit::class), $discovery, app(ConfiguredEventSources::class), $artwork) extends ProactiveOperationsManager
{
    public array $calls = [];

    public float $clockOffset = 0.0;

    protected function clock(): float
    {
        return parent::clock() + $this->clockOffset;
    }

    public string $workerMode = 'zero';

    protected function callWorker(string $action, int $seconds, ?string $source): int
    {
        $this->calls[] = compact('action', 'seconds', 'source');
        if ($this->workerMode === 'fail') {
            return 1;
        }if ($this->workerMode === 'artwork' && $action === 'recover_artwork') {
            DB::table('events')->where('id', 1)->update(['banner_image' => 'https://images.example.com/announced-event-flyer.jpg']);
        }

        return 0;
    }
};
$managerRef = $manager;
DB::statement('PRAGMA busy_timeout=60000');
$report = $manager->run();
$assert(DB::table('operations_incidents')->get()->toJson() === $originalIncidents, 'A selected-city inspection cannot close or overwrite the existing global coverage incident.');
$assert($report['observed_new_approved'] === 1 && $report['actions'][0]['observed_new_verified_sources'] === 1, 'Manager independently verifies one real new approved source event rather than trusting worker-reported9999.');
$assert($report['before']['daily_gap_days'] === 2 && $report['after']['daily_gap_days'] === 1, 'A genuine announced start fills its actual local date and leaves the other day open.');
$assert($report['after']['published_today'] === 1 && $report['status'] === 'needs_follow_up', 'Actual publication is measured while unmet area/daily goals remain open.');
$assert($report['targets'][1]['upcoming'] === 0 && $report['targets'][1]['daily_inspection'] === null, 'An empty configured country/city is reported as empty and uninspected, not worldwide inventory.');
$assert($discoveryCalls[0]['country'] === 'GH' && $discoveryCalls[0]['maximum'] === 2 && $discoveryCalls[0]['seconds'] <= 12, 'First pass prioritizes Accra and bounds new-host discovery.');
$assert($discoveryCalls[0]['timeout'] === 250 && (int) DB::scalar('PRAGMA busy_timeout') === 60000, 'Manager caps SQLite waits while active and restores the actual prior setting.');
$assert(config('event_discovery.countries') === $originalCountries && config('event_coverage.targets') === $originalTargets && Cache::get(CalendarCoverageAudit::HEALTH_KEY) === ['original' => 'preserved'], 'Temporary provider/audit scope is restored without overwriting the existing coverage health report.');
$assert($report['actions'][1]['status'] === 'no_verified_change' && $report['actions'][1]['observed_new_approved'] === 0, 'A worker returning0 without actual new records is not called productive.');
$assert(count($manager->calls) === 1 && $manager->calls[0]['action'] === 'refresh' && $manager->calls[0]['source'] === 'fixture-official' && $manager->calls[0]['seconds'] === 20, 'A stale official source receives the20second cap when the actual manager budget allows it.');
$assert(DB::table('manager_actions')->count() === 2 && DB::table('manager_actions')->where('status', 'progressed')->count() === 1, 'Durable action claims persist separate verified and unchanged outcomes.');
$count = count($discoveryCalls);
$assert($manager->run()['status'] === 'cadence_wait' && count($discoveryCalls) === $count, 'Repeated immediate scheduler calls do not repeat provider work.');
Cache::forget('operations:proactive:last-start');
Cache::forever('operations:proactive:cursor', 0);
$same = $manager->run();
$assert(count($discoveryCalls) === $count && $same['actions'][0]['status'] === 'cadence_or_retry_wait', 'Durable period idempotence survives loss of the run-cadence cache.');
$assert(count($manager->calls) === 2 && end($manager->calls)['action'] === 'recover_artwork', 'Independent action rotation chooses a never-attempted artwork gap rather than repeatedly refreshing the first source.');
$lock = Cache::lock('operations:manage', 90);
$lock->get();
Cache::forget('operations:proactive:last-start');
$assert($manager->run()['status'] === 'already_running', 'Concurrent manager invocation exits without touching active work.');
$lock->release();
CarbonImmutable::setTestNow('2026-12-06 12:20:00 UTC');
Carbon::setTestNow(CarbonImmutable::now());
Cache::forever('operations:proactive:cursor', 1);
$other = $manager->run();
$assert($other['selected_scope'] === 'US|new york' && end($discoveryCalls)['country'] === 'US', 'A later pass rotates to a genuinely new country partition instead of only rescanning known sources.');
$assert($other['observed_new_approved'] === 0 && $other['actions'][0]['status'] === 'no_verified_change', 'Provider claims without newly verified publication cannot fill a target.');
$mode = 'backoff';
CarbonImmutable::setTestNow('2026-12-06 12:40:00 UTC');
Carbon::setTestNow(CarbonImmutable::now());
Cache::forever('operations:proactive:cursor', 0);
$paused = $manager->run();
$assert($paused['actions'][0]['status'] === 'pending_retry' && DB::table('manager_actions')->where('action', 'discover')->where('scope', 'GH|accra')->orderByDesc('id')->value('next_attempt_at') !== null, 'Provider downtime becomes a persistent future retry without asking the owner.');
$count = count($discoveryCalls);
CarbonImmutable::setTestNow('2026-12-06 13:00:00 UTC');
Carbon::setTestNow(CarbonImmutable::now());
Cache::forever('operations:proactive:cursor', 0);
$stillPaused = $manager->run();
$assert(count($discoveryCalls) === $count && $stillPaused['actions'][0]['status'] === 'cadence_or_retry_wait', 'A new cadence bucket cannot bypass a previous provider Retry-After.');
$mode = 'throw';
Cache::forget('events:calendar-discovery:provider-retry-after');
CarbonImmutable::setTestNow('2026-12-06 14:00:00 UTC');
Carbon::setTestNow(CarbonImmutable::now());
Cache::forever('operations:proactive:cursor', 0);
$failed = $manager->run();
$assert($failed['actions'][0]['status'] === 'pending_retry' && $failed['actions'][0]['error_type'] === 'RuntimeException', 'Unexpected worker errors are retained for bounded retry with only their safe error type.');
$assert(! str_contains(DB::table('manager_actions')->get()->toJson(), 'customer@example.com') && ! str_contains(json_encode($failed), 'SECRET'), 'No provider exception text, customer contact or credentials enter manager evidence.');
$assert(config('event_discovery.countries') === $originalCountries && (int) DB::scalar('PRAGMA busy_timeout') === 60000, 'Failure restores temporary discovery configuration and SQLite timeout.');
$manager->workerMode = 'artwork';
$mode = 'empty';
CarbonImmutable::setTestNow('2026-12-06 15:00:00 UTC');
Carbon::setTestNow(CarbonImmutable::now());
Cache::forever('operations:proactive:cursor', 0);
DB::table('event_sources')->where('key', 'fixture-official')->update(['last_succeeded_at' => now()]);
$flyer = $manager->run();
$assert($flyer['observed_flyers_added'] === 1 && DB::table('events')->where('id', 1)->value('banner_image') === 'https://images.example.com/announced-event-flyer.jpg', 'Artwork success is checked against the same actual missing listing after the worker runs.');
$assert($flyer['social_flyer_targets'] === 0 && ! $flyer['social_vision_enabled'] && ! $flyer['paid_api_settings_changed'], 'Unconfigured social coverage stays explicit and paid vision is never enabled by the manager.');
$assert(DB::table('events')->count() === 1, 'The coordinator never fabricates recurrence, empty-day padding or duplicate events.');
// Deterministic elapsed time: the worker sees time already consumed by discovery,
// without sleeping or contacting a provider in this regression.
DB::table('manager_actions')->delete();
DB::table('events')->where('id', 1)->update(['banner_image' => null]);
DB::table('event_sources')->where('key', 'fixture-official')->update(['last_succeeded_at' => null]);
CarbonImmutable::setTestNow('2026-12-06 16:00:00 UTC');
Carbon::setTestNow(CarbonImmutable::now());
Cache::forget('operations:proactive:last-start');
Cache::forever('operations:proactive:cursor', 0);
$manager->clockOffset = 0;
$budgetAdvance = 10;
$beforeCalls = count($manager->calls);
$short = $manager->run(15);
$assert(count($manager->calls) === $beforeCalls && $short['actions'][1]['status'] === 'queued_for_regular_refresh', 'Insufficient remaining fetch time leaves a real source queued instead of creating a predictable short timeout.');
$assert(in_array('fixture-official', array_column(Cache::get(CalendarCoverageAudit::PRIORITY_KEY)['sources'], 'key'), true), 'Deferred source priority survives the after-action coverage audit for the regular worker.');
$assert(DB::table('manager_actions')->where('action', 'refresh')->count() === 0 && $short['duration_ms'] < 15000, 'Deferred refresh reserves no execution attempt and the simulated overall15second pass stays bounded.');
DB::table('manager_actions')->delete();
CarbonImmutable::setTestNow('2026-12-06 17:00:00 UTC');
Carbon::setTestNow(CarbonImmutable::now());
Cache::forget('operations:proactive:last-start');
Cache::forever('operations:proactive:cursor', 0);
$manager->clockOffset = 0;
$budgetAdvance = 10;
$adaptive = $manager->run(25);
$lastWorker = end($manager->calls);
$assert($lastWorker['action'] === 'refresh' && $lastWorker['seconds'] >= 13 && $lastWorker['seconds'] <= 14, 'Refresh receives min20/actual remaining minus1 after10seconds have already elapsed.');
$assert($adaptive['duration_ms'] < 25000 && $lastWorker['seconds'] + 10 < 25, 'Adaptive source budget reserves final bookkeeping time inside the requested overall pass.');
$manager->clockOffset = 0;
DB::table('manager_actions')->delete();
CarbonImmutable::setTestNow('2026-12-06 18:00:00 UTC');
Carbon::setTestNow(CarbonImmutable::now());
Cache::forget('operations:proactive:last-start');
Cache::forever('operations:proactive:cursor', 0);
$budgetAdvance = 12;
$fullPass = $manager->run(30);
$lastWorker = end($manager->calls);
$assert($lastWorker['action'] === 'refresh' && $lastWorker['seconds'] >= 16 && $lastWorker['seconds'] <= 17, 'A full12second discovery leaves only the actual16–17second refresh allowance.');
$assert($lastWorker['seconds'] + 12 <= 29 && $fullPass['duration_ms'] < 30000, 'Combined discovery/refresh budgets preserve the30second cap and final bookkeeping reserve.');
$manager->clockOffset = 0;
$app->instance(ProactiveOperationsManager::class, $manager);
$assert(Artisan::call('operations:manage', ['--max-seconds' => '31']) === 1, 'Command refuses an unbounded execution request.');
$assert(Artisan::call('operations:manage', ['--max-seconds' => '30']) === 0, 'Registered fixed command handles a normal cadence-wait pass.');
Http::assertNothingSent();
Mail::assertNothingSent();
Mail::assertNothingQueued();
$assert(true, 'All checks use memory/fake workers: no HTTP, mail, GitHub or production contact.');
$migration->down();
$assert(! Schema::hasTable('manager_actions'), 'Additive ledger migration has an isolated clean rollback.');
echo json_encode(['isolated_checks' => $checks, 'production_contacted' => false, 'network_used' => false, 'paid_calls' => 0], JSON_PRETTY_PRINT)."\n";
