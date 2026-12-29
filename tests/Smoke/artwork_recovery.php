<?php

// Real import/provenance/storage with memory SQLite and fake public HTTP only.
use App\Models\Event;
use App\Services\EventSources\AnnouncedEventImporter;
use App\Services\EventSources\EventArtworkRecovery;
use App\Services\EventSources\PublicHostResolver;
use App\Services\EventSources\SourceArtworkCache;
use Carbon\CarbonImmutable;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
set_exception_handler(static function (Throwable $exception): void {
    fwrite(STDERR, 'FAIL '.get_class($exception).': '.$exception->getMessage()."\n"); exit(1);
});
config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:', 'cache.default' => 'array', 'queue.default' => 'sync']);
DB::purge('sqlite'); DB::setDefaultConnection('sqlite');
CarbonImmutable::setTestNow('2026-12-06 12:00:00 UTC'); Carbon::setTestNow(CarbonImmutable::now());
Illuminate\Support\Facades\ParallelTesting::resolveTokenUsing(static fn () => 'artwork-recovery-'.getmypid());
Mail::fake(); Storage::fake('public'); Http::preventStrayRequests();
Schema::create('companies', fn (Blueprint $table) => $table->id());
Schema::create('admins', fn (Blueprint $table) => $table->id());
foreach (['2025_10_29_000001_create_events_table.php', '2025_11_27_112953_make_company_id_nullable_in_events_table.php', '2025_11_12_150000_add_external_event_fields_to_events_table.php', '2025_10_31_112216_add_region_to_events_table.php', '2026_12_06_120000_add_event_source_imports.php', '2026_12_06_130000_create_operations_agent_tables.php', '2026_12_06_200000_add_event_artwork_cases.php'] as $migration) {
    (require database_path('migrations/'.$migration))->up();
}
foreach (['event_tickets', 'event_orders'] as $table) {
    Schema::create($table, function (Blueprint $table) { $table->id(); $table->foreignId('event_id'); });
}
Event::getEventDispatcher()->forget('eloquent.created: '.Event::class);
Event::getEventDispatcher()->forget('eloquent.updated: '.Event::class);
$app->instance(PublicHostResolver::class, new class extends PublicHostResolver {
    public function resolve(string $host): array { return ['8.8.8.8']; }
});
$definition = ['name' => 'Official calendar', 'url' => 'https://calendar.example.com/events', 'format' => 'json', 'enabled' => true, 'official' => true, 'auto_publish' => true,
    'verified_at' => '2026-12-01T00:00:00Z', 'allowed_hosts' => ['calendar.example.com'], 'artwork_hosts' => ['images.example.com'], 'ticket_hosts' => []];
config(['event_sources.sources.recovery' => $definition]);
$importer = app(AnnouncedEventImporter::class); $recovery = app(EventArtworkRecovery::class);
$passed = 0;
$assert = static function (bool $condition, string $message) use (&$passed): void {
    if (! $condition) { throw new RuntimeException($message); } $passed++;
};
$make = static function (string $id) use ($importer): Event {
    $row = ['id' => $id, 'source_url' => 'https://calendar.example.com/events/'.$id, 'title' => 'Verified Night '.$id,
        'start_date' => '2026-12-18T20:00:00+00:00', 'end_date' => '2026-12-19T02:00:00+00:00', 'timezone' => 'Africa/Accra',
        'venue_name' => 'Official Club', 'city' => 'Accra', 'country_code' => 'GH'];
    $report = $importer->import('recovery', [$row]);
    if ($report['created'] !== 1) { throw new RuntimeException('Fixture import failed.'); }

    return Event::where('title', $row['title'])->firstOrFail();
};
$node = static fn (Event $event, array $changes = []) => [...['@type' => 'MusicEvent', '@id' => $event->sourceRecord->external_id, 'url' => $event->sourceRecord->source_url,
    'name' => $event->title, 'startDate' => '2026-12-18T20:00:00+00:00', 'endDate' => '2026-12-19T02:00:00+00:00',
    'location' => ['@type' => 'Place', 'name' => 'Official Club', 'address' => ['addressCountry' => 'GH']], 'image' => 'https://images.example.com/'.$event->sourceRecord->external_id.'.png'], ...$changes];
