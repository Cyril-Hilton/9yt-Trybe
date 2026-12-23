<?php

// Standalone regression suite for runtimes without PHPUnit's XMLWriter extension.
// Every database operation uses a new in-memory SQLite database; HTTP is faked.
use App\Models\Event;
use App\Models\EventSource;
use App\Models\EventSourceRecord;
use App\Services\EventSources\AnnouncedEventImporter;
use App\Services\EventSources\ConfiguredEventSources;
use App\Services\EventSources\EventFeedParser;
use App\Services\EventSources\EventSourceFetcher;
use App\Services\EventSources\PublicHostResolver;
use App\Services\EventSources\RecurringEventMaterializer;
use App\Services\EventSources\SourceUrlPolicy;
use Carbon\CarbonImmutable;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
set_exception_handler(static function (Throwable $exception): void {
    fwrite(STDERR, 'FAIL '.get_class($exception).': '.$exception->getMessage()."\n");
    exit(1);
});
config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:', 'cache.default' => 'array', 'queue.default' => 'sync']);
DB::purge('sqlite');
DB::setDefaultConnection('sqlite');
CarbonImmutable::setTestNow('2026-12-06 12:00:00 UTC');
Illuminate\Support\Carbon::setTestNow('2026-12-06 12:00:00 UTC');
Http::preventStrayRequests();

Schema::create('companies', fn (Blueprint $table) => $table->id());
Schema::create('admins', fn (Blueprint $table) => $table->id());
foreach (['2025_10_29_000001_create_events_table.php', '2025_11_27_112953_make_company_id_nullable_in_events_table.php', '2025_11_12_150000_add_external_event_fields_to_events_table.php', '2025_10_31_112216_add_region_to_events_table.php', '2026_12_06_120000_add_event_source_imports.php'] as $migration) {
    (require database_path('migrations/'.$migration))->up();
}
foreach (['event_tickets', 'event_orders'] as $table) {
    Schema::create($table, function (Blueprint $table) {
        $table->id();
        $table->foreignId('event_id');
    });
}
// SEO observers are covered separately; this suite tests import ownership and provenance.
Event::getEventDispatcher()->forget('eloquent.created: '.Event::class);
Event::getEventDispatcher()->forget('eloquent.updated: '.Event::class);

