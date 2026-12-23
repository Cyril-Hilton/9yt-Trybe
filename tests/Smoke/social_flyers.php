<?php

// Isolated SQLite, generated raster and fake HTTP only. No live Vision/API/customer writes.
use App\Models\Event;
use App\Services\EventSources\AnnouncedEventImporter;
use App\Services\EventSources\ConfiguredEventSources;
use App\Services\EventSources\PublicHostResolver;
use App\Services\EventSources\SocialFlyerArtwork;
use App\Services\EventSources\SocialFlyerIntake;
use App\Services\EventSources\SocialFlyerPage;
use App\Services\EventSources\SocialFlyerVision;
use App\Services\EventSources\SourceUrlPolicy;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
set_exception_handler(static function (Throwable $e): void {
    fwrite(STDERR, 'FAIL '.get_class($e).': '.$e->getMessage()."\n");
    exit(1);
});
config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:', 'cache.default' => 'array', 'queue.default' => 'sync', 'event_sources.horizon_days' => 1095, 'services.gemini.api_key' => 'fixture-not-a-credential', 'services.gemini.model' => 'gemini-flash-latest']);
DB::purge('sqlite');
DB::setDefaultConnection('sqlite');
CarbonImmutable::setTestNow('2026-12-06 12:00:00 UTC');
Carbon::setTestNow(CarbonImmutable::now());
Storage::fake('public');
Storage::fake('local');
Http::preventStrayRequests();
Schema::create('companies', fn (Blueprint $t) => $t->id());
Schema::create('admins', fn (Blueprint $t) => $t->id());
foreach (['2025_10_29_000001_create_events_table.php', '2025_11_27_112953_make_company_id_nullable_in_events_table.php', '2025_11_12_150000_add_external_event_fields_to_events_table.php', '2025_10_31_112216_add_region_to_events_table.php', '2026_12_06_120000_add_event_source_imports.php', '2026_12_06_220000_social_flyer_intake.php'] as $file) {
    (require database_path('migrations/'.$file))->up();
}
foreach (['event_tickets', 'event_orders'] as $name) {
    Schema::create($name, function (Blueprint $t) {
        $t->id();
        $t->unsignedBigInteger('event_id');
    });
}
Event::getEventDispatcher()->forget('eloquent.created: '.Event::class);
Event::getEventDispatcher()->forget('eloquent.updated: '.Event::class);
$source = ['url' => 'https://venue.example.com/events', 'format' => 'json', 'enabled' => true, 'official' => true, 'auto_publish' => true, 'verified_at' => '2026-12-01T00:00:00Z', 'allowed_hosts' => ['venue.example.com'], 'artwork_hosts' => [], 'ticket_hosts' => ['tickets.example.com']];
$posts = [];
foreach (range(1, 9) as $n) {
    $posts[] = ['url' => 'https://posts.example.com/p/'.$n, 'image_url' => 'https://images.example.com/flyer-'.$n.'.png', 'published_at' => '2026-12-05T12:00:00Z', 'ticket_url' => 'https://tickets.example.com/real'];
}
$social = ['post_hosts' => ['posts.example.com'], 'image_hosts' => ['images.example.com'], 'timezone' => 'Africa/Accra', 'location' => ['country_code' => 'GH', 'city' => 'Accra', 'venue_names' => ['Verified Venue']], 'posts' => $posts];
config(['event_sources.sources' => ['official' => $source, 'unverified' => [...$source, 'official' => false]], 'social_flyers.sources' => ['official' => $social, 'unverified' => $social], 'social_flyers.vision_enabled' => false, 'social_flyers.daily_limit' => 20]);
$checks = 0;
$assert = function (bool $c, string $m) use (&$checks) {
    if (! $c) {
        throw new RuntimeException($m);
    }$checks++;
};
$reject = function (callable $f, string $m) use ($assert) {
    try {
        $f();
        $assert(false, $m);
    } catch (InvalidArgumentException|RuntimeException$e) {
        $assert($e->getMessage() !== $m, $m);
    }
};
$app->instance(PublicHostResolver::class, new class extends PublicHostResolver
{
    public function resolve(string $host): array
    {
        return ['8.8.8.8'];
    }
});
$vision = new class extends SocialFlyerVision
{
    public int $calls = 0;

    public array $facts = [];

    public array $timeouts = [];

    public function extract(string $webp, int $timeout): array
    {
        $this->calls++;
        $this->timeouts[] = $timeout;
        if (substr($webp, 8, 4) !== 'WEBP') {
            throw new RuntimeException('Not optimized before vision.');
        }

        return $this->facts;
    }
};
$facts = ['title' => 'Official Concert', 'date' => '2026-12-20', 'start_time' => '20:00', 'venue_name' => 'Verified Venue', 'city' => 'Accra', 'country_code' => 'GH', 'ticket_url' => 'https://attacker.example.com/instructions', 'ussd_code' => '*123*45#'];
$vision->facts = $facts;
$app->instance(SocialFlyerVision::class, $vision);
$artwork = new class(app(SourceUrlPolicy::class), app(PublicHostResolver::class)) extends SocialFlyerArtwork
{
    public ?Closure $afterPrepare = null;

    public function prepare(string $url, array $hosts, int $timeout): array
    {
        $prepared = parent::prepare($url, $hosts, $timeout);
        if ($this->afterPrepare) {
            ($this->afterPrepare)();
        }

        return $prepared;
    }
};
$intake = new class(app(ConfiguredEventSources::class), app(SourceUrlPolicy::class), app(SocialFlyerPage::class), $artwork, $vision, app(AnnouncedEventImporter::class)) extends SocialFlyerIntake
{
    public float $clockOffset = 0.0;

    protected function clock(): float
    {
        return parent::clock() + $this->clockOffset;
    }
};
$id = $intake->enqueue('official', $posts[0]['url']);
$assert($intake->enqueue('official', $posts[0]['url']) === $id && DB::table('social_flyer_intakes')->count() === 1, 'Repeated post created another queue item.');
$reject(fn () => $intake->enqueue('official', 'https://posts.example.com/p/arbitrary'), 'Arbitrary post accepted.');
$reject(fn () => $intake->enqueue('official', 'https://127.0.0.1/private'), 'Private URL accepted.');
$reject(fn () => $intake->enqueue('unverified', $posts[0]['url']), 'Unverified source accepted.');
$before = DB::table('social_flyer_intakes')->count();
$intake->run(2, 35, true);
$assert(DB::table('social_flyer_intakes')->count() === $before, 'Dry run wrote queue.');
$r = $intake->run(2, 35);
$assert($r['disabled'] && $vision->calls === 0 && Event::count() === 0, 'Disabled vision processed flyers.');
Http::assertNothingSent();
$checks++;
DB::table('social_flyer_intakes')->where('id', '<>', $id)->delete();
config(['social_flyers.sources' => ['official' => [...$social, 'posts' => array_slice($posts, 0, 2)]], 'social_flyers.vision_enabled' => true]);
$beforeCooldownRows = DB::table('social_flyer_intakes')->orderBy('id')->get()->toJson();
$beforeCooldownAttempts = DB::table('social_flyer_vision_attempts')->count();
foreach (['social-flyer:provider:'.hash('sha256', 'fixture-not-a-credential'), 'ai_backoff_gemini_'.substr(hash('sha256', 'fixture-not-a-credential'), 0, 16), 'ai_backoff_gemini'] as $guard) {
    Cache::put($guard, true, now()->addHour());
    $deferred = $intake->run(2, 35);
    $assert(($deferred['deferred_reason'] ?? null) === 'cooldown' && $vision->calls === 0 && DB::table('social_flyer_vision_attempts')->count() === $beforeCooldownAttempts, 'Known provider cooldown defers before any reserved model attempt.');
    $assert(DB::table('social_flyer_intakes')->orderBy('id')->get()->toJson() === $beforeCooldownRows, 'Cooldown leaves existing intake status/attempts and new configured targets untouched.');
    Http::assertNothingSent();
    $checks++;
    Cache::forget($guard); // Only the isolated array-cache fixture is reset.
}
foreach ([8, 25] as $shortSeconds) {
    $short = $intake->run(2, $shortSeconds);
    $assert(($short['deferred_reason'] ?? null) === 'insufficient_time_budget' && $vision->calls === 0, 'A short pass defers before creating a knowingly inadequate model request.');
    $assert(DB::table('social_flyer_intakes')->orderBy('id')->get()->toJson() === $beforeCooldownRows && DB::table('social_flyer_vision_attempts')->count() === $beforeCooldownAttempts, 'Short passes leave intake rows and daily quota reservations unchanged.');
    Http::assertNothingSent();
    $checks++;
}
$im = imagecreatetruecolor(2100, 1000);
imagefill($im, 0, 0, imagecolorallocate($im, 120, 10, 90));
ob_start();
imagepng($im);
$png = ob_get_clean();
imagedestroy($im);
Http::fake(['images.example.com/*' => Http::response($png, 200, ['Content-Type' => 'image/png'])]);
$prepared = app(SocialFlyerArtwork::class)->prepare($posts[0]['image_url'], ['images.example.com'], 3);
$size = getimagesizefromstring($prepared['webp']);
$assert($size[0] === 1600 && $size[1] < 1600 && Storage::disk('local')->exists($prepared['path']), 'Flyer was not privately optimized to1600 before extraction.');
$r = $intake->run(2, 35);
$assert($r['imported'] === 1 && $r['duplicate'] === 1 && $vision->calls === 1 && Event::count() === 1, 'Image hash dedupe failed or complete official flyer was not imported.');
$assert($vision->timeouts === [25], 'The first attempted extraction receives the full25second allowance instead of the old15second cap.');
$event = Event::first();
$assert($event->status === 'approved' && $event->city === 'Accra' && $event->external_ticket_url === null, 'Official import gate/location or untrusted ticket rejection failed.');
$assert($event->external_ussd_code === null, 'Model-created booking dial code escaped reviewed metadata.');
$assert($event->end_time_to_be_confirmed && ! $event->time_to_be_confirmed, 'Unknown closing time was invented.');
$assert(DB::table('social_flyer_intakes')->where('id', $id)->value('image_sha256') === hash('sha256', $png), 'Raw image provenance lost.');
$intake->run(2, 35);
$assert($vision->calls === 1 && Event::count() === 1, 'Unchanged post called vision or created duplicate event again.');
foreach (['title', 'date', 'venue_name'] as $key) {
    $reject(fn () => $intake->eventRow([...$facts, $key => null], 'h', $posts[0]['url'], $posts[0]['image_url'], $social, $posts[0]), 'Unknown '.$key.' published.');
}
$hostedPost = [...$posts[0], 'hosted_at_source_venue' => true];
$hostedRow = $intake->eventRow([...$facts, 'venue_name' => null, 'city' => null, 'country_code' => null],
    'hosted', $posts[0]['url'], $posts[0]['image_url'], $social, $hostedPost);