$html = static fn (array $nodes) => '<html><script type="application/ld+json">'.json_encode($nodes, JSON_THROW_ON_ERROR).'</script></html>';
$image = imagecreatetruecolor(400, 600); imagefill($image, 0, 0, imagecolorallocate($image, 50, 120, 210)); ob_start(); imagepng($image); $png = ob_get_clean(); imagedestroy($image);
$fake = static function (string $body, ?callable $onImage = null) use ($png): void {
    Http::swap(new Factory); Http::preventStrayRequests();
    Http::fake(function ($request) use ($body, $png, $onImage) {
        if (parse_url($request->url(), PHP_URL_HOST) === 'images.example.com') {
            if ($onImage) { $onImage(); }

            return Http::response($png, 200, ['Content-Type' => 'image/png']);
        }

        return Http::response($body, 200, ['Content-Type' => 'text/html']);
    });
};
$good = $make('good'); $before = $good->getAttributes(); $fake($html([$node($good)]));
$report = $recovery->run();
$assert($report['recovered'] === 1 && $report['open_cases'] === 0 && $good->fresh()->banner_image === 'https://images.example.com/good.png', 'Exact official structured flyer was not recovered.');
$assert(Storage::disk('public')->exists(SourceArtworkCache::relativePath('https://images.example.com/good.png')), 'Recovery published an image before safe local raster caching.');
$assert($good->fresh()->sourceRecord->payload['artwork_url'] === $good->fresh()->banner_image, 'Recovered image lost source ownership provenance.');
$assert($good->fresh()->title === $before['title'] && $good->fresh()->getRawOriginal('start_date') === $before['start_date'] && $good->fresh()->status === 'approved', 'Image recovery rewrote event facts or publication status.');
$assert(DB::table('event_artwork_cases')->where('event_id', $good->id)->value('status') === 'recovered', 'Recovery did not leave a durable completed case.');

foreach ([
    'wrong-year' => ['startDate' => '2025-12-18T20:00:00+00:00'],
    'wrong-title' => ['name' => 'Different event'],
    'generic' => ['image' => 'https://images.example.com/PBC-Logo-Event.jpeg'],
    'untrusted-image' => ['image' => 'https://untrusted.example.com/flyer.png'],
    'wrong-venue' => ['location' => ['@type' => 'Place', 'name' => 'Other Club']],
    'wrong-country' => ['location' => ['@type' => 'Place', 'name' => 'Official Club', 'address' => ['addressCountry' => 'France']]],
    'cancelled' => ['eventStatus' => 'https://schema.org/EventCancelled'],
    'wrong-id-url' => ['@id' => 'other', 'url' => 'https://calendar.example.com/events/other'],
] as $id => $changes) {
    $event = $make($id); $fake($html([$node($event, $changes)])); $report = $recovery->run();
    $assert($report['needs_review'] === 1 && $event->fresh()->banner_image === null, 'Unmatched, generic, cancelled or untrusted artwork escaped exact recovery: '.$id);
    Http::assertSentCount(1);
}
$assert(DB::table('operations_incidents')->where('category', 'artwork-coverage')->count() === 1, 'Ordinary missing flyers generated repeated incident rows.');
$assert(DB::table('operations_incidents')->where('category', 'artwork-coverage')->value('occurrences') === 1, 'The quiet artwork backlog increased notification occurrences every batch.');
$fake('<html>No event artwork. <meta property="og:image" content="https://images.example.com/venue-logo.png"></html>');
$report = $recovery->run(); $assert($report['attempted'] === 0, 'Missing-artwork cases bypassed their retry cooldown.'); Http::assertNothingSent();

$ambiguous = $make('ambiguous'); $fake($html([$node($ambiguous), $node($ambiguous, ['image' => 'https://images.example.com/another.png'])]));
$assert($recovery->run()['needs_review'] === 1 && $ambiguous->fresh()->banner_image === null, 'Ambiguous competing flyers were guessed.');
$noLd = $make('no-structured-event'); $fake('<html><meta property="og:image" content="https://images.example.com/generic.jpg"></html>');
$assert($recovery->run()['needs_review'] === 1 && $noLd->fresh()->banner_image === null, 'A generic OG image was used without an exact structured event.');

$editorial = $make('editorial'); $editorial->updateQuietly(['banner_image' => 'events/uploads/brand-logo.png']);
$paid = $make('paid'); DB::table('event_tickets')->insert(['event_id' => $paid->id]);
$fake('not requested'); $report = $recovery->run();
$assert(DB::table('event_artwork_cases')->whereIn('event_id', [$editorial->id, $paid->id])->count() === 0, 'Editorial or paid events were enrolled in automatic artwork recovery.'); Http::assertNothingSent();

$race = $make('editorial-race'); $fake($html([$node($race)]), static fn () => $race->updateQuietly(['banner_image' => 'events/uploads/human-poster.jpg']));
$report = $recovery->run();
$assert($report['protected'] === 1 && $race->fresh()->banner_image === 'events/uploads/human-poster.jpg', 'An editorial upload during HTTP was overwritten.');
$assert($race->fresh()->sourceRecord->payload['artwork_url'] === null, 'A concurrent editorial upload received forged source ownership.');

