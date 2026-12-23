<?php

use App\Services\Operations\CalendarCoverageAudit;
use App\Services\Operations\CoverageMetrics;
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
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
set_exception_handler(static function (Throwable $error): void {
    fwrite(STDERR, 'FAIL '.$error->getMessage()."\n");
    exit(1);
});
config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:', 'cache.default' => 'array']);
DB::purge('sqlite');
DB::setDefaultConnection('sqlite');
CarbonImmutable::setTestNow('2026-12-06 12:00:00 UTC');
Carbon::setTestNow(CarbonImmutable::now());
Http::preventStrayRequests();
Mail::fake();
Schema::create('events', function (Blueprint $table) {
    $table->id();
    $table->string('status');
    $table->string('country_code')->nullable();
    $table->string('city')->nullable();
    $table->string('venue_name')->nullable();
    $table->unsignedBigInteger('event_source_record_id')->nullable();
    $table->text('banner_image')->nullable();
    $table->string('timezone')->default('Africa/Accra');
    $table->boolean('is_external')->default(true);
    $table->dateTime('created_at')->default('2026-12-06 10:00:00');
    $table->dateTime('approved_at')->default('2026-12-06 10:00:00');
    $table->dateTime('start_date');
    $table->dateTime('end_date');
    $table->softDeletes();
});
Schema::create('event_source_records', function (Blueprint $table) {
    $table->id();
    $table->unsignedBigInteger('event_source_id')->default(1);
    $table->string('review_status')->default('imported');
    $table->dateTime('last_seen_at')->nullable();
});
Schema::create('event_sources', function (Blueprint $table) {
    $table->id();
    $table->string('key');
    $table->boolean('enabled')->default(true);
    $table->boolean('is_official')->default(true);
    $table->boolean('auto_publish')->default(true);
    $table->dateTime('verified_at')->default('2026-12-01 00:00:00');
    $table->dateTime('last_succeeded_at')->nullable();
    $table->dateTime('last_fetched_at')->nullable();
    $table->text('last_error')->nullable();
});
DB::table('event_sources')->insert(['id' => 1, 'key' => 'verified-fixture']);
DB::table('event_source_records')->insert([['id' => 1, 'last_seen_at' => '2026-12-06 12:00:00'], ['id' => 2, 'last_seen_at' => '2026-11-01 12:00:00']]);
(require database_path('migrations/2026_12_06_130000_create_operations_agent_tables.php'))->up();
$base = ['status' => 'approved', 'country_code' => 'GH', 'city' => 'Accra', 'banner_image' => null, 'venue_name' => 'Palace', 'event_source_record_id' => null,
    'start_date' => '2026-12-20 20:00:00', 'end_date' => '2026-12-21 04:00:00', 'deleted_at' => null];
foreach ([$base, [...$base, 'venue_name' => 'Enzo Nightclub', 'start_date' => '2026-12-06 20:00:00', 'end_date' => '2026-12-07 04:00:00', 'event_source_record_id' => 1, 'banner_image' => 'https://images.example.com/actual-event-flyer.jpg'],
    [...$base, 'venue_name' => 'ACE Nightclub', 'event_source_record_id' => 2, 'start_date' => '2026-12-05 12:00:00', 'end_date' => '2026-12-07 12:00:00'],
    [...$base, 'city' => 'Tema'], [...$base, 'country_code' => 'FR'], [...$base, 'status' => 'draft'],
    [...$base, 'deleted_at' => '2026-12-01 00:00:00'], [...$base, 'start_date' => '2027-03-01 00:00:00', 'end_date' => '2027-03-02 00:00:00'],
    [...$base, 'end_date' => '2026-12-01 00:00:00']] as $row) {
    DB::table('events')->insert($row);
}
config(['event_coverage.daily_window_days' => 1, 'event_coverage.targets' => [['country_code' => 'GH', 'city' => 'Accra', 'timezone' => 'Africa/Accra', 'days' => 30, 'minimum_upcoming' => 4]], 'event_coverage.venue_watchlist' => [], 'event_sources.sources' => []]);
$audit = app(CalendarCoverageAudit::class);
$checks = 0;
$assert = function (bool $condition, string $message) use (&$checks): void {
    if (! $condition) {
        throw new RuntimeException($message);
    } $checks++;
};
$before = DB::table('events')->get()->toJson();
$report = $audit->run();
$assert($report['targets'][0]['upcoming'] === 3, 'Coverage mixed locations or included expired, deleted, draft or out-of-horizon events.');
$assert($report['targets'][0]['with_flyers'] === 1 && $report['targets'][0]['missing_flyers'] === 2, 'Flyer aggregates differ from actual public listings.');
$assert($report['status'] === 'needs_follow_up' && DB::table('operations_incidents')->where('status', 'open')->count() === 1, 'Low coverage did not create its quiet durable follow-up.');
$assert(Cache::get(CalendarCoverageAudit::HEALTH_KEY)['targets'][0]['upcoming'] === 3, 'Coverage health was not stored.');
$audit->run();
$assert(DB::table('operations_incidents')->count() === 1 && DB::table('operations_incidents')->value('occurrences') === 1, 'Repeated coverage audits created notification noise.');
$other = ['fingerprint' => str_repeat('a', 64), 'category' => 'source-import', 'summary' => 'Unrelated source problem', 'status' => 'open', 'context' => '{}',
    'occurrences' => 1, 'first_seen_at' => now(), 'last_seen_at' => now(), 'created_at' => now(), 'updated_at' => now()];
