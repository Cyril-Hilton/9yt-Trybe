<?php

// Isolated announcement matching: no live HTTP, messages, or production database.
use App\Models\Event;
use App\Services\EventSources\ExternalEventDuplicateMatcher;
use Carbon\CarbonImmutable;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
set_exception_handler(static function (Throwable $e): void { fwrite(STDERR, 'FAIL '.$e->getMessage()."\n"); exit(1); });
config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:', 'cache.default' => 'array']);
DB::purge('sqlite');
DB::setDefaultConnection('sqlite');
Http::preventStrayRequests();
Schema::create('companies', fn (Blueprint $table) => $table->id());
Schema::create('admins', fn (Blueprint $table) => $table->id());
DB::table('companies')->insert(['id' => 1]);
foreach (['2025_10_29_000001_create_events_table.php', '2025_11_27_112953_make_company_id_nullable_in_events_table.php', '2025_11_12_150000_add_external_event_fields_to_events_table.php', '2025_10_31_112216_add_region_to_events_table.php', '2026_12_06_120000_add_event_source_imports.php'] as $migration) {
    (require database_path('migrations/'.$migration))->up();
}
Event::unsetEventDispatcher();
$base = [
    'title' => 'Accra Concert 2026', 'slug' => 'accra-concert-2026', 'summary' => null, 'overview' => null,
    'start_date' => '2026-12-20T20:00:00Z', 'end_date' => '2026-12-20T23:00:00Z',
    'timezone' => 'Africa/Accra', 'venue_name' => 'Example Hall', 'country_code' => 'GH', 'city' => 'Accra',
    'external_ticket_url' => 'https://tickets.example.com/events/accra-concert?utm_source=official',
    'status' => 'approved', 'event_type' => 'single', 'location_type' => 'in_person',
    'is_external' => true, 'time_to_be_confirmed' => false,
];
$event = Event::create($base);
$matcher = app(ExternalEventDuplicateMatcher::class);
$checks = 0;
$assert = function (bool $condition, string $message) use (&$checks): void {
    if (!$condition) { throw new RuntimeException($message); }
    $checks++;
};
$assert($matcher->find($base)?->id === $event->id, 'Exact known-place announcement did not match.');
$assert($matcher->find([...$base, 'title' => 'ACCRA CONCERT: 2026'])?->id === $event->id, 'Punctuation changed event identity.');
$assert($matcher->find([...$base, 'title' => 'Accra Concert - Official Tickets', 'external_ticket_url' => 'https://tickets.example.com/events/accra-concert?utm_campaign=night'])?->id === $event->id, 'Specific booking URL with matching venue/time did not corroborate a title variant.');
$assert($matcher->find([...$base, 'title' => 'Another performance', 'start_date' => '2026-12-20T22:00:00Z']) === null, 'Two precise showtimes sharing a booking URL were merged.');
$assert($matcher->find([...$base, 'title' => 'Another performance']) === null, 'An unrelated title sharing a ticket URL was merged.');
$assert($matcher->find([...$base, 'title' => 'Accra Concert 2027']) === null, 'Different explicitly named editions were merged.');
$assert($matcher->find([...$base, 'venue_name' => 'Different Hall']) === null, 'Distinct named venues were merged.');
$dateOnly = [...$base, 'title' => 'Accra Concert - Official Tickets', 'start_date' => '2026-12-20', 'time_to_be_confirmed' => true];
$assert($matcher->find($dateOnly)?->id === $event->id, 'Date-only source with same specific booking URL did not match the announced night.');
$assert($matcher->find([...$dateOnly, 'external_ticket_url' => 'https://tickets.example.com/']) === null, 'Generic venue URL merged an unknown showtime.');
$assert($matcher->find([...$dateOnly, 'external_ticket_url' => 'https://tickets.example.com/events/other']) === null, 'Different booking event merged an unknown showtime.');
$assert($matcher->find([...$dateOnly, 'start_date' => '2026-12-21']) === null, 'Different announced dates were merged.');
$assert($matcher->find([...$base, 'country_code' => 'FR']) === null, 'Different countries were merged.');
$assert($matcher->find([...$base, 'city' => 'Tema']) === null, 'Different cities were merged.');
$assert($matcher->find([...$base, 'country_code' => null]) === null, 'Unknown country was treated as a matching country.');
$assert($matcher->find([...$base, 'city' => null]) === null, 'Unknown city was treated as Accra.');
$event->update(['city' => null]);
$assert($matcher->find($base) === null, 'Legacy unknown city was treated as a verified location.');
$event->update(['city' => 'Accra', 'tickets_sold' => 2, 'company_id' => 1]);
$before = $event->fresh()->getAttributes();
$assert($matcher->find($base)?->id === $event->id && $event->fresh()->getAttributes() === $before, 'Duplicate matching changed an existing paid/local listing.');
$event->update(['status' => 'cancelled']);
$assert($matcher->find($base) === null, 'Cancelled listing suppressed a newly announced event.');
Http::assertNothingSent();
echo "PASS {$checks} checks: conservative cross-source duplicates, date-only corroboration, separate showtimes, known locations and paid/local ownership.\n";