// HDK publishes a production portrait on its own show page; many dated
// performances share that page. Match the page H1 and exact hero-image alt,
// never the venue logo, a cast photo, or an unrelated OG image.
$hdkKey = 'venue-q1734009-21561734';
$hdkUrl = 'https://www.hdk.cz/repertoar/andel-pane';
$hdkImage = 'https://www.hdk.cz/assets/components/phpthumbof/cache/3000x1542-ap-01.350146a6edabc872b2dc581a3a0bfaa1.jpg';
$hdkDefinition = [...$definition, 'url' => 'https://www.hdk.cz/', 'allowed_hosts' => ['www.hdk.cz'],
    'artwork_hosts' => ['www.hdk.cz'], 'format' => 'venue-index-jsonld', 'default_timezone' => 'Europe/Prague',
    'default_country_code' => 'CZ'];
config(['event_sources.sources.'.$hdkKey => $hdkDefinition]);
$hdkRow = ['id' => 'hdk-andel-20261225', 'source_url' => $hdkUrl, 'title' => 'Anděl Páně',
    'start_date' => '2026-12-25T18:00:00+01:00', 'end_date' => '2026-12-25T21:00:00+01:00',
    'timezone' => 'Europe/Prague', 'venue_name' => 'Hudební divadlo Karlín', 'city' => 'Prague', 'country_code' => 'CZ'];
$assert($importer->import($hdkKey, [$hdkRow])['created'] === 1, 'HDK production fixture failed to import.');
$hdkEvent = Event::where('title', 'Anděl Páně')->firstOrFail();
$hdkLater = [...$hdkRow, 'id' => 'hdk-andel-20261226',
    'start_date' => '2026-12-26T18:00:00+01:00', 'end_date' => '2026-12-26T21:00:00+01:00'];
$assert($importer->import($hdkKey, [$hdkLater])['created'] === 1,
    'A second performance on the same official production page failed to import.');
$hdkLaterEvent = Event::where('title', 'Anděl Páně')->orderByDesc('id')->firstOrFail();
$hdkPage = static fn (string $title = 'Anděl Páně', string $imageAlt = 'Anděl Páně', string $extra = ''): string =>
    '<html><head><meta property="og:image" content="https://www.hdk.cz/assets/images/hdk-logo-white.svg"></head>'
    .'<body><main id="main-content" class="page-performance"><h1>'.$title.'</h1>'
    .'<img src="/assets/images/hdk-logo-white.svg" alt="Logo Hudební divadlo Karlín">'
    .'<img src="/assets/components/phpthumbof/cache/3000x1542-ap-01.350146a6edabc872b2dc581a3a0bfaa1.jpg" alt="'.$imageAlt.'">'
    .$extra.'</main></body></html>';
$hdkArtwork = app(App\Services\EventSources\HdkProductionArtwork::class);
$assert($hdkArtwork->recover($hdkUrl, $hdkPage(), $hdkRow, $hdkDefinition) === $hdkImage,
    'HDK production artwork did not match the exact official show image.');
$zlatovlaskaUrl = 'https://www.hdk.cz/repertoar/zlatovlaska';
$zlatovlaskaImage = 'https://www.hdk.cz/assets/components/phpthumbof/cache/3000x1542-zlatovlaska.1ba6febe85844b6840129404c24db2fa.jpg';
$zlatovlaskaPage = static fn (string $headline): string => '<html><body><main class="page-performance">'
    .'<h1>'.$headline.'</h1><img src="/assets/components/phpthumbof/cache/3000x1542-zlatovlaska.1ba6febe85844b6840129404c24db2fa.jpg" alt="Zlatovláska">'
    .'</main></body></html>';
$assert($hdkArtwork->recover($zlatovlaskaUrl, $zlatovlaskaPage('Zlatovláska – pohádka, kterou znáte.'),
    ['title' => 'Zlatovláska'], $hdkDefinition) === $zlatovlaskaImage,
    'HDK UTF-8 show title with a clearly delimited tagline lost its exact hero image.');
$assert($hdkArtwork->recover($zlatovlaskaUrl, $zlatovlaskaPage('Zlatovláska 2'),
    ['title' => 'Zlatovláska'], $hdkDefinition) === null,
    'An undelimited or sequel title was confused with the existing HDK production.');