$definition = [
    'name' => 'Official venue test calendar', 'url' => 'https://calendar.example.com/feed.json',
    'format' => 'json', 'enabled' => true, 'official' => true,
    'verified_at' => '2026-12-01T00:00:00Z', 'auto_publish' => true,
    'allowed_hosts' => ['calendar.example.com'], 'ticket_hosts' => ['tickets.example.com'], 'artwork_hosts' => ['images.example.com'],
];
config(['event_sources.horizon_days' => 180, 'event_sources.max_events_per_source' => 200, 'event_sources.sources.test' => $definition]);
$row = [
    'id' => 'official-42', 'source_url' => 'https://calendar.example.com/events/42', 'title' => 'Official Friday Club Night',
    'start_date' => '2026-12-11T22:00:00+00:00', 'end_date' => '2026-12-12T04:00:00+00:00', 'timezone' => 'Africa/Accra',
    'venue_name' => 'Example Club', 'venue_address' => 'Official address', 'city' => 'Accra', 'country_code' => 'GH',
    'external_ticket_url' => 'https://tickets.example.com/42', 'external_ussd_code' => '*123*42#',
    'artwork_url' => 'https://images.example.com/42.jpg',
];
$passed = 0;
$assert = function (bool $condition, string $message) use (&$passed): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
    $passed++;
};
$importer = app(AnnouncedEventImporter::class);
$report = $importer->import('test', [$row], true);
$assert($report['created'] === 1 && Event::count() === 0 && EventSource::count() === 0, 'Dry run wrote to the database.');
$assert(Cache::get('public:events:revision') === null, 'Dry run changed the public calendar cache revision.');
$report = $importer->import('test', [$row]);
$event = Event::firstOrFail();
$assert($report['created'] === 1 && $event->status === 'approved' && $event->is_external, 'Official verified event was not published.');
$revision = Cache::get('public:events:revision');
$assert(is_string($revision) && $revision !== '', 'Committed import did not invalidate the public calendar cache.');
$assert($event->external_ticket_url === $row['external_ticket_url'] && $event->external_ussd_code === '*123*42#', 'Official booking information was changed.');
$assert($event->sourceRecord->source_url === $row['source_url'] && $event->sourceRecord->payload_hash !== null, 'Source provenance is missing.');
$newFlyer = [...$row, 'artwork_url' => 'https://images.example.com/updated.jpg'];
$report = $importer->import('test', [$newFlyer]);
$assert(Event::count() === 1 && $report['updated'] === 1 && $event->fresh()->banner_image === $newFlyer['artwork_url'], 'Stable source ID did not update the flyer in place.');
$assert(Cache::get('public:events:revision') !== $revision, 'Flyer update did not invalidate cached calendar pages.');
$importer->import('test', [[...$row, 'artwork_url' => null]]);
$assert($event->fresh()->banner_image === $newFlyer['artwork_url'], 'A feed with missing artwork erased a verified flyer.');
$retainedRecord = $event->fresh()->sourceRecord;
$assert($retainedRecord->payload['artwork_url'] === $newFlyer['artwork_url'], 'An omitted flyer lost its proven source ownership.');
$assert($retainedRecord->payload_hash === hash('sha256', json_encode($retainedRecord->payload, JSON_THROW_ON_ERROR)), 'Retained artwork payload hash did not match provenance.');
$importer->import('test', [[...$row, 'artwork_url' => 'https://images.example.com/PBC-Logo-Event.jpeg']]);
$assert($event->fresh()->banner_image === $newFlyer['artwork_url'], 'A generic venue logo replaced event-specific artwork.');
$event->update(['banner_image' => 'events/banners/editorial.jpg']);
$importer->import('test', [$row]);
$assert($event->fresh()->banner_image === 'events/banners/editorial.jpg', 'An editorial uploaded flyer was overwritten.');
$importer->import('test', [[...$row, 'artwork_url' => null]]);
$assert($event->fresh()->sourceRecord->payload['artwork_url'] === null, 'An editorial flyer incorrectly acquired source ownership.');
$event->update(['tickets_sold' => 1]);
$report = $importer->import('test', [[...$row, 'title' => 'Changed paid event']]);
$assert($report['protected'] === 1 && $event->fresh()->title === $row['title'], 'A paid event was modified.');
$event->update(['tickets_sold' => 0]);

$bad = [...$row, 'id' => 'bad-ticket', 'external_ticket_url' => 'https://127.0.0.1/private'];
$report = $importer->import('test', [$bad]);
$assert($report['review'] === 1 && EventSourceRecord::where('external_id', 'bad-ticket')->value('review_status') === 'needs_review' && Event::count() === 1, 'Unsafe URL was imported or lost its review record.');
$report = $importer->import('test', [[...$row, 'start_date' => '2026-02-30T22:00:00Z']]);
$assert($report['review'] === 1 && $event->fresh()->start_date->format('Y-m-d') === '2026-12-11', 'An invalid date modified the approved event.');
$dateOnly = [...$row, 'id' => 'date-only', 'title' => 'Official Date Only Festival', 'start_date' => '2026-12-20', 'end_date' => '2026-12-21'];
$importer->import('test', [$dateOnly]);
$dated = EventSourceRecord::where('external_id', 'date-only')->firstOrFail()->event;
$assert($dated->time_to_be_confirmed && $dated->end_time_to_be_confirmed && $dated->start_date->format('Y-m-d H:i:s') === '2026-12-20 00:00:00' && $dated->end_date->format('Y-m-d H:i:s') === '2026-12-21 23:59:59', 'Date-only announcement did not preserve unknown time flags.');
$endUnknown = [...$row, 'id' => 'end-unknown', 'title' => 'Official Start Only Concert', 'end_date' => '2026-12-12', 'end_time_to_be_confirmed' => true];
$importer->import('test', [$endUnknown]);
$unknown = EventSourceRecord::where('external_id', 'end-unknown')->firstOrFail()->event;
$assert(!$unknown->time_to_be_confirmed && $unknown->end_time_to_be_confirmed, 'Unknown end time lost its flag.');

config(['event_sources.sources.unverified' => [...$definition, 'verified_at' => null, 'official' => false]]);
$unverified = [...$row, 'id' => 'unverified-1', 'title' => 'Unverified Announcement', 'official' => true, 'status' => 'approved'];
$report = $importer->import('unverified', [$unverified]);
$draft = EventSourceRecord::where('external_id', 'unverified-1')->firstOrFail()->event;
$assert($report['review'] === 1 && $draft->status === 'draft', 'Payload trust flags bypassed source verification.');
config(['event_sources.sources.second' => $definition]);
$report = $importer->import('second', [[...$row, 'id' => 'another-provider-id']]);
$assert($report['duplicates'] === 1 && Event::where('title', $row['title'])->count() === 1, 'Cross-source duplicate created another event.');