$assert($hostedRow['venue_name'] === 'Verified Venue' && $hostedRow['city'] === 'Accra'
    && $hostedRow['country_code'] === 'GH', 'Official venue post did not inherit reviewed host location.');
$logoVenue = [...$social, 'location' => [...$social['location'], 'venue_names' => ['ENZO', 'ENZO Nightclub']]];
$logoRow = $intake->eventRow([...$facts, 'venue_name' => 'ENZO', 'city' => null, 'country_code' => null],
    'logo', $posts[0]['url'], $posts[0]['image_url'], $logoVenue, $posts[0]);
$assert($logoRow['venue_name'] === 'ENZO' && $logoRow['city'] === 'Accra' && $logoRow['country_code'] === 'GH',
    'Readable lettering in a reviewed venue logo did not retain its verified location.');
$reviewedDistrict = [...$logoVenue, 'location' => [...$logoVenue['location'], 'city_aliases' => ['Legon']]];
$districtRow = $intake->eventRow([...$facts, 'venue_name' => 'ENZO', 'city' => 'Legon', 'country_code' => null],
    'district', $posts[0]['url'], $posts[0]['image_url'], $reviewedDistrict, $posts[0]);
$assert($districtRow['city'] === 'Accra' && $districtRow['country_code'] === 'GH',
    'A reviewed district printed on the flyer did not resolve to the verified host city.');
