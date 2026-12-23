<?php

// Isolated, deterministic regression checks. No production database, HTTP or paid AI requests.
use App\Models\Event;
use App\Models\EventSourceRecord;
use App\Services\EventSources\AnnouncedEventImporter;
use App\Services\SEO\CalendarSeoMaintenance;
use App\Services\SEO\IndexNowService;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
set_exception_handler(static function (Throwable $exception): void {
    fwrite(STDERR, 'FAIL '.get_class($exception).': '.$exception->getMessage()."\n");
    exit(1);
});
config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:', 'cache.default' => 'array', 'queue.default' => 'sync']);
DB::purge('sqlite');
DB::setDefaultConnection('sqlite');
Http::preventStrayRequests();
$clock = static function (string $date): void {
    Carbon::setTestNow($date);
    CarbonImmutable::setTestNow($date);
};
$clock('2026-12-06 12:00:00 UTC');
Schema::create('companies', fn (Blueprint $table) => $table->id());
Schema::create('admins', fn (Blueprint $table) => $table->id());
foreach (['2025_10_29_000001_create_events_table.php', '2025_11_27_112953_make_company_id_nullable_in_events_table.php', '2025_11_12_150000_add_external_event_fields_to_events_table.php', '2025_10_31_112216_add_region_to_events_table.php', '2026_12_06_120000_add_event_source_imports.php'] as $migration) {
    (require database_path('migrations/'.$migration))->up();
}
Schema::table('events', function (Blueprint $table) {
    $table->json('ai_tags')->nullable();
    $table->json('ai_faqs')->nullable();
});
Schema::create('categories', function (Blueprint $table) {
    $table->id();
    $table->string('name');
});
Schema::create('event_category', function (Blueprint $table) {
    $table->foreignId('event_id');
    $table->foreignId('category_id');
    $table->timestamps();
});
foreach (['event_tickets', 'event_orders'] as $table) {
    Schema::create($table, function (Blueprint $table) {
        $table->id();
        $table->foreignId('event_id');
    });
}
$checks = 0;
$assert = static function (bool $condition, string $message) use (&$checks): void {
    if (! $condition) {
        throw new RuntimeException($message);
    }
    $checks++;
};
$base = ['title' => 'Official Jazz Night', 'slug' => 'official-jazz-night', 'start_date' => '2026-12-20 01:00:00', 'end_date' => '2026-12-20 05:00:00', 'timezone' => 'America/New_York', 'event_type' => 'single', 'location_type' => 'venue', 'venue_name' => 'Announced Hall', 'city' => 'New York', 'country_code' => 'US', 'status' => 'approved'];
$event = Event::create($base)->fresh();
$assert(filled($event->meta_title) && filled($event->meta_description) && count($event->ai_tags) > 0 && count($event->ai_faqs) > 0, 'Approved event did not receive deterministic SEO.');
$assert(! str_contains(json_encode([$event->meta_title, $event->meta_description, $event->ai_tags, $event->ai_faqs]), 'Ghana'), 'A US event received an invented Ghana location.');
$assert(str_contains($event->meta_description, 'December 19, 2026'), 'SEO date did not use the announced local timezone.');
$assert(in_array($event->public_url, Cache::get('seo:indexnow:pending_urls', []), true), 'New event was not queued for indexing.');
$assert((string) $event->updated_at === (string) $event->created_at, 'Immediate metadata generation advanced event timestamps.');
$revision = Cache::get('public:events:revision');
Cache::forget('seo:indexnow:pending_urls');
Cache::forget('seo:indexnow:pending_versions');
$clock('2026-12-06 13:00:00 UTC');
$event->update(['views_count' => 1]);
$assert(Cache::get('seo:indexnow:pending_urls', []) === [] && Cache::get('public:events:revision') === $revision, 'An analytics-only update changed SEO or indexing state.');
$clock('2026-12-06 14:00:00 UTC');
$event->update(['title' => 'Official Jazz Evening', 'city' => 'Boston', 'start_date' => '2026-12-21 01:00:00', 'end_date' => '2026-12-21 05:00:00']);
$event->refresh();
$assert(str_contains($event->meta_title, 'Boston') && str_contains($event->meta_title, 'Jazz Evening'), 'Generated SEO did not follow factual title/location edits.');
$assert(in_array('Boston', $event->ai_tags, true) && ! in_array('New York', $event->ai_tags, true), 'Generated tags retained an outdated location.');
$assert(str_contains(json_encode($event->ai_faqs), 'December 20, 2026'), 'Generated FAQs retained an outdated date.');
$assert(Cache::get('seo:indexnow:pending_urls') === [$event->public_url] && Cache::get('public:events:revision') !== $revision, 'Factual event edit did not queue exactly one URL and invalidate caches.');
$event->update(['meta_title' => 'Curated event title', 'meta_description' => 'Curated description', 'ai_tags' => ['curated-tag'], 'ai_faqs' => [['question' => 'Curated?', 'answer' => 'Curated answer.']]]);
$event->update(['title' => 'Renamed Official Event', 'city' => 'Chicago']);
$event->refresh();
$assert($event->meta_title === 'Curated event title' && $event->meta_description === 'Curated description' && $event->ai_tags === ['curated-tag'], 'Custom metadata or tags were overwritten.');
$assert($event->ai_faqs[0]['answer'] === 'Curated answer.', 'Custom FAQs were overwritten.');
Cache::forget('seo:indexnow:pending_urls');
Cache::forget('seo:indexnow:pending_versions');
$revision = Cache::get('public:events:revision');
try {
    DB::transaction(function () use ($event, $assert, $revision): void {
        $event->update(['title' => 'Rolled Back Announcement']);
        $assert(Cache::get('seo:indexnow:pending_urls', []) === [] && Cache::get('public:events:revision') === $revision, 'SEO state changed before transaction commit.');
        throw new RuntimeException('intentional rollback');
    });
} catch (RuntimeException $exception) {
    if ($exception->getMessage() !== 'intentional rollback') {
        throw $exception;
    }
}
$event->refresh();
$assert($event->title === 'Renamed Official Event' && Cache::get('seo:indexnow:pending_urls', []) === [] && Cache::get('public:events:revision') === $revision, 'Rolled-back event was indexed or invalidated caches.');
$event->update(['status' => 'cancelled']);
$assert(Cache::get('seo:indexnow:pending_urls') === [$event->public_url], 'A public cancellation was not queued for recrawling.');