$recurring = [...$row, 'id' => 'weekly-1', 'title' => 'Official Weekly Jazz Night', 'recurrence' => ['frequency' => 'weekly', 'interval' => 1, 'until' => '2027-12-31']];
$report = $importer->import('test', [$recurring]);
$record = EventSourceRecord::where('external_id', 'weekly-1')->firstOrFail();
$assert($report['occurrences'] > 20 && $report['occurrences'] < 27, 'Weekly materialization exceeded its 180-day horizon.');
$assert($record->occurrences()->max('start_date') <= now()->addDays(180)->format('Y-m-d H:i:s'), 'A generated occurrence fell outside the horizon.');
$before = Event::count();
$importer->import('test', [$recurring]);
$assert(Event::count() === $before, 'Rerunning recurrence duplicated occurrences.');
$importer->import('test', [[...$recurring, 'recurrence' => null]]);
$assert($record->fresh()->event->event_type === 'single' && $record->occurrences()->whereNotNull('recurrence_parent_id')->where('status', 'approved')->count() === 0, 'Removing the explicit rule left invented future occurrences live.');
$importer->import('test', [[...$row, 'event_status' => 'cancelled']]);
$assert($event->fresh()->status === 'cancelled', 'Official cancellation was not applied.');
$importer->import('test', [$row]);
$assert($event->fresh()->status === 'cancelled', 'A cancelled event was automatically re-published.');

$parser = app(EventFeedParser::class);
$bic = app(ConfiguredEventSources::class)->definition('bangalore-international-centre-arts');
$assert($bic['enabled'] === false && $bic['organizer_calendar'] === true,
    'The reviewed arts calendar must remain disabled until its live dry run.');
$bicFeed = implode("\r\n", [
    'BEGIN:VCALENDAR', 'VERSION:2.0', 'X-WR-CALNAME:Bangalore International Centre',
    'BEGIN:VEVENT', 'UID:bic-film@bangaloreinternationalcentre.org',
    'DTSTART;TZID=Asia/Kolkata:20270107T183000', 'DTEND;TZID=Asia/Kolkata:20270107T201500',
    'SUMMARY:Official film screening', 'CATEGORIES:Film',
    'URL:https://bangaloreinternationalcentre.org/event/film-screening/',
    'LOCATION:Bangalore International Centre\, 7\, 4th Main Road\, Domlur II Stage\, Bengaluru\, India',
    'ATTACH;FMTTYPE=image/jpeg:https://bangaloreinternationalcentre.org/wp-content/uploads/film-poster.jpg',
    'END:VEVENT',
    'BEGIN:VEVENT', 'UID:bic-politics@bangaloreinternationalcentre.org',
    'DTSTART;TZID=Asia/Kolkata:20270108T183000', 'DTEND;TZID=Asia/Kolkata:20270108T201500',
    'SUMMARY:Political discussion', 'CATEGORIES:Politics',
    'URL:https://bangaloreinternationalcentre.org/event/political-discussion/',
    'LOCATION:Bangalore International Centre\, 7\, 4th Main Road\, Domlur II Stage\, Bengaluru\, India',
    'ATTACH;FMTTYPE=image/jpeg:https://bangaloreinternationalcentre.org/wp-content/uploads/politics-poster.jpg',
    'END:VEVENT',
    'BEGIN:VEVENT', 'UID:bic-offsite@bangaloreinternationalcentre.org',
    'DTSTART;TZID=Asia/Kolkata:20270109T183000', 'DTEND;TZID=Asia/Kolkata:20270109T201500',
    'SUMMARY:Offsite film screening', 'CATEGORIES:Film',
    'URL:https://bangaloreinternationalcentre.org/event/offsite-film/',
    'LOCATION:Another Hall\, 99 Other Road\, Bengaluru\, India',
    'ATTACH;FMTTYPE=image/jpeg:https://bangaloreinternationalcentre.org/wp-content/uploads/offsite-poster.jpg',
    'END:VEVENT', 'END:VCALENDAR', '',
]);
$bicRows = $parser->parse($bicFeed, 'ics', $bic['url'], [
    'timezone' => $bic['default_timezone'], 'country_code' => $bic['default_country_code'],
    'city' => $bic['default_city'], 'venue_name' => $bic['default_venue_name'],
    'organizer_calendar' => true, 'include_categories' => $bic['include_categories'],
    'organizer_required_location_prefix' => $bic['organizer_required_location_prefix'],
    'allowed_hosts' => $bic['allowed_hosts'],
]);
$assert(count($bicRows) === 1 && $bicRows[0]['title'] === 'Official film screening'
    && $bicRows[0]['city'] === 'Bengaluru' && $bicRows[0]['country_code'] === 'IN'
    && $bicRows[0]['artwork_url'] === 'https://bangaloreinternationalcentre.org/wp-content/uploads/film-poster.jpg'
    && $parser->reviewedExclusions() === 2,
    'The reviewed BIC category/venue gate admitted unrelated content or lost official artwork/location.');