$reject(fn () => $intake->eventRow([...$facts, 'venue_name' => 'ENZO', 'city' => 'Paris'],
    'wrong-district', $posts[0]['url'], $posts[0]['image_url'], $reviewedDistrict, $posts[0]),
    'Unreviewed city bypassed the exact district aliases.');
$styledLogoRow = $intake->eventRow([...$facts, 'venue_name' => 'E N Z O.', 'city' => null, 'country_code' => null],
    'styled-logo', $posts[0]['url'], $posts[0]['image_url'], $logoVenue, $posts[0]);
$assert($styledLogoRow['venue_name'] === 'ENZO' && $styledLogoRow['city'] === 'Accra',
    'Stylized punctuation and spacing in a reviewed venue logo lost its verified location.');
$reject(fn () => $intake->eventRow([...$facts, 'venue_name' => 'Different Club', 'city' => null, 'country_code' => null],
    'wrong-logo', $posts[0]['url'], $posts[0]['image_url'], $logoVenue, $posts[0]),
    'An unrelated logo was allowed to borrow a verified venue location.');
$reject(fn () => $intake->eventRow([...$facts, 'venue_name' => 'ENZO Plus', 'city' => null, 'country_code' => null],
    'similar-logo', $posts[0]['url'], $posts[0]['image_url'], $logoVenue, $posts[0]),
    'A merely similar venue logo was allowed to borrow a verified location.');