$seed = static fn (array $attributes) => Event::withoutEvents(function () use ($attributes) {
    $seeded = new Event;
    $seeded->forceFill($attributes)->save();

    return $seeded;
})->fresh();
$missing = $seed([...$base, 'slug' => 'missing-metadata', 'meta_title' => 'Preserved custom title', 'meta_description' => '   ', 'ai_tags' => ['custom-tag'], 'ai_faqs' => [['question' => 'Custom', 'answer' => 'Answer']], 'created_at' => '2025-01-01 10:00:00', 'updated_at' => '2025-01-01 10:00:00', 'approved_at' => '2025-01-01 10:00:00']);
$missing2 = $seed([...$base, 'slug' => 'missing-metadata-two', 'title' => 'Another Official Event', 'meta_title' => null, 'meta_description' => null, 'ai_tags' => [], 'ai_faqs' => []]);
$maintenance = app(CalendarSeoMaintenance::class);
$report = $maintenance->run(1, true);
$assert($report['processed'] === 1 && $report['updated'] === 0 && Cache::get(CalendarSeoMaintenance::HEALTH_KEY) === null && $missing->fresh()->meta_description === '   ', 'SEO dry run wrote data or ignored its bound.');
$report = $maintenance->run(1);
$missing->refresh();
$assert($report['processed'] === 1 && $report['updated'] === 1 && $report['remaining_events_with_gaps'] === 1, 'Missing SEO backfill did not obey its limit.');
$assert($missing->meta_title === 'Preserved custom title' && $missing->ai_tags === ['custom-tag'] && filled($missing->meta_description), 'Gap repair overwrote existing metadata.');
$assert($missing->updated_at->format('Y-m-d H:i:s') === '2025-01-01 10:00:00' && $missing->approved_at->format('Y-m-d H:i:s') === '2025-01-01 10:00:00', 'Gap repair faked event freshness or republished the event: '.$missing->updated_at.' / '.$missing->approved_at);
$report = $maintenance->run(500);
$assert($report['updated'] === 1 && $report['missing_meta_titles'] === 0 && $report['missing_meta_descriptions'] === 0 && $report['paid_api_requests'] === 0, 'SEO health did not accurately report repaired gaps and API usage.');
$revision = Cache::get('public:events:revision');
$updatedAt = $missing2->fresh()->updated_at->toIso8601String();
$clock('2026-12-06 15:00:00 UTC');
$report = $maintenance->run(500);
$assert($report['processed'] === 0 && $report['updated'] === 0 && $missing2->fresh()->updated_at->toIso8601String() === $updatedAt && Cache::get('public:events:revision') === $revision, 'A repeated maintenance pass rewrote complete metadata.');
$assert(Cache::get(CalendarSeoMaintenance::HEALTH_KEY)['checked_at'] === $report['checked_at'] && $report['pending_indexnow_urls'] > 0, 'Calendar SEO health was not recorded.');
$unknown = Event::create([...$base, 'slug' => 'unknown-location-time', 'title' => 'Official Date Announcement', 'city' => null, 'country_code' => null, 'venue_name' => null, 'location_type' => 'tba', 'time_to_be_confirmed' => true]);
$assert(str_contains(json_encode($unknown->ai_faqs), 'venue is to be confirmed') && str_contains(json_encode($unknown->ai_faqs), 'time is to be confirmed') && ! str_contains(json_encode($unknown->ai_tags), 'Ghana'), 'Unknown location or time was invented.');
$assert(Artisan::call('seo:maintain-calendar', ['--dry-run' => true]) === 0 && Artisan::call('seo:maintain-calendar', ['--limit' => '99999']) !== 0, 'SEO maintenance command validation failed.');