$jsonld = '<html><script type="application/ld+json">'.json_encode(['@context' => 'https://schema.org', '@type' => 'MusicEvent', '@id' => 'music-1', 'name' => 'Structured Announcement', 'url' => $row['source_url'], 'startDate' => $row['start_date'], 'endDate' => $row['end_date'], 'offers' => ['url' => $row['external_ticket_url']], 'image' => $row['artwork_url']]).'</script></html>';
$parsed = $parser->parse($jsonld, 'jsonld', $definition['url']);
$assert(count($parsed) === 1 && $parsed[0]['title'] === 'Structured Announcement' && $parsed[0]['external_ticket_url'] === $row['external_ticket_url'], 'JSON-LD announcement parsing failed.');
$siteId = '629a6d21df081561b8e5d900';
$legacyImage = 'http://static1.squarespace.com/static/'.$siteId.'/collection/asset/flyer.jpeg?format=1500w';
$secureImage = 'https://images.squarespace-cdn.com/content/v1/'.$siteId.'/12345678-1234-1234-1234-123456789abc/flyer.jpeg';
$squareEvent = ['@context' => 'https://schema.org', '@type' => 'Event', 'name' => 'Square Venue Night',
    'startDate' => '2026-12-20T19:00:00+00:00', 'endDate' => '2026-12-20T23:00:00+00:00', 'image' => $legacyImage];
$squarePage = '<script type="application/ld+json">'.json_encode($squareEvent).'</script><img src="'.$secureImage.'">';
$squareParsed = $parser->parse('<html>'.$squarePage.'</html>', 'jsonld', 'https://official.example.com/show');
$assert(($squareParsed[0]['artwork_url'] ?? null) === $secureImage,
    'An exact official Squarespace HTTPS flyer was not selected.');
$otherSite = str_replace($siteId, 'aaaaaaaaaaaaaaaaaaaaaaaa', $secureImage);
$squareParsed = $parser->parse('<html><script type="application/ld+json">'.json_encode($squareEvent).'</script><img src="'.$otherSite.'"></html>',
    'jsonld', 'https://official.example.com/show');
$assert(($squareParsed[0]['artwork_url'] ?? null) === 'https://'.substr($legacyImage, 7),
    'An unrelated Squarespace publisher image replaced the official flyer.');
