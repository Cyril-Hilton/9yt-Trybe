<?php

// Real schema/import regression; isolated memory SQLite, no provider calls or production records.
use App\Models\Event;
use App\Services\EventSources\AnnouncedEventImporter;
use App\Services\EventSources\AnnouncedEventNormalizer;
use App\Services\EventSources\EventFeedParser;
use App\Services\EventSources\SourceArtworkCache;
use Carbon\CarbonImmutable;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
set_exception_handler(static function (Throwable $exception): void {
    fwrite(STDERR, 'FAIL '.get_class($exception).': '.$exception->getMessage()."\n"); exit(1);
});
config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:', 'cache.default' => 'array', 'queue.default' => 'sync']);
DB::purge('sqlite'); DB::setDefaultConnection('sqlite');
CarbonImmutable::setTestNow('2026-12-06 12:00:00 UTC');
Illuminate\Support\Carbon::setTestNow('2026-12-06 12:00:00 UTC');
Http::preventStrayRequests();
Schema::create('companies', fn (Blueprint $table) => $table->id());
Schema::create('admins', fn (Blueprint $table) => $table->id());
foreach (['2025_10_29_000001_create_events_table.php', '2025_11_27_112953_make_company_id_nullable_in_events_table.php', '2025_11_12_150000_add_external_event_fields_to_events_table.php', '2025_10_31_112216_add_region_to_events_table.php', '2026_12_06_120000_add_event_source_imports.php'] as $migration) {
    (require database_path('migrations/'.$migration))->up();
}
foreach (['event_tickets', 'event_orders'] as $table) {
    Schema::create($table, function (Blueprint $table) { $table->id(); $table->foreignId('event_id'); });
}
Event::getEventDispatcher()->forget('eloquent.created: '.Event::class);
Event::getEventDispatcher()->forget('eloquent.updated: '.Event::class);
$passed = 0;
$assert = static function (bool $condition, string $message) use (&$passed): void {
    if (!$condition) { throw new RuntimeException($message); } $passed++;
};
$definition = ['name' => 'Verified artwork fixture', 'url' => 'https://calendar.example.com/events', 'format' => 'json', 'enabled' => true, 'official' => true, 'auto_publish' => true, 'verified_at' => '2026-12-01T00:00:00Z', 'allowed_hosts' => ['calendar.example.com'], 'ticket_hosts' => ['tickets.example.com'], 'artwork_hosts' => ['images.example.com']];
config(['event_sources.sources.artwork-url-test' => $definition, 'event_sources.horizon_days' => 180, 'event_sources.max_events_per_source' => 200]);
$prefix = 'https://images.example.com/events/';
$url = $prefix.str_repeat('a', 2048 - strlen($prefix) - 4).'.jpg';
$row = ['id' => 'real-long-public-cdn-url', 'source_url' => 'https://calendar.example.com/events/official', 'title' => 'Verified concert with long artwork URL', 'start_date' => '2026-12-12T20:00:00+00:00', 'end_date' => '2026-12-13T03:00:00+00:00', 'timezone' => 'Africa/Accra', 'venue_name' => 'Verified venue', 'country_code' => 'GH', 'city' => 'Accra', 'external_ticket_url' => 'https://tickets.example.com/official', 'artwork_url' => $url];
$normalizer = app(AnnouncedEventNormalizer::class); $parser = app(EventFeedParser::class);
$assert(strlen($url) === 2048, 'The boundary fixture does not have the intended length.');
$assert($normalizer->normalize($row, $definition)['artwork_url'] === $url, 'The normalizer rejected or truncated a legitimate2048-byte CDN URL.');
$parsed = $parser->parse(json_encode(['events' => [$row]], JSON_THROW_ON_ERROR), 'json', $definition['url']);
$assert(count($parsed) === 1 && $parsed[0]['artwork_url'] === $url && $parser->reviewIssues() === [], 'The feed parser silently excluded a verified long-artwork announcement.');
$jsonLd = ['@context' => 'https://schema.org', '@type' => 'MusicEvent', 'url' => $row['source_url'], 'name' => $row['title'], 'startDate' => $row['start_date'], 'endDate' => $row['end_date'], 'image' => ['@type' => 'ImageObject', 'url' => $url], 'location' => ['@type' => 'Place', 'name' => $row['venue_name'], 'address' => ['addressLocality' => 'Accra', 'addressCountry' => ['@type' => 'Country', 'name' => 'GH']]]];
$parsedJsonLd = $parser->parse(json_encode($jsonLd, JSON_THROW_ON_ERROR), 'jsonld', $definition['url'], ['timezone' => 'Africa/Accra']);
$assert(count($parsedJsonLd) === 1 && $parsedJsonLd[0]['artwork_url'] === $url, 'JSON-LD image objects still lose legitimate long artwork URLs.');
$assert($parsedJsonLd[0]['country_code'] === 'GH', 'The artwork change regressed the country-object fallback.');
$migration = require database_path('migrations/2026_12_06_190000_expand_event_artwork_urls.php');
$migration->up();
$assert(Schema::getColumnType('events', 'banner_image') === 'text', 'The migration did not widen actual artwork storage to TEXT.');
$importer = app(AnnouncedEventImporter::class); $report = $importer->import('artwork-url-test', [$row]); $event = Event::firstOrFail();
$assert($report['created'] === 1 && $report['errors'] === [] && $event->banner_image === $url, 'Import did not persist the complete verified CDN URL.');
$assert($event->sourceRecord->payload['artwork_url'] === $url, 'Stored provenance truncated the original artwork URL.');
$assert(strlen(SourceArtworkCache::relativePath($url)) < 191, 'A long remote URL creates an unsafe or oversized local cache path.');
$assert(DB::select('PRAGMA foreign_key_check') === [], 'Widening artwork storage damaged event/source foreign keys.');
try { $migration->down(); $rejected = false; } catch (RuntimeException $exception) { $rejected = true; }
$assert($rejected && $event->fresh()->banner_image === $url, 'Rollback could truncate a legitimate long artwork value.');
$event->updateQuietly(['banner_image' => 'events/banners/editorial-original.jpg']);
$updated = [...$row, 'artwork_url' => $prefix.str_repeat('b', 600).'.webp'];
$report = $importer->import('artwork-url-test', [$updated]);
$assert($event->fresh()->banner_image === 'events/banners/editorial-original.jpg', 'A long source URL overwrote an uploaded editorial flyer.');
foreach ([
    $url.'x',
    str_replace('https://', 'http://', $url),
    str_replace('images.example.com', 'untrusted.example.com', $url),
    'https://127.0.0.1/'.str_repeat('a', 300).'.jpg',
    'https://user:password@images.example.com/'.str_repeat('a', 300).'.jpg',
] as $unsafe) {
    try { $normalizer->normalize([...$row, 'artwork_url' => $unsafe], $definition); $rejected = false; } catch (InvalidArgumentException $exception) { $rejected = true; }
    $assert($rejected, 'Wider URL storage relaxed the existing length, HTTPS, credentials or source-host protections.');
}
$oversize = $parser->parse(json_encode(['events' => [[...$row, 'artwork_url' => $url.'x']]], JSON_THROW_ON_ERROR), 'json', $definition['url']);
$assert($oversize === [] && count($parser->reviewIssues()) === 1, 'Oversized artwork did not remain in the explicit review path.');
$migration->down();
$assert(Schema::getColumnType('events', 'banner_image') === 'varchar', 'A safe short-path rollback did not restore the original column type.');
$assert($event->fresh()->banner_image === 'events/banners/editorial-original.jpg' && DB::select('PRAGMA foreign_key_check') === [], 'Safe rollback lost editorial artwork or relationship integrity.');
Http::assertNothingSent();
echo "PASS {$passed} long-artwork URL, schema, rollback, provenance and ownership checks.\n";