foreach ([
    [$hdkUrl, $hdkPage('Different show')],
    [$hdkUrl, $hdkPage('Anděl Páně', 'Different show')],
    [$hdkUrl, $hdkPage('Anděl Páně', 'Anděl Páně', '<img src="/assets/components/phpthumbof/cache/other.jpg" alt="Anděl Páně">')],
    ['https://www.hdk.cz/o-divadle/andel-pane', $hdkPage()],
] as [$url, $page]) {
    $assert($hdkArtwork->recover($url, $page, $hdkRow, $hdkDefinition) === null,
        'HDK mismatched page, title or image escaped exact artwork proof.');
}
Http::swap(new Factory); Http::preventStrayRequests();
$hdkPageFetches = 0; $hdkImageFetches = 0;
Http::fake(function ($request) use ($hdkImage, $png, $hdkPage, &$hdkPageFetches, &$hdkImageFetches) {
    if ($request->url() === $hdkImage) {
        $hdkImageFetches++;
        return Http::response($png, 200, ['Content-Type' => 'image/png']);
    }
    $hdkPageFetches++;
    return Http::response($hdkPage(), 200, ['Content-Type' => 'text/html']);
});
$hdkReport = $recovery->run(2, 25, $hdkKey);
$assert($hdkReport['recovered'] === 2 && $hdkEvent->fresh()->banner_image === $hdkImage
    && $hdkLaterEvent?->fresh()->banner_image === $hdkImage,
    'Both HDK performances did not recover their own source-owned production image.');
$assert($hdkPageFetches === 1 && $hdkImageFetches === 1,
    'A bounded HDK recovery batch fetched the same production page or optimized image more than once.');
$assert($hdkEvent->fresh()->sourceRecord->payload['artwork_url'] === $hdkImage
    && Storage::disk('public')->exists(SourceArtworkCache::relativePath($hdkImage)),
    'HDK recovery lost source ownership or optimized local artwork cache.');

$retry = Event::where('title', 'Verified Night wrong-year')->firstOrFail();
DB::table('event_artwork_cases')->where('event_id', $retry->id)->update(['next_attempt_at' => now()->subMinute()]);
$fake($html([$node($retry)])); $report = $recovery->run(1);
$assert($report['attempted'] === 1 && $report['recovered'] === 1 && $retry->fresh()->banner_image !== null, 'A formerly missing flyer never recovered when its source was corrected.');
$assert(count($report['by_source']) === 1 && isset($report['by_city'][0]->total), 'Backlog counts are not grouped by source and city.');
$assert(! str_contains(json_encode($report), 'Verified Night') && ! str_contains(json_encode($report), 'https://'), 'Aggregate operational health exposes record details or provider text.');
$unsafeSource = $make('unsafe-source'); $unsafeSource->sourceRecord->update(['source_url' => 'https://127.0.0.1/private']); $fake('not requested');
$assert($recovery->run()['needs_review'] === 1 && $unsafeSource->fresh()->banner_image === null, 'A changed private provenance URL escaped source validation.'); Http::assertNothingSent();

// A large healthy inventory must not trigger one write per event or starve later gaps.
$healthy = [];
for ($i = 0; $i < 505; $i++) {
    $healthy[] = ['title' => 'Healthy '.$i, 'slug' => 'healthy-'.$i, 'status' => 'approved', 'is_external' => true,
        'event_source_record_id' => $good->event_source_record_id, 'banner_image' => 'https://images.example.com/specific-flyer.png',
        'start_date' => '2026-12-18 20:00:00', 'end_date' => '2026-12-19 02:00:00'];
}
foreach (array_chunk($healthy, 100) as $chunk) { DB::table('events')->insert($chunk); }
$later = $make('later-than-first-500'); $fake($html([$node($later)])); Cache::forget('events:artwork-recovery:cursor');
DB::enableQueryLog(); DB::flushQueryLog();
$report = $recovery->run();
$assert($report['audit_partial'] && $report['scanned'] === 500 && $later->fresh()->banner_image === null, 'A partial inventory sweep was falsely reported as complete.');
$assert(count(DB::getQueryLog()) < 100, 'Healthy event artwork auditing performs hundreds of redundant database writes.'); DB::disableQueryLog();
$report = $recovery->run();
$assert(! $report['audit_partial'] && $report['recovered'] === 1 && $later->fresh()->banner_image !== null, 'Artwork missing after the first500 events starved behind healthy events.');
$lock = Cache::lock('events:recover-artwork', 60); $lock->get();
$assert(Artisan::call('events:recover-artwork') === 0 && str_contains(Artisan::output(), 'already running'), 'Overlapping recovery batches ignored the lock.'); $lock->release();
Mail::assertNothingSent(); $passed++;
(require database_path('migrations/2026_12_06_200000_add_event_artwork_cases.php'))->down();
$assert(! Schema::hasTable('event_artwork_cases') && Event::count() > 0, 'Artwork-case rollback deleted event data.');
Storage::disk('public')->deleteDirectory('events/source-artwork');
echo "PASS {$passed} exact-event artwork recovery, provenance, editorial/paid protection, unsafe and ambiguous images, durable quiet backlog, retry, locking and rollback checks. No live HTTP or mail.\n";