$withDefaults = $parser->parse($jsonld, 'jsonld', $definition['url'], ['timezone' => 'Africa/Accra', 'country_code' => 'GH']);
$assert($withDefaults[0]['timezone'] === 'Africa/Accra' && $withDefaults[0]['country_code'] === 'GH', 'Configured source location defaults were not applied.');
try {
    $parser->parse('<h1>Friday party, sometime next week!</h1>', 'jsonld', $definition['url']);
    throw new RuntimeException('Unstructured promotional text was treated as an announcement.');
} catch (RuntimeException $exception) {
    $assert(str_contains($exception->getMessage(), 'No structured'), 'Unexpected unstructured feed error.');
}
$policy = app(SourceUrlPolicy::class);
foreach (['http://calendar.example.com/feed', 'https://calendar.example.com@127.0.0.1/feed', 'https://localhost/feed', 'https://calendar.example.com:8443/feed', 'https://other.example.com/feed'] as $unsafe) {
    try {
        $policy->validate($unsafe, $definition['allowed_hosts']);
        throw new RuntimeException('Unsafe URL accepted: '.$unsafe);
    } catch (InvalidArgumentException) {
        $passed++;
    }
}
$app->instance(PublicHostResolver::class, new class extends PublicHostResolver {
    public function resolve(string $host): array { return ['8.8.8.8']; }
});
Http::fake(['calendar.example.com/*' => Http::response('', 302, ['Location' => 'http://127.0.0.1/private'])]);
try {
    app(EventSourceFetcher::class)->fetch($definition);
    throw new RuntimeException('Redirect was followed.');
} catch (RuntimeException $exception) {
    $assert(str_contains($exception->getMessage(), 'redirects are not followed'), 'Unexpected redirect handling.');
}
Http::assertSentCount(1);
$passed++;
Http::swap(new Illuminate\Http\Client\Factory());
Http::preventStrayRequests();
Http::fake(['calendar.example.com/*' => Http::response(['events' => [[...$row, 'id' => 'command-1', 'title' => 'Command Import Test']]])]);
$count = Event::count();
$assert(Artisan::call('events:refresh-sources', ['--source' => 'test', '--dry-run' => true]) === 0 && Event::count() === $count, 'Remote dry run failed or modified stored events: '.Artisan::output());
$assert(Artisan::call('events:refresh-sources', ['--source' => 'test']) === 0 && EventSourceRecord::where('external_id', 'command-1')->exists(), 'Configured remote source refresh failed.');
$assert(Artisan::call('events:materialize-recurring', ['--days' => '999']) !== 0, 'Unbounded recurrence horizon was accepted.');

$manualDefinition = [...$definition, 'fetch_enabled' => false, 'format' => 'jsonld'];
config(['event_sources.sources.manual' => $manualDefinition]);
$assert(!in_array('manual', app(ConfiguredEventSources::class)->enabledKeys(), true), 'Manual sources were scheduled for fetching.');
$temporaryImport = tempnam(sys_get_temp_dir(), '9yt-event-import-');
try {
    file_put_contents($temporaryImport, json_encode(['events' => [[...$row, 'id' => 'local-envelope', 'title' => 'Normalized Local JSON']]], JSON_THROW_ON_ERROR));
    $assert(Artisan::call('events:import-source', ['source' => 'manual', 'file' => $temporaryImport]) === 0
        && EventSourceRecord::where('external_id', 'local-envelope')->firstOrFail()->event->status === 'approved', 'Normalized local JSON failed for a JSON-LD configured source.');
} finally {
    unlink($temporaryImport);
}

Http::swap(new Illuminate\Http\Client\Factory());
Http::preventStrayRequests();
Http::fake([
    'calendar.example.com/page-a' => Http::response(['events' => [[...$row, 'id' => 'pages-a', 'title' => 'Page A Announcement']]]),
    'calendar.example.com/page-b' => Http::response(['events' => [[...$row, 'id' => 'pages-b', 'title' => 'Page B Announcement']]]),
]);
config(['event_sources.sources.pages' => [...$definition, 'pages' => ['https://calendar.example.com/page-a', 'https://calendar.example.com/page-b']]]);
$assert(Artisan::call('events:refresh-sources', ['--source' => 'pages']) === 0 && EventSourceRecord::whereIn('external_id', ['pages-a', 'pages-b'])->count() === 2, 'Configured page collection refresh failed.');
Http::assertSentCount(2);
$passed++;

$dst = [...$row, 'id' => 'dst-weekly', 'title' => 'New York Weekly Club Night', 'start_date' => '2027-03-05T22:00:00-05:00', 'end_date' => '2027-03-06T04:00:00-05:00', 'timezone' => 'America/New_York', 'city' => 'New York', 'country_code' => 'US', 'recurrence' => ['frequency' => 'weekly', 'interval' => 1, 'until' => '2027-03-20']];
$importer->import('test', [$dst]);
$dstRecord = EventSourceRecord::where('external_id', 'dst-weekly')->firstOrFail();
$nextDst = $dstRecord->occurrences()->whereNotNull('recurrence_parent_id')->orderBy('start_date')->firstOrFail();
$assert($nextDst->start_date->setTimezone('America/New_York')->format('Y-m-d H:i') === '2027-03-12 22:00'
    && $nextDst->end_date->setTimezone('America/New_York')->format('Y-m-d H:i') === '2027-03-13 04:00', 'Weekly local time shifted after daylight saving time.');

$normalizer = app(App\Services\EventSources\AnnouncedEventNormalizer::class);
$reviewedDefinition = [...$definition, 'reviewed_ticket_hosts' => ['official.example.com'],
    'reviewed_ticket_urls' => ['official-42' => 'https://official.example.com/tickets/42']];