DB::table('operations_incidents')->insert($other);
config(['event_coverage.targets.0.minimum_upcoming' => 3]);
$assert($audit->run()['status'] === 'healthy' && DB::table('operations_incidents')->where('fingerprint', '!=', $other['fingerprint'])->value('status') === 'resolved', 'Recovered coverage did not auto-resolve its own follow-up.');
$assert(DB::table('operations_incidents')->where('fingerprint', $other['fingerprint'])->value('status') === 'open', 'Coverage audit resolved an unrelated source incident.');
$assert(DB::table('events')->get()->toJson() === $before, 'Coverage audit changed event facts or publication dates.');
$assert(Artisan::call('events:audit-coverage') === 0, 'Coverage command failed.');
$lock = Cache::lock('events:audit-coverage', 120);
$lock->get();
$assert(Artisan::call('events:audit-coverage') === 0 && str_contains(Artisan::output(), 'already running'), 'Coverage command ignored its overlap lock.');
$lock->release();
config(['event_coverage.targets.0.minimum_upcoming' => 0]);
try {
    $audit->run();
    throw new RuntimeException('Invalid coverage threshold accepted.');
} catch (InvalidArgumentException) {
    $checks++;
}
config(['event_coverage.targets.0.minimum_upcoming' => 1000, 'event_coverage.targets.0.days' => 60,
    'event_coverage.venue_watchlist' => [['name' => 'ACE', 'aliases' => ['ACE']], ['name' => 'Enzo', 'aliases' => ['Enzo']], ['name' => 'Kona', 'aliases' => ['Kona']]]]);
$report = $audit->run();
$venues = collect($report['targets'][0]['venue_watchlist'])->keyBy('name');
$assert($report['targets'][0]['shortfall'] === 997 && $report['status'] === 'needs_follow_up', 'Aspirational1000/60day goal was hidden or treated as achieved.');
$assert($venues['ACE']['upcoming'] === 1 && $venues['ACE']['status'] === 'stale', 'ACE matched Palace or hid stale official source evidence.');
$assert($venues['Enzo']['upcoming'] === 1 && $venues['Enzo']['status'] === 'current' && $venues['Kona']['status'] === 'missing', 'Venue presence and fresh evidence were guessed.');
$definition = ['url' => 'https://calendar.example.com/events', 'format' => 'json', 'enabled' => true, 'fetch_enabled' => true, 'allowed_hosts' => ['calendar.example.com']];
config(['event_sources.sources' => ['current' => $definition, 'stale' => $definition, 'failed' => $definition, 'new' => $definition, 'manual' => [...$definition, 'fetch_enabled' => false]]]);
DB::table('event_sources')->insert([
    ['key' => 'current', 'last_succeeded_at' => '2026-12-06 11:00:00', 'last_fetched_at' => '2026-12-06 11:00:00', 'last_error' => null],
    ['key' => 'stale', 'last_succeeded_at' => '2026-12-04 11:00:00', 'last_fetched_at' => '2026-12-06 11:00:00', 'last_error' => null],
    ['key' => 'failed', 'last_succeeded_at' => '2026-12-06 11:00:00', 'last_fetched_at' => '2026-12-06 11:00:00', 'last_error' => 'Failed public fetch'],
]);
$report = $audit->run();
$feeds = collect($report['automatic_feeds'])->keyBy('key');
$assert($feeds['current']['status'] === 'current' && $feeds['stale']['status'] === 'stale', 'A recent attempt concealed a stale completed source cycle.');
$assert($feeds['failed']['status'] === 'fetch_or_execution_error' && $feeds['new']['status'] === 'never_completed', 'Failed or never-completed automatic feeds were marked healthy.');
$assert(count($report['automatic_feeds']) === 4 && $report['stale_or_failed_feeds'] === 3, 'Manual sources were incorrectly presented as failed automatic feeds.');
Cache::put('events:source-refresh:diagnostics:'.hash('sha256', 'current'), ['last_completed' => ['reviewed_exclusions' => 3, 'review_issues' => ['Expected source hold.'], 'errors' => []]], 3600);
Cache::put('events:source-refresh:diagnostics:'.hash('sha256', 'failed'), ['last_completed' => ['reviewed_exclusions' => 1, 'review_issues' => ['Expected source hold.'], 'errors' => []]], 3600);
$report = $audit->run();
$feeds = collect($report['automatic_feeds'])->keyBy('key');
$assert($feeds['current']['status'] === 'current_with_review' && $feeds['current']['reviewed_exclusions'] === 3 && $report['stale_or_failed_feeds'] === 3, 'Successful source holds were counted as stale or failed fetches.');
$assert($feeds['failed']['status'] === 'fetch_or_execution_error' && $report['feeds_with_review'] === 2, 'Review metadata erased a genuine source execution failure.');
$assert(DB::table('events')->get()->toJson() === $before, 'Coverage diagnostics wrote events.');
$metrics = app(CoverageMetrics::class)->collect();
$assert($metrics['coverage']['calendar_audit']['targets'][0]['shortfall'] === 997, 'Operations metrics hid the actual city-goal shortfall.');
Mail::assertNothingSent();
Mail::assertNothingQueued();
Http::assertNothingSent();
echo "PASS {$checks} checks: factual local coverage, public-status/horizon gates, flyer counts, quiet durable follow-up, exact resolution, no event writes, lock and no HTTP/mail.\n";