$sourceDefinition = ['enabled' => true, 'name' => 'Official test', 'url' => 'https://calendar.example.com/feed', 'format' => 'json', 'official' => true, 'verified_at' => '2026-12-01T00:00:00Z', 'auto_publish' => true, 'allowed_hosts' => ['calendar.example.com'], 'ticket_hosts' => [], 'artwork_hosts' => []];
config(['event_sources.sources.seo-test' => $sourceDefinition]);
$sourceRow = ['id' => 'stable-announcement', 'source_url' => 'https://calendar.example.com/stable', 'title' => 'Stable Official Announcement', 'start_date' => '2026-12-25T20:00:00Z', 'end_date' => '2026-12-26T01:00:00Z', 'timezone' => 'Africa/Accra', 'venue_name' => 'Official Venue', 'recurrence' => ['frequency' => 'weekly', 'interval' => 1, 'until' => '2027-01-15']];
$importer = app(AnnouncedEventImporter::class);
$importer->import('seo-test', [$sourceRow]);
$sourced = EventSourceRecord::where('external_id', 'stable-announcement')->firstOrFail()->event;
$snapshot = [$sourced->approved_at->toIso8601String(), $sourced->updated_at->toIso8601String(), $sourced->occurrences()->get()->map(fn ($child) => [$child->id, $child->approved_at->toIso8601String(), $child->updated_at->toIso8601String()])->all()];
$revision = Cache::get('public:events:revision');
Cache::forget('seo:indexnow:pending_urls');
Cache::forget('seo:indexnow:pending_versions');
$clock('2026-12-06 16:00:00 UTC');
$importer->import('seo-test', [$sourceRow]);
$sourced->refresh();
$assert([$sourced->approved_at->toIso8601String(), $sourced->updated_at->toIso8601String(), $sourced->occurrences()->get()->map(fn ($child) => [$child->id, $child->approved_at->toIso8601String(), $child->updated_at->toIso8601String()])->all()] === $snapshot, 'Identical source refresh advanced event or occurrence timestamps.');
$assert(Cache::get('public:events:revision') === $revision && Cache::get('seo:indexnow:pending_urls', []) === [], 'Identical source refresh churned SEO cache or indexing.');

$firstUrl = 'https://example.com/events/one';
$secondUrl = 'https://example.com/events/two';
$queue = new class($firstUrl, $secondUrl) extends IndexNowService
{
    public function __construct(private string $first, private string $second) {}

    public function submitUrls(array $urls): bool
    {
        $this->queueUrls([$this->first, $this->second]);

        return true;
    }
};
$queue->queueUrls([$firstUrl]);
$assert($queue->flushQueued() === 1 && Cache::get('seo:indexnow:pending_urls') === [$firstUrl, $secondUrl], 'Concurrent indexing additions or same-URL edits were lost during flush.');
$successful = new class extends IndexNowService
{
    public function submitUrls(array $urls): bool
    {
        return true;
    }
};
$assert($successful->flushQueued() === 2 && Cache::get('seo:indexnow:pending_urls') === [], 'Successfully submitted unchanged URLs remained queued.');
Http::assertNothingSent();
$assert(true, 'Unexpected HTTP request.');
echo "PASS {$checks} checks: factual instant SEO, custom metadata preservation, local dates, transaction safety, bounded missing-only repair, timestamp preservation, unchanged source refresh, indexing concurrency and health. In-memory database only; no HTTP or paid API requests.\n";