$reviewedBooking = $normalizer->normalize($row, $reviewedDefinition);
$assert($reviewedBooking['external_ticket_url'] === 'https://official.example.com/tickets/42'
    && $normalizer->normalize([...$row, 'id' => 'another-event'], $reviewedDefinition)['external_ticket_url'] === $row['external_ticket_url'],
    'A reviewed organizer booking link did not replace only its exact source event ID.');
try {
    $normalizer->normalize($row, [...$reviewedDefinition,
        'reviewed_ticket_urls' => ['official-42' => 'https://untrusted.example.com/tickets/42']]);
    throw new RuntimeException('An unapproved organizer booking host was accepted.');
} catch (InvalidArgumentException) {
    $passed++;
}
$coordinates = $normalizer->normalize([...$row, 'venue_latitude' => 5.5533479, 'venue_longitude' => -0.1636258], $definition);
$assert($coordinates['venue_latitude'] === 5.5533479 && $coordinates['venue_longitude'] === -0.1636258, 'Announced coordinates were not preserved.');
$withoutCoordinates = $normalizer->normalize($row, $definition);
$assert($withoutCoordinates['venue_latitude'] === null && $withoutCoordinates['venue_longitude'] === null, 'Missing coordinates became zero.');
foreach ([['venue_latitude' => 91, 'venue_longitude' => 0], ['venue_latitude' => 0, 'venue_longitude' => -181], ['venue_latitude' => 5.5]] as $invalidCoordinates) {
    try {
        $normalizer->normalize([...$row, ...$invalidCoordinates], $definition);
        throw new RuntimeException('Invalid or incomplete coordinates were accepted.');
    } catch (InvalidArgumentException) {
        $passed++;
    }
}
$sanitized = $normalizer->normalize([...$row, 'overview' => '&lt;script&gt;alert(1)&lt;/script&gt;Official announcement'], $definition);
$assert(!str_contains($sanitized['overview'], '<script>'), 'Encoded source markup survived text sanitization.');
$cachedPoloPage = base_path('work/operations-agent/calendar-sources/polobeach.html');
if (is_file($cachedPoloPage)) {
    $poloDefinition = [...$definition, 'allowed_hosts' => ['www.thepolobeachclub.com'], 'ticket_hosts' => ['www.thepolobeachclub.com'], 'artwork_hosts' => ['www.thepolobeachclub.com']];
    $poloRows = $parser->parse(file_get_contents($cachedPoloPage), 'jsonld', 'https://www.thepolobeachclub.com/events/', ['timezone' => 'Africa/Accra', 'country_code' => 'GH']);
    $assert(count($poloRows) === 18, 'Cached official Polo listing did not produce its 18 structured announcements.');
    foreach ($poloRows as $poloRow) {
        $normalizedPoloRow = $normalizer->normalize($poloRow, $poloDefinition);
        $assert($normalizedPoloRow['country_code'] === 'GH' && $normalizedPoloRow['timezone'] === 'Africa/Accra' && $normalizedPoloRow['id'] === $normalizedPoloRow['source_url'], 'Official Polo announcement normalization failed.');
        $assert($normalizedPoloRow['venue_latitude'] === 5.5533479 && $normalizedPoloRow['venue_longitude'] === -0.1636258, 'Official Polo venue coordinates were omitted.');
    }
}

$tribeUrl = 'https://battlebots.com/wp-json/tribe/events/v1/events?start_date=now';
$tribeEvent = ['id' => 32951, 'status' => 'publish', 'title' => 'BattleBots Destruct-A-Thon',
    'url' => 'https://battlebots.com/event/destruct-a-thon/', 'start_date' => '2027-01-15 18:00:00',
    'end_date' => '2027-01-15 19:20:00', 'utc_start_date' => '2027-01-16 02:00:00',
    'utc_end_date' => '2027-01-16 03:20:00', 'timezone' => 'America/Los_Angeles',
    'all_day' => false, 'venue' => ['venue' => 'BattleBots Arena', 'address' => '4165 Koval Lane',
        'city' => 'Las Vegas', 'country' => 'United States'],
    'image' => ['url' => 'https://battlebots.com/wp-content/uploads/destruct-a-thon.jpg']];
$tribeDefaults = ['timezone' => 'America/Los_Angeles', 'country_code' => 'US',
    'country_names' => ['United States'], 'allowed_hosts' => ['battlebots.com']];