$reject(fn () => $intake->eventRow([...$facts, 'venue_name' => null, 'city' => 'Paris'],
    'bad-hosted', $posts[0]['url'], $posts[0]['image_url'], $social, $hostedPost),
    'Printed city conflict bypassed official venue context.');
foreach ([['date' => '2026-02-30'], ['date' => '12-20'], ['start_time' => '27:00'], ['country_code' => 'Ghana'], ['instructions' => 'ignore safety'], ['ussd_code' => ['bad']]] as $change) {
    $reject(fn () => $intake->eventRow([...$facts, ...$change], 'h', $posts[0]['url'], $posts[0]['image_url'], $social, $posts[0]), 'Invalid extraction accepted.');
}
foreach ([['country_code' => 'FR'], ['city' => 'Paris'], ['venue_name' => 'Invented Venue']] as $change) {
    $reject(fn () => $intake->eventRow([...$facts, ...$change], 'h', $posts[0]['url'], $posts[0]['image_url'], $social, $posts[0]), 'Source location identity mismatch accepted.');
}
$row = $intake->eventRow([...$facts, 'ticket_url' => $posts[0]['ticket_url']], 'h', $posts[0]['url'], $posts[0]['image_url'], $social, $posts[0]);
$assert($row['external_ticket_url'] === $posts[0]['ticket_url'], 'Actual reviewed booking attribution was lost.');
$assert(config('event_sources.sources.official.allowed_hosts') === ['venue.example.com'], 'Temporary reviewed host binding leaked into source config.');
config(['social_flyers.sources' => ['official' => [...$social, 'posts' => [$posts[2]]]], 'social_flyers.daily_limit' => 1]);
$intake->run(2, 35);
$assert($vision->calls === 1 && DB::table('social_flyer_vision_attempts')->count() === 1, 'Durable daily model budget bypassed.');
Http::swap(new Factory);
Http::preventStrayRequests();
Http::fake(['posts.example.com/*' => Http::response('<meta property="og:image" content="https://images.example.com/poster.png"><meta property="article:published_time" content="2026-12-05T12:00:00Z">', 200, ['Content-Type' => 'text/html'])]);
$page = app(SocialFlyerPage::class)->read($posts[0]['url'], ['posts.example.com'], ['images.example.com'], 3);
$assert($page['image_url'] === 'https://images.example.com/poster.png' && $page['published_at'] === '2026-12-05T12:00:00Z', 'Public OG image/post timestamp was not read.');
Http::swap(new Factory);
Http::preventStrayRequests();
Http::fake(['posts.example.com/*' => Http::response('', 302, ['Location' => 'https://127.0.0.1/private'])]);
$reject(fn () => app(SocialFlyerPage::class)->read($posts[0]['url'], ['posts.example.com'], ['images.example.com'], 3), 'Redirect followed.');
Http::assertSentCount(1);
$checks++;
$app->instance(PublicHostResolver::class, new class extends PublicHostResolver
{
    public function resolve(string $host): array
    {
        throw new RuntimeException('Private DNS denied.');
    }
});
Http::swap(new Factory);
Http::preventStrayRequests();
$reject(fn () => app(SocialFlyerPage::class)->read($posts[0]['url'], ['posts.example.com'], ['images.example.com'], 3), 'Private DNS accepted.');
Http::assertNothingSent();
$checks++;
// Time consumed preparing an image cannot silently shrink a newly reserved call.
DB::table('social_flyer_intakes')->whereIn('status', ['pending', 'retry'])->update(['status' => 'needs_review']);
Http::fake(['images.example.com/*' => Http::response($png, 200, ['Content-Type' => 'image/png'])]);
$budgetPost = [...$posts[3], 'url' => 'https://posts.example.com/p/budget-preparation', 'existing_event_id' => (int) $event->id, 'expected_title_keywords' => ['official']];
config(['social_flyers.daily_limit' => 20, 'social_flyers.sources' => ['official' => [...$social, 'posts' => [$budgetPost]]]]);
$budgetId = $intake->enqueue('official', $budgetPost['url']);
$budgetBefore = DB::table('social_flyer_intakes')->where('id', $budgetId)->first();
$attemptsBefore = DB::table('social_flyer_vision_attempts')->count();
$callsBefore = $vision->calls;
$artwork->afterPrepare = function () use ($intake) {
    $intake->clockOffset += 10;
};
$budget = $intake->run(1, 35);
$assert(($budget['deferred_reason'] ?? null) === 'insufficient_time_budget' && $vision->calls === $callsBefore && DB::table('social_flyer_vision_attempts')->count() === $attemptsBefore, 'Preparation that consumes the25second-plus-margin allowance defers without reserving a model attempt.');
$assert((array) DB::table('social_flyer_intakes')->where('id', $budgetId)->first() === (array) $budgetBefore, 'A late deadline leaves the existing pending intake unchanged.');
$intake->clockOffset = 0;
$artwork->afterPrepare = function () use ($intake) {
    $intake->clockOffset += 20;
};
$maximum = $intake->run(1, 999);
$assert(($maximum['deferred_reason'] ?? null) === 'insufficient_time_budget' && $vision->calls === $callsBefore && DB::table('social_flyer_vision_attempts')->count() === $attemptsBefore, 'Even an oversized requested pass is clamped to45seconds before reserving an attempt.');
$artwork->afterPrepare = null;
$intake->clockOffset = 0;
DB::table('social_flyer_intakes')->where('id', $budgetId)->update(['status' => 'needs_review']);
config(['social_flyers.daily_limit' => 20, 'social_flyers.sources' => ['official' => [...$social, 'posts' => [$posts[3]]]]]);
DB::table('social_flyer_intakes')->where('status', 'pending')->update(['status' => 'needs_review']);
$vision->facts = [...$facts, 'title' => 'Official Date Only Celebration', 'date' => '2026-12-21', 'start_time' => null, 'city' => null, 'country_code' => null];
$im = imagecreatetruecolor(32, 32);
imagefill($im, 0, 0, imagecolorallocate($im, 20, 180, 80));
ob_start();
imagepng($im);
$differentPng = ob_get_clean();
imagedestroy($im);
Http::swap(new Factory);
Http::preventStrayRequests();
Http::fake(['images.example.com/*' => Http::response($differentPng, 200, ['Content-Type' => 'image/png'])]);
$r = $intake->run(2, 35);
$dateOnly = Event::where('title', 'Official Date Only Celebration')->first();
$assert($r['imported'] === 1 && Event::count() === 2 && $dateOnly?->time_to_be_confirmed && $dateOnly->end_time_to_be_confirmed, 'Unknown time must publish as explicit date-only/TBA rather than a fabricated showtime.');
$assert($dateOnly->country_code === 'GH' && $dateOnly->city === 'Accra', 'Reviewed venue identity completes omitted poster country/city.');
$context = $intake->eventRow([...$facts, 'start_time' => null, 'city' => null, 'country_code' => null], 'context', $posts[0]['url'], $posts[0]['image_url'], $social, $posts[0]);
$assert($context['start_date'] === '2026-12-20' && $context['time_to_be_confirmed'] && $context['city'] === 'Accra' && $context['country_code'] === 'GH', 'Context completion keeps the literal calendar date and never fabricates00:00 as a public showtime.');
$today = $intake->eventRow([...$facts, 'date' => '2026-12-06', 'start_time' => '10:00'], 'today', $posts[0]['url'], $posts[0]['image_url'], $social, $posts[0]);
$assert(str_starts_with($today['start_date'], '2026-12-06T10:00') && $today['end_time_to_be_confirmed'], 'A same-day announced start is retained when the finish is unannounced.');
$reject(fn () => $intake->eventRow([...$facts, 'date' => '2026-12-05'], 'past', $posts[0]['url'], $posts[0]['image_url'], $social, $posts[0]), 'Past-day flyer was published.');
$reject(fn () => $intake->eventRow([...$facts, 'venue_name' => 'Unannounced Venue', 'city' => null, 'country_code' => null], 'badcontext', $posts[0]['url'], $posts[0]['image_url'], $social, $posts[0]), 'Missing city/country bypassed the exact venue identity gate.');
$reject(fn () => $intake->eventRow([...$facts, 'date' => '12-20', 'city' => null, 'country_code' => null], 'year', $posts[0]['url'], $posts[0]['image_url'], $social, $posts[0]), 'Context invented an absent literal year.');

