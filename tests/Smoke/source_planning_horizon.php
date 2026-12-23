<?php

use App\Models\Event;
use App\Services\EventSources\AnnouncedEventHorizon;
use App\Services\EventSources\AnnouncedEventImporter;
use App\Services\EventSources\AnnouncedEventNormalizer;
use App\Services\EventSources\MoodWeeklyProgramme;
use App\Services\EventSources\RecurringEventMaterializer;
use Carbon\CarbonImmutable;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
set_exception_handler(static function (Throwable $error): void { fwrite(STDERR, 'FAIL '.$error->getMessage()."\n"); exit(1); });
config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:', 'cache.default' => 'array', 'event_sources.horizon_days' => 1095]);
DB::purge('sqlite'); DB::setDefaultConnection('sqlite'); Http::preventStrayRequests(); Mail::fake();
CarbonImmutable::setTestNow('2026-12-06 12:00:00 UTC'); Carbon::setTestNow(CarbonImmutable::now());
Schema::create('companies', fn (Blueprint $table) => $table->id()); Schema::create('admins', fn (Blueprint $table) => $table->id());
foreach (['2025_10_29_000001_create_events_table.php', '2025_11_27_112953_make_company_id_nullable_in_events_table.php', '2025_11_12_150000_add_external_event_fields_to_events_table.php', '2025_10_31_112216_add_region_to_events_table.php', '2026_12_06_120000_add_event_source_imports.php'] as $migration) {
    (require database_path('migrations/'.$migration))->up();
}
foreach (['event_tickets', 'event_orders'] as $name) Schema::create($name, function (Blueprint $table) { $table->id(); $table->unsignedBigInteger('event_id'); });
Event::getEventDispatcher()->forget('eloquent.created: '.Event::class); Event::getEventDispatcher()->forget('eloquent.updated: '.Event::class);
$definition = ['url' => 'https://calendar.example.com/events', 'format' => 'json', 'name' => 'Official explicit-date calendar', 'enabled' => true, 'official' => true,
    'auto_publish' => true, 'verified_at' => '2026-12-06T12:00:00Z', 'allowed_hosts' => ['calendar.example.com'], 'ticket_hosts' => [], 'artwork_hosts' => []];
config(['event_sources.sources.advance' => $definition]);
$base = ['id' => 'base', 'source_url' => 'https://calendar.example.com/events/base', 'title' => 'Official advanced announcement',
    'start_date' => '2027-01-20T20:00:00Z', 'end_date' => '2027-01-20T23:00:00Z', 'timezone' => 'Africa/Accra', 'city' => 'Accra', 'country_code' => 'GH', 'venue_name' => 'Official Hall'];
$checks = 0; $assert = function (bool $condition, string $message) use (&$checks): void { if (!$condition) throw new RuntimeException($message); $checks++; };
$importer = app(AnnouncedEventImporter::class); $normalizer = app(AnnouncedEventNormalizer::class);
foreach (['2027-01-20', '2027-02-20', '2027-03-20', '2028-10-20'] as $day) {
    $report = $importer->import('advance', [[...$base, 'id' => $day, 'title' => 'Explicit announcement '.$day, 'start_date' => $day.'T20:00:00Z', 'end_date' => $day.'T23:00:00Z']]);
    $assert($report['created'] === 1 && Event::where('title', 'Explicit announcement '.$day)->where('status', 'approved')->exists(), 'Explicit future announcement was lost: '.$day);
}
$assert(AnnouncedEventHorizon::days() === 1095, 'Explicit planning default is not three years.');
$tooFar = CarbonImmutable::now()->addDays(1096)->toDateString();
$report = $importer->import('advance', [[...$base, 'id' => 'beyond', 'start_date' => $tooFar.'T20:00:00Z', 'end_date' => $tooFar.'T23:00:00Z']]);
$assert($report['review'] === 1 && Event::count() === 4, 'Announcement beyond the bounded planning ceiling was published.');
config(['event_sources.horizon_days' => 9999]); $assert(AnnouncedEventHorizon::days() === 1095, 'Planning ceiling allowed more than1095days.');
config(['event_sources.horizon_days' => 0]); $assert(AnnouncedEventHorizon::days() === 1, 'Planning horizon fell below one day.');
config(['event_sources.horizon_days' => 1095]);
$rule = $normalizer->normalize([...$base, 'id' => 'weekly', 'start_date' => '2026-12-07T20:00:00Z', 'end_date' => '2026-12-07T23:00:00Z',
    'recurrence' => ['frequency' => 'weekly', 'interval' => 1, 'until' => '2029-12-01']], $definition);
$assert(app(RecurringEventMaterializer::class)->previewCount($rule) <= 26, 'Three-year explicit planning expanded weekly generated occurrences past180days.');
$assert(MoodWeeklyProgramme::HORIZON_DAYS === 14, 'Explicit planning changed the standing programme horizon.');
$cancelled = $normalizer->normalize([...$base, 'start_date' => $tooFar.'T20:00:00Z', 'end_date' => $tooFar.'T23:00:00Z', 'event_status' => 'cancelled'], $definition);
$assert($cancelled['cancelled'], 'Planning ceiling prevented an official cancellation from reaching an existing event.');
Mail::assertNothingSent(); Mail::assertNothingQueued(); Http::assertNothingSent();
echo "PASS {$checks} checks: explicit Jan/Feb/Mar2027 and2028 planning,1095day bound, short recurrence/weekly policy, official cancellation and no external writes.\n";