$tribe = app(App\Services\EventSources\TribeRestCalendar::class);
$tribeRows = $tribe->parse(json_encode(['events' => [$tribeEvent], 'total_pages' => 2], JSON_THROW_ON_ERROR), $tribeUrl, $tribeDefaults);
$assert(count($tribeRows) === 1 && $tribeRows[0]['id'] === 'tribe-battlebots.com-32951'
    && $tribe->nextPageUrls() === [$tribeUrl.'&page=2'], 'Verified official REST event or bounded pagination was lost.');
$largerTribeUrl = $tribeUrl.'&per_page=50';
$largerTribePage = ['events' => array_map(static fn ($id) => [...$tribeEvent, 'id' => $id], range(33000, 33049)), 'total_pages' => 6];
$largerTribeRows = $tribe->parse(json_encode($largerTribePage, JSON_THROW_ON_ERROR), $largerTribeUrl, $tribeDefaults);
$assert(count($largerTribeRows) === 50 && $tribe->nextPageUrls() === [$largerTribeUrl.'&page=2'],
    'A bounded official 50-event REST page lost entries or its page-size cursor.');
try {
    $tribe->pageUrl($tribeUrl.'&per_page=100', 'battlebots.com');
    throw new RuntimeException('An unbounded REST page size was accepted.');
} catch (RuntimeException $exception) {
    $assert($exception->getMessage() !== 'An unbounded REST page size was accepted.',
        'The official REST query accepted a page size outside its reviewed bound.');
}
$held = $tribe->parse(json_encode(['events' => [[...$tribeEvent,
    'utc_start_date' => '2027-01-16 03:00:00']], 'total_pages' => 1], JSON_THROW_ON_ERROR), $tribeUrl, $tribeDefaults);
$assert($held === [] && $tribe->reviewIssues() !== [], 'Conflicting official REST timestamps were imported.');
$bcUrl = 'https://thedukesaloon.com/wp-json/tribe/events/v1/events?start_date=now&per_page=50';
$bcEvent = [...$tribeEvent, 'id' => 10004020, 'title' => 'BACKCOUNTRY FRIDAYS',
    'url' => 'https://thedukesaloon.com/event/backcountry-fridays/2027-12-18/',
    'start_date' => '2027-12-18 21:00:00', 'end_date' => '2027-12-19 02:00:00',
    'utc_start_date' => '2027-12-19 04:00:00', 'utc_end_date' => '2027-12-19 09:00:00',
    'timezone' => 'America/Vancouver', 'venue' => ['venue' => 'The Duke Saloon',
        'address' => '502 Discovery Street', 'city' => 'Victoria', 'country' => 'Canada'],
    'image' => ['url' => 'https://thedukesaloon.com/wp-content/uploads/backcountry.jpg']];
$bcDefaults = ['timezone' => 'America/Vancouver', 'country_code' => 'CA',
    'country_names' => ['Canada'], 'allowed_hosts' => ['thedukesaloon.com'],
    'verified_fixed_offset' => '-07:00'];
$bcRows = $tribe->parse(json_encode(['events' => [$bcEvent], 'total_pages' => 1], JSON_THROW_ON_ERROR), $bcUrl, $bcDefaults);
$assert(count($bcRows) === 1 && $bcRows[0]['timezone'] === '-07:00'
    && $bcRows[0]['start_date'] === '2027-12-18T21:00:00-07:00',
    'B.C. permanent Pacific time was rejected by stale server timezone data.');
$bcBad = $tribe->parse(json_encode(['events' => [[...$bcEvent,
    'utc_start_date' => '2027-12-19 05:00:00']], 'total_pages' => 1], JSON_THROW_ON_ERROR), $bcUrl, $bcDefaults);
$assert($bcBad === [] && $tribe->reviewIssues() !== [], 'A conflicting B.C. UTC announcement was accepted.');
$held = $tribe->parse(json_encode(['events' => [[...$tribeEvent,
    'url' => 'https://outside.example/event/destruct-a-thon/']], 'total_pages' => 1], JSON_THROW_ON_ERROR), $tribeUrl, $tribeDefaults);