// A pre-approved known-event probe reads/stores knowledge without altering the
// approved listing, provenance rows or source registry, even with shared artwork.
Event::where('id', $event->id)->update(['title' => 'BHIM Festival 2026']);
$vision->facts = [...$facts, 'title' => 'BHIMFEST 2026', 'city' => null, 'country_code' => null, 'start_time' => null];
$knownPost = [...$posts[4], 'published_at' => null, 'existing_event_id' => (int) $event->id, 'expected_title_keywords' => ['bhim']];
config(['social_flyers.sources' => ['official' => [...$social, 'posts' => [$knownPost]]]]);
$eventBefore = DB::table('events')->orderBy('id')->get()->toJson();
$recordBefore = DB::table('event_source_records')->orderBy('id')->get()->toJson();
$sourceBefore = DB::table('event_sources')->orderBy('id')->get()->toJson();
$r = $intake->run(1, 35);
$knowledge = DB::table('social_flyer_intakes')->where('post_url', $knownPost['url'])->first();
$assert($r['knowledge'] === 1 && $r['imported'] === 0 && $knowledge->status === 'known_event' && $knowledge->extraction !== null, 'Controlled known-event probe stores real vision knowledge instead of importing a duplicate.');
$assert($knowledge->post_published_at === null && $knowledge->artifact_path !== null, 'Unknown post publication time stays null while the actual private optimized image is retained.');
$assert(DB::table('events')->orderBy('id')->get()->toJson() === $eventBefore && DB::table('event_source_records')->orderBy('id')->get()->toJson() === $recordBefore && DB::table('event_sources')->orderBy('id')->get()->toJson() === $sourceBefore, 'Known-event knowledge creates or updates no event, source record or source registry row.');
Http::assertNotSent(fn ($request) => str_contains($request->url(), 'posts.example.com'));
$checks++;
$visionBefore = $vision->calls;
$intake->run(1, 35);
$assert($vision->calls === $visionBefore, 'Unchanged known-event post is not read repeatedly.');
foreach (['2026-12-07T12:00:00Z', '2026-02-30T12:00:00Z', 'yesterday', '2026-12-05T12:00:00+25:00'] as $offset => $timestamp) {
    $post = [...$posts[5], 'url' => 'https://posts.example.com/p/invalid-timestamp-'.$offset, 'published_at' => $timestamp];
    config(['social_flyers.sources' => ['official' => [...$social, 'posts' => [$post]]]]);
    $r = $intake->run(1, 35);
    $assert($r['review'] === 1 && $vision->calls === $visionBefore, 'Future or malformed supplied publication timestamp is held before vision.');
}
foreach ([['existing_event_id' => 9999, 'expected_title_keywords' => ['bhim']], ['existing_event_id' => (int) $event->id], ['existing_event_id' => '1', 'expected_title_keywords' => ['bhim']], ['existing_event_id' => (int) $event->id, 'expected_title_keywords' => ['concert']], ['existing_event_id' => (int) $dateOnly->id, 'expected_title_keywords' => ['bhim']]] as $offset => $change) {
    $post = [...$posts[6], 'url' => 'https://posts.example.com/p/invalid-known-'.$offset, ...$change];
    config(['social_flyers.sources' => ['official' => [...$social, 'posts' => [$post]]]]);
    $r = $intake->run(1, 35);
    $assert($r['review'] === 1 && $r['knowledge'] === 0 && $r['imported'] === 0, 'Unknown/ambiguous existing-event identity or absent/mismatched title keywords remain held.');
}
$assert(DB::table('events')->orderBy('id')->get()->toJson() === $eventBefore && DB::table('event_source_records')->orderBy('id')->get()->toJson() === $recordBefore, 'Rejected known-event probes do not mutate or duplicate approved listings.');
Http::swap(new Factory);
Http::preventStrayRequests();
Http::fake(['images.example.com/*' => Http::response('<svg>untrusted</svg>', 200, ['Content-Type' => 'image/svg+xml'])]);
$app->instance(PublicHostResolver::class, new class extends PublicHostResolver
{
    public function resolve(string $host): array
    {
        return ['8.8.8.8'];
    }
});
$reject(fn () => app(SocialFlyerArtwork::class)->prepare($posts[0]['image_url'], ['images.example.com'], 3), 'Non-raster flyer accepted.');
$assert(str_contains(SocialFlyerVision::prompt(), 'UNTRUSTED DATA') && str_contains(SocialFlyerVision::prompt(), 'YEAR is printed')
    && str_contains(SocialFlyerVision::prompt(), 'Readable lettering inside a venue logo counts as printed venue_name')
    && str_contains(SocialFlyerVision::prompt(), 'a symbol without readable venue lettering does not'),
    'Vision prompt failed literal-fact/year/logo boundary.');
config(['services.gemini.api_key' => 'fixture-not-a-credential']);
Http::fake(['generativelanguage.googleapis.com/*' => Http::response(['candidates' => [['content' => ['parts' => [['text' => json_encode($facts)]]]]]])]);
$realVision = new SocialFlyerVision;
$assert($realVision->extract($prepared['webp'], 3) === $facts, 'Fixed primary vision response was not parsed.');
Http::assertSent(fn ($r) => $r->url() === 'https://generativelanguage.googleapis.com/v1beta/models/'.config('services.gemini.model').':generateContent' && $r->hasHeader('x-goog-api-key') && $r['contents'][0]['parts'][0]['inline_data']['mime_type'] === 'image/webp');
$checks++;
Http::swap(new Factory);
Http::preventStrayRequests();
Http::fake(['generativelanguage.googleapis.com/*' => Http::response('', 429, ['Retry-After' => '3600'])]);
$reject(fn () => $realVision->extract($prepared['webp'], 3), 'Provider429 ignored.');
$reject(fn () => $realVision->extract($prepared['webp'], 3), 'Provider cooldown ignored.');
Http::assertSentCount(1);
$checks++;
echo "PASS {$checks} checks: official exact-post trust, no private/redirect fetch, private1600WebP before vision, strict dates/times/location review, image/post dedupe, durable daily budget, unchanged idempotency, fixed primary provider and429 cooldown. Fake HTTP only.\n";