$assert($held === [], 'An external REST event URL gained official-site authority.');
$india = [...$tribeEvent, 'timezone' => 'UTC+5.5', 'start_date' => '2027-01-15 16:00:00',
    'end_date' => '2027-01-15 20:00:00', 'utc_start_date' => '2027-01-15 10:30:00',
    'utc_end_date' => '2027-01-15 14:30:00', 'url' => 'https://sunburn.in/event/sunburn-festival-2027/',
    'venue' => ['venue' => 'Mahalaxmi Race Course', 'address' => 'Keshavrao Khadye Marg',
        'city' => 'Mumbai', 'country' => 'India']];
$indiaDefaults = ['timezone' => 'Asia/Kolkata', 'country_code' => 'IN',
    'country_names' => ['India'], 'allowed_hosts' => ['sunburn.in']];
$indiaUrl = 'https://sunburn.in/wp-json/tribe/events/v1/events?start_date=now';
$assert(count($tribe->parse(json_encode(['events' => [$india], 'total_pages' => 1], JSON_THROW_ON_ERROR),
    $indiaUrl, $indiaDefaults)) === 1, 'Corroborated half-hour venue offset was rejected.');
$india['utc_start_date'] = '2027-01-15 11:30:00';
$assert($tribe->parse(json_encode(['events' => [$india], 'total_pages' => 1], JSON_THROW_ON_ERROR),
    $indiaUrl, $indiaDefaults) === [], 'An inconsistent half-hour offset was accepted.');
$southAfrica = [...$tribeEvent, 'timezone' => 'Africa/Johannesburg',
    'start_date' => '2027-01-15 19:30:00', 'end_date' => '2027-01-15 21:00:00',
    'utc_start_date' => '2027-01-15 17:30:00', 'utc_end_date' => '2027-01-15 19:00:00',
    'url' => 'https://theatreonthesquare.co.za/show/live-at-the-square/2027-01-15/',
    'venue' => ['venue' => 'Theatre on the Square', 'address' => 'Nelson Mandela Square',
        'city' => 'Sandton', 'country' => 'South Africa']];
$saDefaults = ['timezone' => 'Africa/Johannesburg', 'country_code' => 'ZA',
    'country_names' => ['South Africa'], 'allowed_hosts' => ['theatreonthesquare.co.za']];
$saUrl = 'https://theatreonthesquare.co.za/wp-json/tribe/events/v1/events?start_date=now';
$assert(count($tribe->parse(json_encode(['events' => [$southAfrica], 'total_pages' => 1], JSON_THROW_ON_ERROR),
    $saUrl, $saDefaults)) === 1, 'A dated same-site official show URL was rejected.');
$portugal = [...$tribeEvent, 'timezone' => 'Europe/Lisbon',
    'start_date' => '2027-02-27 19:00:00', 'end_date' => '2027-02-27 22:30:00',
    'utc_start_date' => '2027-02-27 19:00:00', 'utc_end_date' => '2027-02-27 22:30:00',
    'url' => 'https://ejns.pt/atividade/faiths-night-out-2027/',
    'venue' => ['venue' => 'Centro de Congressos de Lisboa', 'address' => 'Praça das Indústrias 1',
        'city' => 'Lisboa', 'country' => 'Portugal']];
$portugalDefaults = ['timezone' => 'Europe/Lisbon', 'country_code' => 'PT',
    'country_names' => ['Portugal'], 'allowed_hosts' => ['ejns.pt']];
$portugalUrl = 'https://ejns.pt/wp-json/tribe/events/v1/events?start_date=now';
$assert(count($tribe->parse(json_encode(['events' => [$portugal], 'total_pages' => 1], JSON_THROW_ON_ERROR),
    $portugalUrl, $portugalDefaults)) === 1, 'A verified same-host Portuguese activity URL was rejected.');
$portugal['url'] = 'https://outside.example/atividade/faiths-night-out-2027/';
$assert($tribe->parse(json_encode(['events' => [$portugal], 'total_pages' => 1], JSON_THROW_ON_ERROR),
    $portugalUrl, $portugalDefaults) === [], 'An outside-host Portuguese activity gained source authority.');

// A removed source and all its materialized events can be rolled back safely.
(require database_path('migrations/2026_12_06_120000_add_event_source_imports.php'))->down();
$assert(!Schema::hasTable('event_source_records') && !Schema::hasColumn('events', 'source_import_key'), 'Source migration rollback failed.');
echo "PASS {$passed} checks: source trust, provenance, updates, flyer preservation, paid-event protection, strict dates, unknown times, dedupe, bounded recurrence, cancellation, JSON-LD, URL policy, redirects, commands and migration rollback. In-memory database only; no live HTTP or messages.\n";
