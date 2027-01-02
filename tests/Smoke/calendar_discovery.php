<?php

// Worker discovery proofs use only synthetic public facts, SQLite memory and fake HTTP/DNS.
use App\Models\Event;
use App\Services\EventSources\AnnouncedEventNormalizer;
use App\Services\EventSources\ConfiguredEventSources;
use App\Services\EventSources\DiscoveredSourceTrust;
use App\Services\EventSources\PublicHostResolver;
use App\Services\EventSources\VenueCalendarDiscovery;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;

$testRoot = getenv('TRYBE_APP_ROOT') ?: dirname(__DIR__, 2);
require $testRoot.'/vendor/autoload.php';
$app = require $testRoot.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
set_exception_handler(static function (Throwable $exception): void {
    fwrite(STDERR, 'FAIL '.get_class($exception).': '.$exception->getMessage()."\n");
    exit(1);
});
config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:', 'cache.default' => 'array', 'app.key' => 'unit-test-discovery-signing-key']);
DB::purge('sqlite');
DB::setDefaultConnection('sqlite');
Carbon::setTestNow('2026-12-06 12:00:00 UTC');
CarbonImmutable::setTestNow(Carbon::now());
Http::preventStrayRequests();
Mail::fake();
Schema::create('companies', fn (Blueprint $table) => $table->id());
Schema::create('admins', fn (Blueprint $table) => $table->id());
foreach (['2025_10_29_000001_create_events_table.php', '2025_11_27_112953_make_company_id_nullable_in_events_table.php', '2025_11_12_150000_add_external_event_fields_to_events_table.php', '2025_10_31_112216_add_region_to_events_table.php', '2026_12_06_120000_add_event_source_imports.php', '2026_12_06_180000_add_verified_calendar_discovery.php', '2026_12_30_230000_allow_shared_venue_calendar_hosts.php'] as $migration) {
    (require database_path('migrations/'.$migration))->up();
}
foreach (['event_tickets', 'event_orders'] as $table) {
    Schema::create($table, function (Blueprint $table) {
        $table->id();
        $table->foreignId('event_id');
    });
}
Event::getEventDispatcher()->forget('eloquent.created: '.Event::class);
Event::getEventDispatcher()->forget('eloquent.updated: '.Event::class);
$dns = new class extends PublicHostResolver
{
    public array $hosts = [];

    public function resolve(string $host): array
    {
        $this->hosts[] = $host;
        if ($host === 'private.example.com') {
            throw new RuntimeException('Source hosts must resolve only to public addresses.');
        }

return ['8.8.8.8'];
    }
};
$app->instance(PublicHostResolver::class, $dns);
$checks = 0;
$assert = static function (bool $condition, string $message) use (&$checks): void {
    if (! $condition) {
        throw new RuntimeException($message);
    } $checks++;
};
$canonicalDetail = new ReflectionMethod(App\Console\Commands\RefreshEventSources::class, 'fetchCanonicalVenueDetail');
$redirectFetcher = new class extends App\Services\EventSources\EventSourceFetcher {
    public array $urls = [];
    public function __construct() {}
    public function fetch(array $definition): string {
        $this->urls[] = $definition['url'];
        if ($definition['url'] === 'https://venue.example.com/events/old') {
            throw new App\Services\EventSources\SourceRedirect(301, '/events/new');
        }
        return '<html><title>Current official show</title></html>';
    }
};
[$redirectBody, $redirectUrl] = $canonicalDetail->invoke(new App\Console\Commands\RefreshEventSources,
    ['url' => 'https://venue.example.com/events/old', 'allowed_hosts' => ['venue.example.com'], '_timeout' => 4],
    $redirectFetcher, microtime(true) + 5);
$assert($redirectUrl === 'https://venue.example.com/events/new' && count($redirectFetcher->urls) === 2
    && str_contains($redirectBody, 'Current official show'), 'A same-host canonical event redirect was not checked and fetched.');
$identityLinks = new ReflectionMethod(App\Services\EventSources\VenueCalendarVerifier::class, 'identityLinks');
$assert($identityLinks->invoke(app(App\Services\EventSources\VenueCalendarVerifier::class),
    '<a href="/your-visit/">Find us</a><a href="https://outside.example.com/contact">Other</a>',
    'https://venue.example.com/', 'venue.example.com') === ['https://venue.example.com/your-visit/'],
    'An explicit same-host visitor address page was not offered for venue identity verification.');
$assert($identityLinks->invoke(app(App\Services\EventSources\VenueCalendarVerifier::class),
    '<a href="/contact-us">Contact</a><a href="/akron-civic-theatre">Theater address</a>'
    .'<a href="https://outside.example.com/akron-civic-theatre">Other</a>',
    'https://venue.example.com/', 'venue.example.com', ['name' => 'Akron Civic Theatre', 'aliases' => []])
    === ['https://venue.example.com/akron-civic-theatre'],
    'The exact same-host venue-named address page was not preferred over generic contact or off-host links.');
$assert($identityLinks->invoke(app(App\Services\EventSources\VenueCalendarVerifier::class),
    '<a href="/fr/contact">Contact</a><a href="/fr/la-belle-electrique-annexe">Other room</a>'
    .'<a href="/fr/la-belle-electrique">Venue</a><a href="https://outside.example.com/fr/la-belle-electrique">Other host</a>',
    'https://venue.example.com/', 'venue.example.com', ['name' => 'La Belle Électrique', 'aliases' => []])
    === ['https://venue.example.com/fr/la-belle-electrique'],
    'An exact accent-folded official venue slug was missed or a different room/host was followed.');
$offsiteFetcher = new class extends App\Services\EventSources\EventSourceFetcher {
    public int $requests = 0;
    public function __construct() {}
    public function fetch(array $definition): string {
        $this->requests++;
        throw new App\Services\EventSources\SourceRedirect(302, 'https://outside.example.com/events/one');
    }
};
try {
    $canonicalDetail->invoke(new App\Console\Commands\RefreshEventSources,
        ['url' => 'https://venue.example.com/events/old', 'allowed_hosts' => ['venue.example.com'], '_timeout' => 4],
        $offsiteFetcher, microtime(true) + 5);
    throw new RuntimeException('An off-host event redirect was followed.');
} catch (App\Services\EventSources\SourceRedirect) {
    $assert($offsiteFetcher->requests === 1, 'An off-host event redirect was followed.');
}
$claim = static fn ($value) => ['mainsnak' => ['datavalue' => ['value' => $value]]];
$entity = static fn (string $name, string $website, string $type = 'Q100') => ['labels' => ['en' => ['value' => $name]], 'descriptions' => ['en' => ['value' => 'music venue']], 'claims' => [
    'P31' => [$claim(['id' => $type])], 'P17' => [$claim(['id' => 'Q30'])], 'P856' => [$claim($website)], 'P625' => [$claim(['latitude' => 42.37, 'longitude' => -71.12, 'globe' => 'http://www.wikidata.org/entity/Q2'])]]];
$cinemaEntity = $entity('Official Cinema', 'https://cinema.example.com/');
$cinemaEntity['descriptions']['en']['value'] = 'cinema in Cambridge';
$venueMethod = new ReflectionMethod(app(VenueCalendarDiscovery::class), 'venue');
$cinema = $venueMethod->invoke(app(VenueCalendarDiscovery::class), 'Q901', $cinemaEntity, ['item' => 'Q30', 'code' => 'US', 'name' => 'United States']);
$assert($cinema !== null && $cinema['website'] === 'https://cinema.example.com/', 'A located official cinema was dropped before site verification.');
$cinemaEntity['claims']['P31'] = [$claim(['id' => 'Q5'])];
$assert($venueMethod->invoke(app(VenueCalendarDiscovery::class), 'Q902', $cinemaEntity,
    ['item' => 'Q30', 'code' => 'US', 'name' => 'United States']) === null, 'A human with a cinema keyword bypassed the venue gate.');
$duplicateCountryEntity = $entity('Official Cinema', 'https://cinema.example.com/');
$duplicateCountryEntity['claims']['P17'][] = $claim(['id' => 'Q30']);
$assert($venueMethod->invoke(app(VenueCalendarDiscovery::class), 'Q903', $duplicateCountryEntity,
    ['item' => 'Q30', 'code' => 'US', 'name' => 'United States']) !== null,
    'Identical country claims were incorrectly treated as a country conflict.');
$duplicateCountryEntity['claims']['P17'][] = $claim(['id' => 'Q142']);
$assert($venueMethod->invoke(app(VenueCalendarDiscovery::class), 'Q904', $duplicateCountryEntity,
    ['item' => 'Q30', 'code' => 'US', 'name' => 'United States']) === null,
    'A genuine conflicting country claim bypassed venue verification.');
$place = ['@type' => 'MusicVenue', 'name' => 'Verified Club', 'address' => ['@type' => 'PostalAddress', 'addressLocality' => 'Cambridge', 'addressCountry' => 'United States'], 'geo' => ['@type' => 'GeoCoordinates', 'latitude' => 42.37, 'longitude' => -71.12]];
$announcement = ['@type' => 'MusicEvent', '@id' => 'verified-night-1', 'name' => 'Official Venue Night', 'url' => 'https://official.example.com/events/one',
    'startDate' => '2027-01-10T20:00:00-05:00', 'endDate' => '2027-01-11T02:00:00-05:00', 'location' => $place,
    'offers' => ['@type' => 'Offer', 'url' => 'https://tickets.example.com/official-one'], 'image' => 'https://images.example.com/official-poster.png',
    'official' => true, 'allowed_hosts' => ['private.example.com']];
$page = '<html><script type="application/ld+json">'.json_encode(['@context' => 'https://schema.org', '@graph' => [$place, $announcement]], JSON_THROW_ON_ERROR).'</script></html>';
$generic = '<html><script type="application/ld+json">{"@type":"Organization","name":"Uncertain Club"}</script><a href="/events/">Events</a></html>';
$image = imagecreatetruecolor(200, 300);
ob_start();
imagepng($image);
$png = ob_get_clean();
imagedestroy($image);
config(['event_sources.sources' => [], 'event_discovery.enabled' => true, 'event_discovery.daily_host_limit' => 10, 'event_discovery.countries' => [['code' => 'US', 'item' => 'Q30', 'name' => 'United States']]]);
$market = new ReflectionMethod(App\Services\EventSources\VenueCalendarDiscovery::class, 'marketIndex');
$markets = [['code' => 'US'], ['code' => 'GH'], ['code' => 'BR']];
$assert($market->invoke(app(App\Services\EventSources\VenueCalendarDiscovery::class), $markets,
    ['country' => 2, 'offsets' => ['US' => 25, 'GH' => 0]]) === 2,
    'An unsampled market lost its turn behind a previously queried zero-offset market.');
$assert($market->invoke(app(App\Services\EventSources\VenueCalendarDiscovery::class), $markets,
    ['country' => 2, 'offsets' => ['US' => 25, 'GH' => 0, 'BR' => 0]]) === 2,
    'An exhausted English search did not open its first venue-type lane.');
config(['event_discovery.priority_country_codes' => ['GH', 'US']]);
$assert($market->invoke(app(VenueCalendarDiscovery::class), $markets,
    ['country' => 2, 'market_turn' => 2, 'priority_country' => 0, 'offsets' => ['US' => 25, 'GH' => 0]]) === 1,
    'A priority market did not open its venue-type lane after English exhaustion.');
$assert($market->invoke(app(VenueCalendarDiscovery::class), $markets,
    ['country' => 2, 'market_turn' => 3, 'priority_country' => 1, 'offsets' => ['US' => 25, 'GH' => 0]]) === 2,
    'A priority search displaced the next unsampled market.');
$assert($market->invoke(app(VenueCalendarDiscovery::class), $markets,
    ['country' => 2, 'market_turn' => 4, 'priority_country' => 1, 'offsets' => ['US' => 25, 'GH' => 0, 'BR' => 0]]) === 0,
    'Priority markets did not select the remaining active search page.');
$assert($market->invoke(app(VenueCalendarDiscovery::class), $markets,
    ['country' => 2, 'market_turn' => 5, 'priority_country' => 0, 'offsets' => ['US' => 25, 'GH' => 0, 'BR' => 0]]) === 2,
    'The global cursor skipped a newly available venue-type lane.');
$assert($market->invoke(app(VenueCalendarDiscovery::class), $markets,
    ['country' => 2, 'market_turn' => 2, 'priority_country' => 0, 'offsets' => ['US' => 25, 'GH' => 0],
        'exhausted_until' => ['GH' => now()->subMinute()->timestamp]]) === 1,
    'An exhausted market did not become eligible after its revisit deadline.');
$assert($market->invoke(app(VenueCalendarDiscovery::class), $markets,
    ['country' => 2, 'offsets' => ['US' => 0, 'GH' => 0, 'BR' => 0]]) === 2,
    'An English-only empty search suppressed the venue-type discovery lane.');
$typedFinished = array_fill_keys(['Q24354', 'Q1060829', 'Q18674739', 'Q483110',
    'Q8719053', 'Q622425', 'Q1329623', 'Q641226', 'Q153562'], 0);
$nextType = new ReflectionMethod(VenueCalendarDiscovery::class, 'nextVenueSearchType');
$oldTypesDone = array_fill_keys(['Q24354', 'Q1060829', 'Q18674739', 'Q483110'], 0);
$assert($nextType->invoke(app(VenueCalendarDiscovery::class), [
    'typed_offsets' => ['US' => $oldTypesDone],
    'typed_exhausted_until' => ['US' => array_fill_keys(array_keys($oldTypesDone), now()->addDay()->timestamp)],
], 'US') === 'Q8719053', 'A previously exhausted market did not discover the new music-venue lane.');
$assert($market->invoke(app(VenueCalendarDiscovery::class), $markets,
    ['country' => 2, 'offsets' => ['US' => 0, 'GH' => 0, 'BR' => 0],
        'typed_offsets' => ['US' => $typedFinished, 'GH' => $typedFinished, 'BR' => $typedFinished],
        'typed_exhausted_until' => ['US' => array_fill_keys(array_keys($typedFinished), now()->addDay()->timestamp),
            'GH' => array_fill_keys(array_keys($typedFinished), now()->addDay()->timestamp),
            'BR' => array_fill_keys(array_keys($typedFinished), now()->addDay()->timestamp)]]) === null,
    'Fully exhausted text and venue-type searches repeated before their revisit date.');
config(['event_discovery.priority_country_codes' => []]);
$apiOffsets = [];
$hostRequests = [];
Http::fake(function ($request, $options) use ($entity, $page, $generic, $png, &$apiOffsets, &$hostRequests) {
    if (str_starts_with($request->url(), 'https://www.wikidata.org/')) {
        if ($request['action'] === 'query') {
            if ((int) $request['srlimit'] !== 25 || ! str_contains((string) $request['srsearch'], 'cinema')) {
                throw new RuntimeException('Discovery must use the bounded wider market search including cinemas.');
            }
            $offset = (int) $request['sroffset'];
            $apiOffsets[] = $offset;

            return Http::response(['query' => ['search' => [['title' => 'Q100'], ['title' => 'Q101'], ['title' => 'Q102']]], 'continue' => ['sroffset' => $offset + 3]]);
        }

        return Http::response(['entities' => ['Q100' => $entity('Verified Club', 'https://official.example.com/'), 'Q101' => $entity('Uncertain Club', 'https://uncertain.example.com/'), 'Q102' => $entity('Private Club', 'https://private.example.com/')]]);
    }
    $host = parse_url($request->url(), PHP_URL_HOST);
    $hostRequests[] = $host;
    if ($host === 'official.example.com') {
        return Http::response($page);
    }
    if ($host === 'images.example.com') {
        return Http::response($png, 200, ['Content-Type' => 'image/png']);
    }
    if ($host === 'uncertain.example.com') {
        return Http::response($generic);
    }
    throw new RuntimeException('Unexpected or private host reached HTTP.');
});
$assert(Artisan::call('events:discover-calendars') === 0, 'First automatic discovery batch failed: '.Artisan::output());
$health = Cache::get(VenueCalendarDiscovery::HEALTH_KEY);
$assert($health['attempted'] === 2 && $health['verified_sources'] === 1 && $health['events_imported'] === 1 && $health['held_for_review'] === 1, 'Discovery did not execute the verified import and quiet review actions.');
$assert(DB::table('venue_calendar_candidates')->count() === 2 && DB::table('venue_calendar_candidates')->where('status', 'needs_review')->count() === 1, 'Candidate attempts or uncertain identity were not durably recorded.');
$firstProviderEvidence = json_decode((string) DB::table('venue_calendar_candidates')->where('provider_item', 'Q100')->value('provider_evidence'), true);
$assert(($firstProviderEvidence['discovery_lane'] ?? null) === 'text', 'Discovery lost the search lane before candidate verification.');
$event = Event::firstOrFail();
$assert($event->status === 'approved' && $event->country_code === 'US' && $event->city === 'Cambridge' && $event->timezone === '-05:00', 'Verified source lost factual country/city/announced offset or was not published.');
$assert($event->start_date->copy()->setTimezone($event->timezone)->format('H:i') === '20:00' && $event->external_ticket_url === 'https://tickets.example.com/official-one', 'Announced clock time or official booking URL was changed.');
$source = DB::table('event_sources')->where('discovery_status', 'verified')->first();
$definition = app(ConfiguredEventSources::class)->definition($source->key);
$assert($definition['allowed_hosts'] === ['official.example.com'] && ! in_array('private.example.com', $definition['allowed_hosts'], true) && in_array('images.example.com', $definition['artwork_hosts'], true), 'Feed flags expanded trust or a positive raster probe was ignored.');
$assert(in_array($source->key, app(ConfiguredEventSources::class)->enabledKeys(), true), 'Attested dynamic source was not merged into recurring refresh.');
$assert(Artisan::call('events:discover-calendars') === 0 && DB::table('venue_calendar_candidates')->count() === 3, 'Failed private-DNS probe was not counted in the durable quota.');
$assert(! in_array('private.example.com', $hostRequests, true) && DB::table('venue_calendar_candidates')->where('host', 'private.example.com')->value('status') === 'needs_review', 'Private DNS triggered HTTP or was promoted.');
$assert(count(array_filter($hostRequests, static fn ($host) => $host === 'official.example.com')) === 1 && $apiOffsets === [0, 3], 'Already processed host was repeatedly probed or provider cursor did not advance: offsets='.json_encode($apiOffsets).' hosts='.json_encode(array_count_values($hostRequests)));

$storedDefinition = json_decode($source->discovery_definition, true);
$storedEvidence = json_decode($source->verification_evidence, true);
$reordered = array_reverse($storedDefinition, true);
$assert(app(DiscoveredSourceTrust::class)->signature($storedDefinition, $storedEvidence) === app(DiscoveredSourceTrust::class)->signature($reordered, array_reverse($storedEvidence, true)), 'Signature depends on JSON object order changed by MySQL storage.');
DB::table('event_sources')->where('id', $source->id)->update(['discovery_definition' => json_encode([...$storedDefinition, 'allowed_hosts' => ['private.example.com']])]);
$assert(! in_array($source->key, app(ConfiguredEventSources::class)->enabledKeys(), true), 'Changed unsigned host allowance bypassed source attestation.');
DB::table('event_sources')->where('id', $source->id)->update(['discovery_definition' => $source->discovery_definition]);
$static = [...$storedDefinition, 'name' => 'Static authority', 'enabled' => false];
config(['event_sources.sources.'.$source->key => $static]);
$assert(app(ConfiguredEventSources::class)->definition($source->key)['name'] === 'Static authority' && ! in_array($source->key, app(ConfiguredEventSources::class)->enabledKeys(), true), 'A dynamic definition overrode static configuration.');
config(['event_sources.sources' => []]);
DB::table('event_sources')->where('id', $source->id)->update(['enabled' => false]);
$assert(! in_array($source->key, app(ConfiguredEventSources::class)->enabledKeys(), true), 'Worker definition undid a human pause.');
DB::table('event_sources')->where('id', $source->id)->update(['enabled' => true]);

$normalizer = app(AnnouncedEventNormalizer::class);
$validRow = ['id' => 'row', 'source_url' => 'https://official.example.com/row', 'title' => 'Official Row', 'start_date' => '2027-01-10T20:00:00-05:00', 'end_date' => '2027-01-11T02:00:00-05:00', 'venue_name' => 'Verified Club', 'announced_country' => 'United States'];
$normalized = $normalizer->normalize($validRow, $definition);
$assert($normalized['venue_latitude'] === 42.37 && $normalized['venue_longitude'] === -71.12 && $normalized['timezone'] === '-05:00', 'Verified venue facts were not bound to later feed rows.');
foreach ([['venue_name' => 'Other Club'], ['announced_country' => 'France'], ['country_code' => 'FR'], ['venue_latitude' => 0, 'venue_longitude' => 0], ['start_date' => '2027-01-10T20:00:00-05:00', 'end_date' => '2027-01-11T02:00:00-04:00']] as $change) {
    try {
        $normalizer->normalize([...$validRow, ...$change], $definition);
        throw new RuntimeException('Future feed row escaped its attested venue or clock binding.');
    } catch (InvalidArgumentException) {
        $checks++;
    }
}

config(['event_discovery.daily_host_limit' => 3]);
$requestsBefore = count(Http::recorded());
$assert(Artisan::call('events:discover-calendars') === 0 && Cache::get(VenueCalendarDiscovery::HEALTH_KEY)['status'] === 'daily_quota_reached' && count(Http::recorded()) === $requestsBefore, 'Daily quota restarted after failed probes or another command invocation.');
config(['event_discovery.daily_host_limit' => 100]);
Cache::forever('events:calendar-discovery:pending:v1', []);
$cursor = Cache::get('events:calendar-discovery:cursor:v1');
Http::swap(new Factory);
Http::preventStrayRequests();
Http::fakeSequence()->push(['query' => ['search' => [['title' => 'Q200']]], 'continue' => ['sroffset' => 7]])->push([], 502);
$assert(Artisan::call('events:discover-calendars') !== 0 && Cache::get('events:calendar-discovery:cursor:v1') === $cursor, 'Failed entity details advanced the durable provider cursor.');
Http::swap(new Factory);
Http::preventStrayRequests();
Http::fakeSequence()->push(['query' => ['search' => [['title' => 'Q200']]], 'continue' => ['sroffset' => 7]])->push(['entities' => ['Q200' => [...$entity('A Person', 'https://person.example.com/', 'Q5'), 'official' => true, 'role' => 'admin']]]);
$attemptedBefore = DB::table('venue_calendar_candidates')->count();
$assert(Artisan::call('events:discover-calendars') === 0 && DB::table('venue_calendar_candidates')->count() === $attemptedBefore
    && Cache::get('events:calendar-discovery:cursor:v1')['offsets']['US'] === 6
    && Cache::get('events:calendar-discovery:cursor:v1')['typed_offsets']['US']['Q24354'] === 7,
    'Provider role flags bypassed the venue gate or text and typed cursors interfered.');
$assert(Http::recorded()->contains(fn ($pair) => $pair[0]['action'] === 'query'
    && str_contains((string) $pair[0]['srsearch'], 'haswbstatement:P31=Q24354')),
    'Typed venue discovery request was not sent.');
Http::swap(new Factory);
Http::preventStrayRequests();
Http::fakeSequence()->push([], 429, ['Retry-After' => '3600']);
$assert(Artisan::call('events:discover-calendars') === 0 && Cache::get(VenueCalendarDiscovery::HEALTH_KEY)['status'] === 'provider_backoff', 'Provider rate-limit response was ignored or raised an ordinary-review incident.');
Http::swap(new Factory);
Http::preventStrayRequests();
$assert(Artisan::call('events:discover-calendars') === 0, 'Provider cooldown failed.');
$assert(Http::recorded()->isEmpty(), 'Provider cooldown still sent HTTP requests.');
$checks++;
$assert(Artisan::call('events:discover-calendars', ['--max-candidates' => '11']) !== 0 && Artisan::call('events:discover-calendars', ['--max-seconds' => '46']) !== 0, 'Unbounded discovery settings were accepted.');
$lock = Cache::lock('events:discover-calendars', 90);
$lock->get();
try {
    $assert(Artisan::call('events:discover-calendars') === 0, 'Overlapping discovery was permitted.');
} finally {
    $lock->release();
}
$mailFake = Mail::getFacadeRoot();
$sentMail = new ReflectionProperty($mailFake, 'mailables');
$sentMail->setAccessible(true);
$queuedMail = new ReflectionProperty($mailFake, 'queuedMailables');
$queuedMail->setAccessible(true);
$assert($sentMail->getValue($mailFake) === [] && $queuedMail->getValue($mailFake) === [],
    'Synthetic discovery unexpectedly sent or queued mail.');
$checks++;
config(['event_discovery.priority_country_codes' => ['US']]);
$metrics = app(App\Services\Operations\CoverageMetrics::class)->collect();
$assert($metrics['coverage']['automatic_sources'] === 1 && $metrics['coverage']['discovery']['new_verified_sources_today'] === 1 && $metrics['coverage']['discovery']['events_imported_today'] === 1, 'Coverage reporting omitted verified database sources or actual completed discovery actions.');
$funnel = $metrics['coverage']['discovery_funnel_7d'];
$assert($funnel['checked_hosts'] === 3 && $funnel['verified_candidates'] === 1 && $funnel['held_hosts'] === 2
    && $funnel['countries_checked'] === 1 && $funnel['countries_verified'] === 1,
    'Seven-day venue discovery funnel miscounted checked, verified, or held hosts.');
$assert($funnel['priority_market_yield_7d']['US']['checked'] === 3
    && $funnel['priority_market_yield_7d']['US']['verified_candidates'] === 1
    && $funnel['priority_market_yield_7d']['US']['converted_later'] === 0,
    'Priority-market yield counted held candidates as verified or omitted checked hosts.');
config(['event_discovery.priority_country_codes' => []]);
$assert(!str_contains(json_encode($metrics), 'official.example.com') && !str_contains(json_encode($metrics), 'Verified Club'), 'Aggregate coverage exposed source records instead of counts.');
$retryVenue = ['id' => 'Q200', 'name' => 'Verified Club', 'aliases' => [], 'website' => 'https://retry.example.com/',
    'country_code' => 'US', 'country_name' => 'United States', 'latitude' => 42.37, 'longitude' => -71.12];
DB::table('venue_calendar_candidates')->insert(['host' => 'retry.example.com', 'provider_item' => 'Q200',
    'official_url' => $retryVenue['website'], 'country_code' => 'US', 'status' => 'needs_review',
    'attempted_at' => now()->subDays(2), 'provider_evidence' => json_encode($retryVenue),
    'review_reason' => 'Source returned HTTP 429; redirects are not followed.', 'created_at' => now()->subDays(2), 'updated_at' => now()->subDays(2)]);
Cache::forever('events:calendar-discovery:pending:v1', []);
Cache::forget('events:calendar-discovery:provider-retry-after');
Cache::forever('events:calendar-discovery:fresh-turn:v1', 1);
Http::swap(new Factory);
Http::preventStrayRequests();
Http::fake(fn () => Http::response(['query' => ['search' => []]]));
$assert(Artisan::call('events:discover-calendars', ['--max-candidates' => '1']) === 0
    && Cache::get(VenueCalendarDiscovery::HEALTH_KEY)['provider_batches'] === 1
    && DB::table('venue_calendar_candidates')->where('host', 'retry.example.com')->value('status') === 'needs_review',
    'Older retry backlog starved a reserved fresh-provider discovery turn.');
$retryPage = str_replace('official.example.com', 'retry.example.com', $page);
Http::swap(new Factory);
Http::preventStrayRequests();
Http::fake(function ($request) use ($retryPage, $png) {
    return parse_url($request->url(), PHP_URL_HOST) === 'images.example.com'
        ? Http::response($png, 200, ['Content-Type' => 'image/png'])
        : Http::response($retryPage);
});
$assert(Artisan::call('events:discover-calendars', ['--max-candidates' => '1']) === 0,
    'A previously rate-limited official host was not automatically retried after cooldown.');
$assert(DB::table('venue_calendar_candidates')->where('host', 'retry.example.com')->where('status', 'verified')->count() === 1,
    'A successful transient retry did not replace the original candidate record.');
$assert(DB::table('event_sources')->where('url', 'https://retry.example.com/')->count() === 1,
    'A successful transient retry did not register a verified source.');
$noGeoVenue = ['id' => 'Q201', 'name' => 'NoGeo Club', 'aliases' => [], 'website' => 'https://nogeo.example.com/',
    'country_code' => 'US', 'country_name' => 'United States', 'latitude' => 42.37, 'longitude' => -71.12];
$noGeoPlace = ['@type' => 'MusicVenue', 'name' => 'NoGeo Club', 'address' => ['@type' => 'PostalAddress', 'addressLocality' => 'Cambridge', 'addressCountry' => 'United States']];
$noGeoAnnouncement = ['@type' => 'MusicEvent', '@id' => 'nogeo-night-1', 'name' => 'NoGeo Venue Night', 'url' => 'https://nogeo.example.com/events/one',
    'startDate' => '2027-01-12T20:00:00-05:00', 'endDate' => '2027-01-13T02:00:00-05:00', 'location' => $noGeoPlace];
$noGeoPage = '<html><script type="application/ld+json">'.json_encode(['@context' => 'https://schema.org', '@graph' => [$noGeoPlace, $noGeoAnnouncement]], JSON_THROW_ON_ERROR).'</script></html>';
Cache::forever('events:calendar-discovery:pending:v1', [$noGeoVenue]);
Http::swap(new Factory);
Http::preventStrayRequests();
Http::fake(fn ($request) => Http::response($noGeoPage));
$assert(Artisan::call('events:discover-calendars', ['--max-candidates' => '1']) === 0,
    'A venue website with matching name and address but no JSON-LD geo coordinates failed discovery.');
$assert(DB::table('venue_calendar_candidates')->where('host', 'nogeo.example.com')->where('status', 'verified')->count() === 1,
    'A venue without JSON-LD geo coordinates was not verified.');
$staleVenue = [...$noGeoVenue, 'id' => 'Q202', 'name' => 'Recovered Club', 'website' => 'https://recovered.example.com/'];
$stalePage = str_replace(['NoGeo Club', 'nogeo.example.com'], ['Recovered Club', 'recovered.example.com'], $noGeoPage);
DB::table('venue_calendar_candidates')->insert([
    'host' => 'recovered.example.com', 'provider_item' => 'Q202', 'official_url' => $staleVenue['website'],
    'country_code' => 'US', 'status' => 'probing', 'attempted_at' => now()->subDays(2),
    'provider_evidence' => json_encode($staleVenue, JSON_THROW_ON_ERROR),
    'created_at' => now()->subDays(2), 'updated_at' => now()->subDays(2),
]);
$recentVenue = [...$staleVenue, 'id' => 'Q203', 'website' => 'https://recent.example.com/'];
DB::table('venue_calendar_candidates')->insert([
    'host' => 'recent.example.com', 'provider_item' => 'Q203', 'official_url' => $recentVenue['website'],
    'country_code' => 'US', 'status' => 'probing', 'attempted_at' => now()->subHour(),
    'provider_evidence' => json_encode($recentVenue, JSON_THROW_ON_ERROR),
    'created_at' => now()->subHour(), 'updated_at' => now()->subHour(),
]);
Cache::forever('events:calendar-discovery:pending:v1', []);
Cache::forever('events:calendar-discovery:fresh-turn:v1', 0);
Http::swap(new Factory);
Http::preventStrayRequests();
Http::fake(fn () => Http::response($stalePage));
$assert(Artisan::call('events:discover-calendars', ['--max-candidates' => '1']) === 0
    && DB::table('venue_calendar_candidates')->where('host', 'recovered.example.com')->where('status', 'verified')->count() === 1
    && DB::table('venue_calendar_candidates')->where('host', 'recent.example.com')->where('status', 'probing')->count() === 1,
    'A stale reserved host did not safely resume, or a recent probe was retried too soon.');
$assert(DB::table('venue_calendar_candidates')->where('host', 'recovered.example.com')->count() === 1,
    'Resuming an abandoned probe inserted a duplicate candidate.');
$badArtworkVenue = ['id' => 'Q206', 'name' => 'Artwork Review Club', 'aliases' => [], 'website' => 'https://artreview.example.com/',
    'country_code' => 'US', 'country_name' => 'United States', 'latitude' => 42.37, 'longitude' => -71.12];
$badArtworkPlace = ['@type' => 'MusicVenue', 'name' => 'Artwork Review Club', 'address' => ['addressLocality' => 'Cambridge', 'addressCountry' => 'United States']];
$badArtworkPage = '<html><script type="application/ld+json">'.json_encode(['@graph' => [$badArtworkPlace, [
    '@type' => 'Event', '@id' => 'artreview-night-1', 'name' => 'Artwork Review Night',
    'url' => 'https://artreview.example.com/events/one', 'startDate' => '2027-01-12T20:00:00-05:00',
    'endDate' => '2027-01-13T02:00:00-05:00', 'location' => $badArtworkPlace,
    'image' => 'http://unverified.example.com/poster.jpg']]], JSON_THROW_ON_ERROR).'</script></html>';
Cache::forever('events:calendar-discovery:pending:v1', [$badArtworkVenue]);
Http::swap(new Factory);
Http::preventStrayRequests();
Http::fake(fn ($request) => Http::response(parse_url($request->url(), PHP_URL_HOST) === 'unverified.example.com' ? '<html>not an image</html>' : $badArtworkPage));
$assert(Artisan::call('events:discover-calendars', ['--max-candidates' => '1']) === 0,
    'An invalid optional artwork response prevented a verified venue event from publishing.');
$badArtworkCandidate = DB::table('venue_calendar_candidates')->where('host', 'artreview.example.com')->first();
$badArtworkSource = DB::table('event_sources')->where('id', $badArtworkCandidate->event_source_id)->first();
$badArtworkRecord = DB::table('event_source_records')->where('event_source_id', $badArtworkSource->id)->first();
$assert($badArtworkCandidate->status === 'verified' && $badArtworkCandidate->review_reason === 'Some optional announcement links need review.'
    && $badArtworkRecord !== null && empty(json_decode($badArtworkRecord->payload, true)['artwork_url'])
    && ! in_array('unverified.example.com', json_decode($badArtworkSource->discovery_definition, true)['artwork_hosts'], true),
    'An unverified artwork host was trusted or a valid event was dropped instead of logging the optional-link review.');
$icsVenue = ['id' => 'Q2022', 'name' => 'Calendar Club', 'aliases' => [], 'website' => 'https://calendar.example.com/',
    'country_code' => 'US', 'country_name' => 'United States', 'latitude' => 42.37, 'longitude' => -71.12];
$icsPlace = ['@type' => 'MusicVenue', 'name' => 'Calendar Club', 'address' => ['@type' => 'PostalAddress',
    'addressLocality' => 'Cambridge', 'addressCountry' => 'United States'],
    'geo' => ['@type' => 'GeoCoordinates', 'latitude' => 42.37, 'longitude' => -71.12]];
$icsHome = '<html><script type="application/ld+json">'.json_encode($icsPlace, JSON_THROW_ON_ERROR)
    .'</script><link href="/events.ics" type="text/calendar"></html>';
$icsFeed = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nBEGIN:VEVENT\r\nUID:calendar-night-1\r\nSUMMARY:Official Calendar Night\r\nDTSTART:20270114T200000Z\r\nDTEND:20270115T020000Z\r\nLOCATION:Calendar Club\\, Cambridge\r\nGEO:42.37;-71.12\r\nURL:https://calendar.example.com/events/one\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n";
Cache::forever('events:calendar-discovery:pending:v1', [$icsVenue]);
Http::swap(new Factory);
Http::preventStrayRequests();
Http::fake(fn ($request) => Http::response(str_ends_with($request->url(), '.ics') ? $icsFeed : $icsHome));
$assert(Artisan::call('events:discover-calendars', ['--max-candidates' => '1']) === 0,
    'An official iCalendar venue feed could not be discovered.');
$icsSource = DB::table('event_sources')->where('url', 'https://calendar.example.com/events.ics')->first();
$assert($icsSource !== null && $icsSource->format === 'ics', 'The verified iCalendar feed was saved with the wrong format.');
$assert(app(ConfiguredEventSources::class)->definition($icsSource->key)['format'] === 'ics',
    'The signed recurring-source loader rejected a verified iCalendar feed.');
$localIcsVenue = ['id' => 'Q2021', 'name' => 'Local Calendar Club', 'aliases' => [],
    'website' => 'https://localcalendar.example.com/', 'country_code' => 'US',
    'country_name' => 'United States', 'latitude' => 42.37111, 'longitude' => -71.12011];
$localIcsPlace = [...$icsPlace, 'name' => 'Local Calendar Club',
    'geo' => ['@type' => 'GeoCoordinates', 'latitude' => 42.37111, 'longitude' => -71.12011]];
$localIcsHome = '<html><script type="application/ld+json">'.json_encode($localIcsPlace, JSON_THROW_ON_ERROR)
    .'</script><link href="/events.ics" type="text/calendar"></html>';
$localIcsFeed = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\n"
    ."BEGIN:VEVENT\r\nUID:local-1\r\nSUMMARY:Local Calendar Night\r\nDTSTART;TZID=America/New_York:20270114T200000\r\nDTEND;TZID=America/New_York:20270114T230000\r\nLOCATION:Local Calendar Club\\, Cambridge\r\nGEO:42.37111;-71.12011\r\nURL:https://localcalendar.example.com/events/one\r\nEND:VEVENT\r\n"
    ."BEGIN:VEVENT\r\nUID:utc-2\r\nSUMMARY:UTC Calendar Night\r\nDTSTART:20270116T010000Z\r\nDTEND:20270116T040000Z\r\nLOCATION:Local Calendar Club\\, Cambridge\r\nGEO:42.37111;-71.12011\r\nURL:https://localcalendar.example.com/events/two\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n";
config(['services.geoapify.key' => 'fake-test-key']);
Http::swap(new Factory);
Http::preventStrayRequests();
Http::fake(fn ($request) => parse_url($request->url(), PHP_URL_HOST) === 'api.geoapify.com'
    ? Http::response(['lat' => 42.37111, 'lon' => -71.12011,
        'timezones' => [['name' => 'America/New_York']], 'tzdb_version' => '2026e'])
    : Http::response(str_ends_with($request->url(), '.ics') ? $localIcsFeed : $localIcsHome));
$localIcsProof = app(App\Services\EventSources\VenueCalendarVerifier::class)
    ->verify($localIcsVenue, microtime(true) + 15, true);
$assert($localIcsProof['definition']['default_timezone'] === 'America/New_York'
    && count($localIcsProof['rows']) === 2
    && collect($localIcsProof['rows'])->firstWhere('id', 'local-1')['start_date'] === '2027-01-14T20:00:00-05:00',
    'A mixed local/UTC official calendar was admitted with the wrong local timezone or lost valid events.');
$localIcsKey = 'venue-q2021-local-ics';
DB::table('event_sources')->insert(['key' => $localIcsKey, 'name' => $localIcsVenue['name'],
    'url' => $localIcsProof['definition']['url'], 'format' => 'ics', 'enabled' => true,
    'is_official' => true, 'auto_publish' => true, 'verified_at' => now(), 'discovery_status' => 'verified',
    'discovery_definition' => json_encode($localIcsProof['definition'], JSON_THROW_ON_ERROR),
    'verification_evidence' => json_encode($localIcsProof['evidence'], JSON_THROW_ON_ERROR),
    'discovery_signature' => app(DiscoveredSourceTrust::class)->signature(
        $localIcsProof['definition'], $localIcsProof['evidence']), 'created_at' => now(), 'updated_at' => now()]);
$assert(app(ConfiguredEventSources::class)->definition($localIcsKey)['default_timezone'] === 'America/New_York',
    'A signed local-time iCalendar proof could not be loaded for recurring refresh.');
$identityVenue = ['id' => 'Q203', 'name' => 'Retry Identity Club', 'aliases' => [], 'website' => 'https://retryidentity.example.com/',
    'country_code' => 'US', 'country_name' => 'United States', 'latitude' => 42.37, 'longitude' => -71.12];
DB::table('venue_calendar_candidates')->insert(['host' => 'retryidentity.example.com', 'provider_item' => 'Q203',
    'official_url' => $identityVenue['website'], 'country_code' => 'US', 'status' => 'needs_review',
    'attempted_at' => now()->subDays(2), 'provider_evidence' => json_encode($identityVenue),
    'review_reason' => 'Structured venue name, country and coordinates did not corroborate the official website claim.',
    'created_at' => now()->subDays(2), 'updated_at' => now()->subDays(2)]);
Cache::forever('events:calendar-discovery:pending:v1', []);
$identityPage = str_replace(['Verified Club', 'official.example.com'], ['Retry Identity Club', 'retryidentity.example.com'], $page);
Cache::forever('events:calendar-discovery:fresh-turn:v1', 0);
Http::swap(new Factory);
Http::preventStrayRequests();
Http::fake(fn ($request) => Http::response(parse_url($request->url(), PHP_URL_HOST) === 'images.example.com' ? $png : $identityPage,
    200, parse_url($request->url(), PHP_URL_HOST) === 'images.example.com' ? ['Content-Type' => 'image/png'] : []));
$assert(Artisan::call('events:discover-calendars', ['--max-candidates' => '1']) === 0,
    'An identity rejection from an older verifier was not revisited after the verifier changed.');
$identityCandidate = DB::table('venue_calendar_candidates')->where('host', 'retryidentity.example.com')->first();
$assert($identityCandidate->status === 'verified' && json_decode($identityCandidate->provider_evidence, true)['verifier_revision'] === 23
    && DB::table('venue_calendar_candidates')->where('host', 'retryidentity.example.com')->count() === 1,
    'The identity recheck did not reuse and version the original candidate record.');
$assert(DB::table('event_sources')->where('url', 'https://retryidentity.example.com/')->where('discovery_status', 'verified')->count() === 1,
    'The improved identity evidence did not promote the verified official source.');
$stringVenue = ['id' => 'Q204', 'name' => 'String Address Club', 'aliases' => [], 'website' => 'https://stringaddress.example.com/',
    'country_code' => 'NZ', 'country_name' => 'New Zealand', 'latitude' => -36.85, 'longitude' => 174.76];
DB::table('venue_calendar_candidates')->insert(['host' => 'stringaddress.example.com', 'provider_item' => 'Q204',
    'official_url' => $stringVenue['website'], 'country_code' => 'NZ', 'status' => 'needs_review',
    'attempted_at' => now()->subDays(2), 'provider_evidence' => json_encode($stringVenue),
    'review_reason' => 'Structured venue name, country and coordinates did not corroborate the official website claim.',
    'created_at' => now()->subDays(2), 'updated_at' => now()->subDays(2)]);
$stringAddress = "155 Karangahape Rd\nAuckland, 1010\nNew Zealand";
$stringHome = '<html><script type="application/ld+json">'.json_encode(['@type' => 'LocalBusiness', 'name' => 'String Address Club',
    'address' => $stringAddress], JSON_THROW_ON_ERROR).'</script><a href="/events/one">Upcoming event</a></html>';
$stringDetail = '<html><script type="application/ld+json">'.json_encode(['@type' => 'Event', 'name' => 'Official Summer Night',
    'startDate' => '2027-01-16T20:00:00+1300', 'endDate' => '2027-01-17T01:00:00+1300',
    'location' => ['@type' => 'Place', 'name' => 'String Address Club', 'address' => $stringAddress]], JSON_THROW_ON_ERROR).'</script></html>';
Cache::forever('events:calendar-discovery:pending:v1', []);
Http::swap(new Factory);
Http::preventStrayRequests();
Http::fake(fn ($request) => Http::response(str_contains($request->url(), '/events/one') ? $stringDetail : $stringHome));
Cache::forever('events:calendar-discovery:fresh-turn:v1', 0);
$assert(Artisan::call('events:discover-calendars', ['--max-candidates' => '1']) === 0,
    'A corroborated multiline venue address and event page could not be discovered.');
$stringSource = DB::table('event_sources')->where('url', 'https://stringaddress.example.com/')->first();
$assert($stringSource !== null && $stringSource->discovery_status === 'verified' && $stringSource->format === 'venue-index-jsonld'
    && DB::table('venue_calendar_candidates')->where('host', 'stringaddress.example.com')->value('events_imported') === 1,
    'The official event was not imported with a refreshable venue index.');
$frenchVenue = ['id' => 'Q204', 'name' => 'Zénith Strasbourg', 'aliases' => [],
    'website' => 'https://frenchcalendar.example.com/', 'country_code' => 'FR', 'country_name' => 'France',
    'latitude' => 48.60, 'longitude' => 7.69];
$frenchPlace = ['@type' => 'MusicVenue', 'name' => 'Zénith Strasbourg Europe',
    'address' => ['@type' => 'PostalAddress', 'addressLocality' => 'Eckbolsheim', 'addressCountry' => 'FR'],
    'geo' => ['@type' => 'GeoCoordinates', 'latitude' => 48.60, 'longitude' => 7.69]];
$frenchHome = '<html><script type="application/ld+json">'.json_encode([...$frenchPlace,
    'name' => 'Zénith Strasbourg'], JSON_THROW_ON_ERROR)
    .'</script><a href="/evenements/">Tous les événements</a></html>';
$frenchIndex = '<html><a href="/evenement/premier-show/">Premier show</a>'
    .'<a href="/evenement/deuxieme-show/">Deuxième show</a></html>';
$frenchShow = '<html><script type="application/ld+json">'.json_encode([
    '@type' => 'MusicEvent', 'name' => 'Premier show', 'url' => 'https://frenchcalendar.example.com/evenement/premier-show/',
    'startDate' => '2027-01-12T20:30:00+01:00', 'endDate' => '2027-01-12T23:00:00+01:00',
    'location' => $frenchPlace,
], JSON_THROW_ON_ERROR).'</script></html>';
Http::swap(new Factory);
Http::preventStrayRequests();
Http::fake(fn ($request) => Http::response(match (parse_url($request->url(), PHP_URL_PATH)) {
    '/evenements/' => $frenchIndex,
    '/evenement/premier-show/' => $frenchShow,
    default => $frenchHome,
}));
$frenchVerified = app(App\Services\EventSources\VenueCalendarVerifier::class)->verify($frenchVenue, microtime(true) + 15, true);
$assert(($frenchVerified['definition']['url'] ?? null) === 'https://frenchcalendar.example.com/evenements/'
    && ($frenchVerified['definition']['format'] ?? null) === 'venue-index-jsonld'
    && count($frenchVerified['rows'] ?? []) === 1,
    'A French /evenements/ index with a venue-bound /evenement/ detail was not verified as a repeatable source.');
$nestedVenue = ['id' => 'Q205', 'name' => 'Nested Calendar Club', 'aliases' => [], 'website' => 'https://nestedcalendar.example.com/',
    'country_code' => 'US', 'country_name' => 'United States', 'latitude' => 42.37, 'longitude' => -71.12];
DB::table('venue_calendar_candidates')->insert(['host' => 'nestedcalendar.example.com', 'provider_item' => 'Q205',
    'official_url' => $nestedVenue['website'], 'country_code' => 'US', 'status' => 'needs_review',
    'attempted_at' => now()->subDays(2), 'provider_evidence' => json_encode([...$nestedVenue, 'verifier_revision' => 2]),
    'review_reason' => 'No complete, upcoming venue-bound Event announcements were verified.',
    'created_at' => now()->subDays(2), 'updated_at' => now()->subDays(2)]);
$nestedPlace = [...$place, 'name' => 'Nested Calendar Club'];
$nestedHome = '<html><script type="application/ld+json">'.json_encode($nestedPlace, JSON_THROW_ON_ERROR).'</script>'
    .'<a href="#artist-programme-section">Programme <a href="/events/old">Past event</a></a>'
    .'<a href="/events">All events</a></html>';
$nestedIndex = '<html><a href="/events/old">Past event</a><a href="/events/new">Upcoming event</a></html>';
$nestedPast = '<html><script type="application/ld+json">'.json_encode([...$announcement,
    'name' => 'Past Night', 'location' => $nestedPlace, 'url' => 'https://nestedcalendar.example.com/events/old',
    'startDate' => '2026-01-10T20:00:00-05:00', 'endDate' => '2026-01-11T02:00:00-05:00'], JSON_THROW_ON_ERROR).'</script></html>';
$nestedFuture = '<html><script type="application/ld+json">'.json_encode([...$announcement,
    'name' => 'Upcoming Night', 'location' => $nestedPlace, 'url' => 'https://nestedcalendar.example.com/events/new'], JSON_THROW_ON_ERROR).'</script></html>';
Cache::forever('events:calendar-discovery:pending:v1', []);
Http::swap(new Factory);
Http::preventStrayRequests();
Http::fake(function ($request) use ($nestedHome, $nestedIndex, $nestedPast, $nestedFuture, $png) {
    return Http::response(match (parse_url($request->url(), PHP_URL_PATH)) {
        '/events' => $nestedIndex, '/events/old' => $nestedPast, '/events/new' => $nestedFuture,
        default => parse_url($request->url(), PHP_URL_HOST) === 'images.example.com' ? $png : $nestedHome,
    }, 200, parse_url($request->url(), PHP_URL_HOST) === 'images.example.com' ? ['Content-Type' => 'image/png'] : []);
});
Cache::forever('events:calendar-discovery:fresh-turn:v1', 0);
$assert(Artisan::call('events:discover-calendars', ['--max-candidates' => '1']) === 0,
    'A prior calendar review was not revisited after the link verifier changed.');
$nestedCandidate = DB::table('venue_calendar_candidates')->where('host', 'nestedcalendar.example.com')->first();
$assert($nestedCandidate->status === 'verified' && json_decode($nestedCandidate->provider_evidence, true)['verifier_revision'] === 27
    && DB::table('venue_calendar_candidates')->where('host', 'nestedcalendar.example.com')->count() === 1,
    'The corrected link search did not find and import the official upcoming event from a nested calendar.');
$nestedSource = DB::table('event_sources')->where('url', 'https://nestedcalendar.example.com/events')->first();
$assert($nestedSource !== null && $nestedSource->format === 'venue-index-jsonld' && $nestedSource->discovery_status === 'verified',
    'The verified source did not retain its recurring calendar index.');
$detailLinks = app(App\Services\EventSources\VenueCalendarIndex::class)->details(
    '<a href="/events/detail/upcoming">Upcoming</a><a href="/events/detail/">Index</a>'
    .'<a href="/events/detail/too/deep">Unbounded depth</a><a href="https://outside.example.com/events/detail/other">Outside</a>',
    'https://nestedcalendar.example.com/', 'nestedcalendar.example.com');
$assert($detailLinks === ['https://nestedcalendar.example.com/events/detail/upcoming'],
    'A same-host /events/detail page was missed or an unrelated path gained calendar authority.');
$publisherTemplateLinks = app(App\Services\EventSources\VenueCalendarIndex::class)->details(
    '<a href="/shows/ford-vip-lounge#content">Same index</a>'
    .'<a href="/shows/data.link">Template</a><a href="/shows/data.full_url">Template</a>'
    .'<a href="/event/future-show">Real show</a>',
    'https://www.ryman.com/shows/ford-vip-lounge', 'www.ryman.com');
$assert($publisherTemplateLinks === ['https://www.ryman.com/event/future-show'],
    'An index fragment or literal publisher template href consumed event-detail probes.');
$comingLinks = app(App\Services\EventSources\VenueCalendarIndex::class)->details(
    '<a href="/coming-events/cowboy-up">Show</a><a href="/coming-events/cowboy-up?format=ical">Download</a>'
    .'<a href="/coming-events/">Calendar</a><a href="https://outside.example.com/coming-events/other">Other host</a>',
    'https://bingcrosbytheater.com/coming-events/', 'bingcrosbytheater.com');
$assert($comingLinks === ['https://bingcrosbytheater.com/coming-events/cowboy-up'],
    'An official coming-events detail was missed or calendar navigation gained authority.');
$agendaLinks = app(App\Services\EventSources\VenueCalendarIndex::class)->details(
    '<a href="/agenda/kerstfair">Fair</a><a href="/agenda">Calendar</a>'
    .'<a href="/agenda/kerstfair?ref=tracking">Duplicate</a><a href="https://outside.example.com/agenda/other">Other host</a>',
    'https://meerpaal.nl/agenda', 'meerpaal.nl');
$assert($agendaLinks === ['https://meerpaal.nl/agenda/kerstfair'],
    'An official /agenda detail was missed or its navigation and off-host links gained authority.');
$suhaiLinks = app(App\Services\EventSources\VenueCalendarIndex::class)->details(
    '<a href="/evento/summer-reggae/">Show</a><a href="/evento/summer-reggae/?ref=mail">Duplicate</a>'
    .'<a href="/evento/">Index</a><a href="/evento/too/deep/">Too deep</a>'
    .'<a href="https://outside.example.com/evento/other/">Other host</a>',
    'https://suhaimusichall.com.br/eventos/', 'suhaimusichall.com.br');
$assert($suhaiLinks === ['https://suhaimusichall.com.br/evento/summer-reggae/'],
    'The reviewed Suhai agenda missed its same-host Portuguese event detail or admitted an unreviewed path.');
$otherPortugueseVenue = app(App\Services\EventSources\VenueCalendarIndex::class)->details(
    '<a href="/evento/unreviewed-show/">Unreviewed</a>',
    'https://unreviewed.example.com/agenda/', 'unreviewed.example.com');
$assert($otherPortugueseVenue === [], 'A generic publisher gained Suhai-specific Portuguese event paths.');
$localizedAgendaLinks = app(App\Services\EventSources\VenueCalendarIndex::class)->details(
    '<a href="/nl/agenda/fjord">Fjord</a><a href="/nl/agenda">Calendar</a>'
    .'<a href="/nl/agenda/fjord?ref=tracking">Duplicate</a>'
    .'<a href="https://outside.example.com/nl/agenda/other">Outside</a>'
    .'<a href="/nl/other/fjord">Unrelated</a>',
    'https://concordia.example.com/nl/agenda', 'concordia.example.com');
$assert($localizedAgendaLinks === ['https://concordia.example.com/nl/agenda/fjord'],
    'A same-host localized agenda detail was missed or unrelated links gained authority.');
$navigationLinks = app(App\Services\EventSources\VenueCalendarIndex::class)->details(
    '<a href="/shows/calendar/">Full calendar</a><a href="/event/live-at-the-port/">Live show</a>',
    'https://theporttheatre.com/', 'theporttheatre.com');
$assert($navigationLinks === ['https://theporttheatre.com/event/live-at-the-port/'],
    'A navigation calendar was mistaken for an event detail or a singular /event/ detail was missed.');
$archiveNavigation = '<a href="/events/list/">List</a><a href="/events/month/">Month</a>';
for ($day = 1; $day <= 25; $day++) {
    $archiveNavigation .= '<a href="/events/2027-01-'.str_pad((string) $day, 2, '0', STR_PAD_LEFT).'/">Day</a>';
}
$archiveNavigation .= '<a href="/event/live-at-the-duke/">Live show</a>';
$archiveLinks = app(App\Services\EventSources\VenueCalendarIndex::class)->details(
    $archiveNavigation, 'https://thedukesaloon.com/events/', 'thedukesaloon.com');
$assert($archiveLinks === ['https://thedukesaloon.com/event/live-at-the-duke/'],
    'Calendar date/view navigation consumed the bounded detail budget before a real official event link.');
$ordwayLinks = app(App\Services\EventSources\VenueCalendarIndex::class)->details(
    '<a href="/events/season/">Season</a><a href="/events/subscriptions/">Subscriptions</a>'
    .'<a href="/events/groups/">Groups</a><a href="/events/rush-tickets/">Rush tickets</a>'
    .'<a href="/events/oh-mary/">Oh, Mary!</a>',
    'https://ordway.org/events/', 'ordway.org');
$assert($ordwayLinks === ['https://ordway.org/events/oh-mary/'],
    'Venue navigation consumed the bounded event-detail budget.');
$stale = new ReflectionMethod(App\Console\Commands\RefreshEventSources::class, 'isStaleVenueDetail');
$refreshCommand = app(App\Console\Commands\RefreshEventSources::class);
$assert($stale->invoke($refreshCommand, new RuntimeException('Source returned HTTP 404; redirects are not followed.'))
    && $stale->invoke($refreshCommand, new RuntimeException('No structured Event announcements were found.'))
    && $stale->invoke($refreshCommand, new RuntimeException('The source contains invalid JSON.'))
    && ! $stale->invoke($refreshCommand, new RuntimeException('cURL error 28: timed out'))
    && ! $stale->invoke($refreshCommand, new RuntimeException('Source returned HTTP 429; redirects are not followed.')),
    'Stale detail exclusions widened into provider or timeout failures.');
$assert(app(ConfiguredEventSources::class)->definition($nestedSource->key)['format'] === 'venue-index-jsonld',
    'The signed source loader rejected a verified venue-index adapter.');
$laterSellerFuture = str_replace('tickets.example.com', 'unreviewed-seller.example.com', $nestedFuture);
Http::swap(new Factory);
Http::preventStrayRequests();
Http::fake(function ($request) use ($nestedHome, $nestedIndex, $nestedPast, $laterSellerFuture) {
    return Http::response(match (parse_url($request->url(), PHP_URL_PATH)) {
        '/events' => $nestedIndex, '/events/old' => $nestedPast,
        '/events/new' => $laterSellerFuture, default => $nestedHome,
    });
});
$refreshStatus = Artisan::call('events:refresh-sources', ['--source' => $nestedSource->key, '--max-sources' => '1', '--max-seconds' => '30']);
$assert($refreshStatus === 0, 'The verified venue index did not refresh its current event links.');
$assert(DB::table('event_source_records')->where('event_source_id', $nestedSource->id)->count() === 1,
    'The venue index refresh imported a past event or failed to retain the upcoming one.');
$assert(str_contains(Artisan::output(), 'An event booking link needs a verified HTTPS destination.')
    && DB::table('event_source_records')->where('event_source_id', $nestedSource->id)
        ->where('review_status', 'imported')->count() === 1,
    'A later unreviewed ticket seller discarded an otherwise verified show or escaped review.');
$realFetcher = app(App\Services\EventSources\EventSourceFetcher::class);
$oneTimeoutFetcher = new class($nestedIndex, $nestedPast, $nestedFuture) extends App\Services\EventSources\EventSourceFetcher
{
    public int $detailFailures = 0;

    public function __construct(private string $index, private string $past, private string $future) {}

    public function fetch(array $definition): string
    {
        $path = (string) parse_url($definition['url'], PHP_URL_PATH);
        if ($path === '/events/new' && $this->detailFailures++ === 0) {
            throw new RuntimeException('cURL error 28: Operation timed out after 8000 milliseconds');
        }

        return match ($path) {
            '/events' => $this->index, '/events/old' => $this->past, '/events/new' => $this->future,
            default => '<html></html>',
        };
    }
};
$app->instance(App\Services\EventSources\EventSourceFetcher::class, $oneTimeoutFetcher);
$nestedRefreshKey = 'events:source-refresh:'.hash('sha256', $nestedSource->key);
Cache::forget($nestedRefreshKey);
$assert(Artisan::call('events:refresh-sources', ['--source' => $nestedSource->key, '--max-seconds' => '30']) === 0
    && (Cache::get($nestedRefreshKey)['next_page'] ?? null) === 2
    && (Cache::get($nestedRefreshKey)['detail_retries'][2] ?? null) === 1
    && DB::table('event_sources')->where('id', $nestedSource->id)->value('last_error') === null,
    'A first transient optional-detail timeout lost its saved page or falsely failed the source.');
$assert(Artisan::call('events:refresh-sources', ['--source' => $nestedSource->key, '--max-seconds' => '30']) === 0
    && $oneTimeoutFetcher->detailFailures === 2
    && DB::table('event_sources')->where('id', $nestedSource->id)->value('last_error') === null
    && DB::table('event_sources')->where('id', $nestedSource->id)->value('last_succeeded_at') !== null,
    'The saved optional detail did not recover on its single bounded retry.');
$alwaysTimeoutFetcher = new class($nestedIndex, $nestedPast) extends App\Services\EventSources\EventSourceFetcher
{
    public function __construct(private string $index, private string $past) {}

    public function fetch(array $definition): string
    {
        return match ((string) parse_url($definition['url'], PHP_URL_PATH)) {
            '/events' => $this->index, '/events/old' => $this->past,
            default => throw new RuntimeException('cURL error 28: Operation timed out after 8000 milliseconds'),
        };
    }
};
$app->instance(App\Services\EventSources\EventSourceFetcher::class, $alwaysTimeoutFetcher);
Cache::forget($nestedRefreshKey);
$assert(Artisan::call('events:refresh-sources', ['--source' => $nestedSource->key, '--max-seconds' => '30']) === 0
    && (Cache::get($nestedRefreshKey)['next_page'] ?? null) === 2,
    'The first of two transient detail failures did not retain its page.');
$assert(Artisan::call('events:refresh-sources', ['--source' => $nestedSource->key, '--max-seconds' => '30']) !== 0
    && DB::table('event_sources')->where('id', $nestedSource->id)->value('last_error') !== null,
    'A second failed detail request was silently accepted as a healthy calendar.');
$app->instance(App\Services\EventSources\EventSourceFetcher::class, $realFetcher);
Cache::forget($nestedRefreshKey);
$assert(Artisan::call('events:refresh-sources', ['--source' => $nestedSource->key, '--max-seconds' => '30']) === 0
    && DB::table('event_sources')->where('id', $nestedSource->id)->value('last_error') === null,
    'A clean follow-up cycle did not recover the source after a bounded detail failure.');
$nestedLaterIndex = $nestedIndex.'<a href="/events/later">Newly announced event</a>';
$nestedLater = '<html><script type="application/ld+json">'.json_encode([...$announcement,
    '@id' => 'verified-night-later', 'name' => 'Newly Announced Night', 'location' => $nestedPlace,
    'url' => 'https://nestedcalendar.example.com/events/later',
    'image' => 'http://newassets.example.com/poster.jpg',
    'startDate' => '2027-02-10T20:00:00-05:00', 'endDate' => '2027-02-11T02:00:00-05:00'], JSON_THROW_ON_ERROR).'</script></html>';
Http::swap(new Factory);
Http::preventStrayRequests();
Http::fake(fn ($request) => Http::response(match (parse_url($request->url(), PHP_URL_PATH)) {
    '/events' => $nestedLaterIndex, '/events/old' => $nestedPast, '/events/new' => $nestedFuture,
    '/events/later' => $nestedLater, default => $nestedHome,
}));
$assert(Artisan::call('events:refresh-sources', ['--source' => $nestedSource->key, '--max-sources' => '1', '--max-seconds' => '30']) === 0,
    'The venue index did not accept a later official calendar announcement.');
$assert(Artisan::call('events:refresh-sources', ['--source' => $nestedSource->key, '--max-sources' => '1', '--max-seconds' => '30']) === 0,
    'The bounded source cursor did not resume the newly announced detail.');
$assert(DB::table('event_source_records')->where('event_source_id', $nestedSource->id)->count() === 2,
    'A new event on a previously verified calendar did not publish on refresh.');
$laterRecord = DB::table('event_source_records')->where('event_source_id', $nestedSource->id)->where('external_id', 'verified-night-later')->first();
$assert($laterRecord !== null && empty(json_decode($laterRecord->payload, true)['artwork_url']),
    'An unverified HTTP artwork host blocked a dated event or was allowed into its published payload.');
$malformedIndex = $nestedLaterIndex.'<a href="/events/broken">Broken structured data</a>'
    .'<a href="/events/oversized">Oversized optional detail</a>';
Http::swap(new Factory);
Http::preventStrayRequests();
Http::fake(fn ($request) => Http::response(match (parse_url($request->url(), PHP_URL_PATH)) {
    '/events' => $malformedIndex, '/events/old' => $nestedPast, '/events/new' => $nestedFuture,
    '/events/later' => $nestedLater,
    '/events/broken' => '<html><script type="application/ld+json">{"@type":"Event","name":</script></html>',
    '/events/oversized' => str_repeat('X', App\Services\EventSources\EventSourceFetcher::MAX_BYTES + 1),
    default => $nestedHome,
}));
$malformedCycle = '';
for ($pass = 0; $pass < 6; $pass++) {
    $assert(Artisan::call('events:refresh-sources', ['--source' => $nestedSource->key, '--max-sources' => '1', '--max-seconds' => '30']) === 0,
        'A malformed optional detail failed the entire verified venue refresh.');
    $malformedCycle = Artisan::output();
    if (str_contains($malformedCycle, '"cycle_complete":true')) break;
}
$assert(str_contains($malformedCycle, '"status":"completed_with_review"')
    && str_contains($malformedCycle, 'The source response is too large.')
    && DB::table('event_sources')->where('id', $nestedSource->id)->value('last_error') === null
    && DB::table('event_source_records')->where('event_source_id', $nestedSource->id)->count() === 2,
    'A malformed detail was not held for review while verified upcoming events kept refreshing.');
$identityMethod = new ReflectionMethod(app(App\Services\EventSources\VenueCalendarVerifier::class), 'identity');
$utcMethod = new ReflectionMethod(app(App\Services\EventSources\VenueCalendarVerifier::class), 'explicitUtcInstant');
$assert($utcMethod->invoke(app(App\Services\EventSources\VenueCalendarVerifier::class), '2027-01-12T01:00:00+00:00')
    && $utcMethod->invoke(app(App\Services\EventSources\VenueCalendarVerifier::class), '2027-01-12T01:00:00Z')
    && ! $utcMethod->invoke(app(App\Services\EventSources\VenueCalendarVerifier::class), '2027-01-12T01:00:00-05:00'),
    'Explicit zero-offset physical events did not require an IANA venue timezone.');
$accentVenue = ['name' => 'Grand Théâtre de Québec', 'aliases' => [], 'country_code' => 'CA',
    'country_name' => 'Canada', 'latitude' => 46.8063, 'longitude' => -71.2218];
$accentPlace = ['@type' => 'Place', 'name' => 'Grand Théatre de Québec',
    'address' => ['@type' => 'PostalAddress', 'addressCountry' => 'CA', 'addressLocality' => 'Québec',
        'streetAddress' => '269 Boulevard René-Lévesque E'],
    'geo' => ['latitude' => 46.8062, 'longitude' => -71.2220]];
$accentEvent = ['@type' => 'Event', 'name' => 'Official Quebec Night',
    'url' => 'https://www.grandtheatre.example.com/programmation/official-night/',
    'startDate' => '2027-01-12T01:00:00+00:00', 'endDate' => '2027-01-12T03:00:00+00:00',
    'location' => $accentPlace, 'image' => ['@type' => 'ImageObject', 'url' => '/uploads/official-poster.jpg']];
$accentHtml = '<script type="application/ld+json">'.json_encode(['@graph' => [$accentPlace, $accentEvent]], JSON_THROW_ON_ERROR).'</script>';
$accentIdentity = $identityMethod->invoke(app(App\Services\EventSources\VenueCalendarVerifier::class),
    $accentHtml, $accentVenue, 'https://grandtheatre.example.com/programmation/official-night/');
$assert(is_array($accentIdentity) && $accentIdentity['city'] === 'Québec',
    'An exact venue name with a missing accent and matching address was held.');
$accentRows = app(App\Services\EventSources\EventFeedParser::class)->parse($accentHtml, 'jsonld',
    'https://grandtheatre.example.com/programmation/official-night/',
    ['only_source_url' => 'https://grandtheatre.example.com/programmation/official-night/']);
$assert(count($accentRows) === 1 && $accentRows[0]['artwork_url'] === 'https://grandtheatre.example.com/uploads/official-poster.jpg',
    'A publisher-root-relative Event poster was not tied to its official host.');
$accentDefinition = ['url' => 'https://grandtheatre.example.com/programmation/official-night/',
    'allowed_hosts' => ['grandtheatre.example.com'],
    'verified_venue_identity' => $accentIdentity];
$accentBound = app(App\Services\EventSources\VerifiedVenueIdentity::class)->bind($accentRows[0], $accentDefinition);
$assert($accentBound['source_url'] === $accentDefinition['url'],
    'A publisher www event URL did not fall back to its fetched canonical detail page.');
$wrongAccentPlace = [...$accentPlace, 'name' => 'Grand Théâtre de Montréal'];
$wrongAccentHtml = '<script type="application/ld+json">'.json_encode($wrongAccentPlace, JSON_THROW_ON_ERROR).'</script>';
$assert($identityMethod->invoke(app(App\Services\EventSources\VenueCalendarVerifier::class),
    $wrongAccentHtml, $accentVenue, 'https://grandtheatre.example.com/') === null,
    'Accent folding admitted a different full venue name.');
$wrongCountryPage = str_replace('New Zealand', 'Australia', $stringHome);
$assert($identityMethod->invoke(app(App\Services\EventSources\VenueCalendarVerifier::class), $wrongCountryPage, $stringVenue,
    'https://stringaddress.example.com/') === null,
    'A same-name venue with a conflicting country was accepted from a string address.');
$germanVenue = ['id' => 'Q117422472', 'name' => 'Figurentheater Grashüpfer', 'aliases' => [],
    'website' => 'https://theater-treptower-park.de/', 'country_code' => 'DE', 'country_name' => 'Germany',
    'latitude' => 52.49166, 'longitude' => 13.46619];
$germanPlace = ['@type' => 'Place', 'name' => 'Figurentheater Grashüpfer',
    'address' => ['@type' => 'PostalAddress', 'streetAddress' => 'Puschkinallee 16 a',
        'addressLocality' => 'Berlin', 'addressCountry' => 'Deutschland']];
$germanPage = '<html><script type="application/ld+json">'.json_encode(['@type' => 'Event',
    'name' => 'Mischkas wundersame Reise', 'location' => $germanPlace], JSON_THROW_ON_ERROR).'</script></html>';
$germanIdentity = $identityMethod->invoke(app(App\Services\EventSources\VenueCalendarVerifier::class),
    $germanPage, $germanVenue, 'https://theater-treptower-park.de/');
$assert(($germanIdentity['country_code'] ?? null) === 'DE' && ($germanIdentity['city'] ?? null) === 'Berlin',
    'A German official calendar with a matching named venue and complete German address was not verified.');
$wrongGermanPage = str_replace('Deutschland', 'Australien', $germanPage);
$assert($identityMethod->invoke(app(App\Services\EventSources\VenueCalendarVerifier::class),
    $wrongGermanPage, $germanVenue, 'https://theater-treptower-park.de/') === null,
    'A German venue was accepted with a conflicting foreign country.');
$assert($identityMethod->invoke(app(App\Services\EventSources\VenueCalendarVerifier::class),
    str_replace(['Puschkinallee 16 a', 'Berlin'], ['', ''], $germanPage),
    $germanVenue, 'https://theater-treptower-park.de/') === null,
    'A German venue was accepted on country name alone without a real address.');
$alternateDetails = app(App\Services\EventSources\VenueCalendarIndex::class)->details(
    '<a href="/event/friday-live/">Friday Live</a><a href="/comedy-show/saturday-night/">Saturday Night</a>'
    .'<a href="/event/list/">List navigation</a><a href="https://other.example.com/event/untrusted/">Other host</a>',
    'https://official.example.com/', 'official.example.com');
$assert($alternateDetails === ['https://official.example.com/event/friday-live/',
    'https://official.example.com/comedy-show/saturday-night/'],
    'Official event detail paths were missed or navigation/external links were treated as announcements.');
$duplicateMicrodata = app(App\Services\EventSources\StructuredMicrodata::class)->documents(
    '<main itemscope itemtype="https://schema.org/Place">'
    .'<meta itemprop="name" content="Castro Theatre"><meta itemprop="name" content="The Castro Theatre">'
    .'<meta itemprop="address" content="429 Castro Street, San Francisco, CA"></main>');
$assert(($duplicateMicrodata[0]['name'] ?? null) === ['Castro Theatre', 'The Castro Theatre'],
    'Repeated scalar microdata properties must form a list without crashing venue discovery.');
$microdataVenue = ['id' => 'Q909', 'name' => 'Official Microdata Hall', 'aliases' => [],
    'website' => 'https://microdata.example.com/', 'country_code' => 'US', 'country_name' => 'United States',
    'latitude' => 42.37, 'longitude' => -71.12];
$microdataPage = '<html><main itemscope itemtype="https://schema.org/Event">'
    .'<meta itemprop="name" content="Friday Live at the Hall"><meta itemprop="startDate" content="2026-12-18T20:00:00-05:00">'
    .'<meta itemprop="endDate" content="2026-12-18T23:00:00-05:00">'
    .'<a itemprop="url" href="https://microdata.example.com/events/friday-live">Details</a>'
    .'<section itemprop="location" itemscope itemtype="https://schema.org/Place">'
    .'<meta itemprop="name" content="Official Microdata Hall">'
    .'<div itemprop="address" itemscope itemtype="https://schema.org/PostalAddress">'
    .'<meta itemprop="streetAddress" content="1 Main Street"><meta itemprop="addressLocality" content="Cambridge">'
    .'<meta itemprop="addressCountry" content="US"></div></section></main></html>';
$microdataIdentity = $identityMethod->invoke(app(App\Services\EventSources\VenueCalendarVerifier::class),
    $microdataPage, $microdataVenue, $microdataVenue['website']);
$assert(($microdataIdentity['city'] ?? null) === 'Cambridge',
    'A matching official venue address nested in Event microdata was not corroborated.');
$microdataRows = app(App\Services\EventSources\EventFeedParser::class)->parse($microdataPage, 'jsonld',
    $microdataVenue['website'], ['country_code' => 'US', 'timezone' => 'America/New_York']);
$assert(count($microdataRows) === 1 && $microdataRows[0]['title'] === 'Friday Live at the Hall'
    && $microdataRows[0]['venue_name'] === 'Official Microdata Hall'
    && $microdataRows[0]['start_date'] === '2026-12-18T20:00:00-05:00',
    'Complete Event microdata was not parsed as a dated venue announcement.');
$dualFormatPage = $microdataPage.'<script type="application/ld+json">'.json_encode([
    '@type' => 'Event', 'name' => 'Friday Live at the Hall', 'startDate' => '2026-12-18T20:00:00-05:00',
    'endDate' => '2026-12-18T23:00:00-05:00', 'location' => ['@type' => 'Place',
        'name' => 'Official Microdata Hall', 'address' => ['@type' => 'PostalAddress',
            'addressCountry' => 'US', 'addressLocality' => 'Cambridge', 'streetAddress' => '1 Main Street']],
], JSON_THROW_ON_ERROR).'</script>';
$assert(count(app(App\Services\EventSources\EventFeedParser::class)->parse($dualFormatPage, 'jsonld',
    $microdataVenue['website'], ['country_code' => 'US'])) === 1,
    'Dual-format Event markup created duplicate announcements.');
$assert($identityMethod->invoke(app(App\Services\EventSources\VenueCalendarVerifier::class),
    str_replace('content="US"', 'content="GB"', $microdataPage), $microdataVenue,
    $microdataVenue['website']) === null,
    'A conflicting microdata country bypassed official venue identity review.');
$stalePathVenue = ['id' => 'Q207', 'name' => 'Recovered Calendar Club', 'aliases' => [],
    'website' => 'https://missingpage.example.com/old-page', 'country_code' => 'US',
    'country_name' => 'United States', 'latitude' => 42.37, 'longitude' => -71.12];
$stalePlace = [...$place, 'name' => 'Recovered Calendar Club'];
$staleHome = '<html><script type="application/ld+json">'.json_encode($stalePlace, JSON_THROW_ON_ERROR).'</script></html>';
$staleCalendar = '<html><script type="application/ld+json">'.json_encode([
    '@type' => 'Event', '@id' => 'recovered-calendar-night', 'name' => 'Recovered Calendar Night',
    'startDate' => '2027-02-20T20:00:00-05:00', 'endDate' => '2027-02-21T01:00:00-05:00',
    'location' => $stalePlace], JSON_THROW_ON_ERROR).'</script></html>';
DB::table('venue_calendar_candidates')->insert(['host' => 'missingpage.example.com', 'provider_item' => 'Q207',
    'official_url' => $stalePathVenue['website'], 'country_code' => 'US', 'status' => 'needs_review',
    'attempted_at' => now()->subDays(2), 'provider_evidence' => json_encode([...$stalePathVenue, 'verifier_revision' => 3]),
    'review_reason' => 'Source returned HTTP 404; redirects are not followed.',
    'created_at' => now()->subDays(2), 'updated_at' => now()->subDays(2)]);
Cache::forever('events:calendar-discovery:pending:v1', []);
Cache::forever('events:calendar-discovery:fresh-turn:v1', 0);
Http::swap(new Factory);
Http::preventStrayRequests();
Http::fake(fn ($request) => Http::response(match (parse_url($request->url(), PHP_URL_PATH)) {
    '/old-page', '/events/', '/events' => 'Not found', '/calendar' => $staleCalendar,
    default => $staleHome,
}, in_array(parse_url($request->url(), PHP_URL_PATH), ['/old-page', '/events/', '/events'], true) ? 404 : 200));
$assert(Artisan::call('events:discover-calendars', ['--max-candidates' => '1']) === 0
    && DB::table('venue_calendar_candidates')->where('host', 'missingpage.example.com')->value('status') === 'verified'
    && DB::table('venue_calendar_candidates')->where('host', 'missingpage.example.com')->count() === 1,
    'An old 404 candidate was not rechecked after the verifier learned to try later official calendar paths.');
$upgradeHome = str_replace('</html>', '<a href="/events">All venue events</a></html>', $page);
$upgradeIndex = '<html><a href="/events/one">Official Venue Night</a></html>';
Http::swap(new Factory);
Http::preventStrayRequests();
Http::fake(fn ($request) => Http::response(match (parse_url($request->url(), PHP_URL_PATH)) {
    '/events' => $upgradeIndex, '/events/one' => $page,
    default => parse_url($request->url(), PHP_URL_HOST) === 'images.example.com' ? $png : $upgradeHome,
}, 200, parse_url($request->url(), PHP_URL_HOST) === 'images.example.com' ? ['Content-Type' => 'image/png'] : []));
$assert(Artisan::call('events:upgrade-calendars', ['--source' => $source->key]) === 0,
    'The bounded official calendar upgrade command failed.');
$upgraded = DB::table('event_sources')->where('id', $source->id)->first();
$assert($upgraded->format === 'venue-index-jsonld' && $upgraded->url === 'https://official.example.com/events'
    && app(ConfiguredEventSources::class)->definition($source->key)['format'] === 'venue-index-jsonld',
    'A signed single-event source was not upgraded to its independently verified calendar index.');
$noIndexSource = DB::table('event_sources')->where('url', 'https://retry.example.com/')->first();
$beforeSignature = $noIndexSource->discovery_signature;
Http::swap(new Factory);
Http::preventStrayRequests();
Http::fake(fn ($request) => Http::response(parse_url($request->url(), PHP_URL_HOST) === 'images.example.com' ? $png : $retryPage,
    200, parse_url($request->url(), PHP_URL_HOST) === 'images.example.com' ? ['Content-Type' => 'image/png'] : []));
$assert(Artisan::call('events:upgrade-calendars', ['--source' => $noIndexSource->key]) === 0
    && DB::table('event_sources')->where('id', $noIndexSource->id)->value('discovery_signature') === $beforeSignature,
    'An isolated event page was promoted without a proved repeatable calendar.');
$restDefinition = app(ConfiguredEventSources::class)->definition($noIndexSource->key);
$restEvidence = json_decode($noIndexSource->verification_evidence, true);
$restVenue = json_decode(DB::table('venue_calendar_candidates')->where('event_source_id', $noIndexSource->id)
    ->value('provider_evidence'), true);
$zoneCache = 'events:verified-venue-timezone:v1:'.hash('sha256', sprintf('%.5f,%.5f', 42.37, -71.12));
Cache::put($zoneCache, ['name' => 'America/New_York', 'provider' => 'test'], now()->addDay());
$restStart = CarbonImmutable::parse('2027-01-20 20:00:00', 'America/New_York');
$restEnd = $restStart->addHours(2);
$restRow = static fn (int $id, string $venueName, string $category) => [
    'id' => $id, 'status' => 'publish', 'all_day' => false, 'title' => 'Official concert '.$id,
    'url' => 'https://retry.example.com/event/concert-'.$id.'/',
    'start_date' => $restStart->format('Y-m-d H:i:s'),
    'utc_start_date' => $restStart->utc()->format('Y-m-d H:i:s'),
    'end_date' => $restEnd->format('Y-m-d H:i:s'),
    'utc_end_date' => $restEnd->utc()->format('Y-m-d H:i:s'),
    'timezone' => 'America/New_York',
    'venue' => ['venue' => $venueName, 'address' => '1 Main Street', 'city' => 'Cambridge', 'country' => 'United States'],
    'categories' => [['name' => $category]],
    'image' => ['url' => 'https://retry.example.com/concert-'.$id.'.jpg'],
];
$restBody = json_encode(['total_pages' => 1, 'events' => [
    $restRow(1, 'Verified Club', 'Concert'), $restRow(2, 'Verified Club', 'Music'),
    $restRow(3, 'Other Club', 'Concert'), $restRow(4, 'Verified Club', 'Meeting'),
]], JSON_THROW_ON_ERROR);
Http::swap(new Factory);
Http::preventStrayRequests();
Http::fake(fn ($request) => Http::response($restBody));
$restProof = app(App\Services\EventSources\VerifiedTribeRestUpgrade::class)->verify(
    $restVenue, $restDefinition, $restEvidence, microtime(true) + 15);
$assert($restProof['definition']['format'] === 'tribe-rest'
    && $restProof['evidence']['rest_venue_event_count'] === 2
    && $restProof['definition']['verified_venue_identity'] === $restDefinition['verified_venue_identity'],
    'A bounded official REST feed did not retain only future, cultural events at the attested venue.');
$restBody = json_encode(['total_pages' => 1, 'events' => [
    $restRow(3, 'Other Club', 'Concert'), $restRow(4, 'Verified Club', 'Meeting'),
]], JSON_THROW_ON_ERROR);
Http::swap(new Factory);
Http::preventStrayRequests();
Http::fake(fn ($request) => Http::response($restBody));
try {
    app(App\Services\EventSources\VerifiedTribeRestUpgrade::class)->verify(
        $restVenue, $restDefinition, $restEvidence, microtime(true) + 15);
    throw new RuntimeException('A wrong-venue or non-cultural REST feed gained source trust.');
} catch (RuntimeException $exception) {
    $assert(str_contains($exception->getMessage(), 'fewer than two future cultural events'),
        'A wrong-venue or non-cultural REST feed was not held.');
}
$restHome = '<html><head><title>Verified Club</title></head><body><div class="tribe-events">Calendar</div>'
    .'<script type="application/ld+json">'.json_encode(['@type' => 'MusicVenue', 'name' => 'Verified Club',
        'address' => ['addressCountry' => 'United States', 'addressLocality' => 'Cambridge'],
        'geo' => ['latitude' => 42.37, 'longitude' => -71.12]], JSON_THROW_ON_ERROR).'</script></body></html>';
$restBody = json_encode(['total_pages' => 1, 'events' => [
    $restRow(1, 'Verified Club', 'Concert'), $restRow(2, 'Verified Club', 'Music'),
]], JSON_THROW_ON_ERROR);
Http::swap(new Factory);
Http::preventStrayRequests();
Http::fake(fn ($request) => Http::response(str_contains($request->url(), '/wp-json/tribe/events/v1/events')
    ? $restBody : $restHome));
$directRest = app(App\Services\EventSources\VenueCalendarVerifier::class)
    ->verify($restVenue, microtime(true) + 15, true);
$assert($directRest['definition']['format'] === 'tribe-rest'
    && count($directRest['rows']) === 2
    && ($directRest['definition']['verified_venue_city'] ?? null) === 'Cambridge'
    && ($directRest['evidence']['rest_venue_event_count'] ?? 0) === 2,
    'A verified venue with a hinted public REST calendar did not become a bounded repeatable source.');
$retryVenue = [...$stalePathVenue, 'id' => 'Q281', 'website' => 'https://old404.example.com/old-page'];
foreach ([
    ['host' => 'old404.example.com', 'venue' => $retryVenue, 'reason' => 'Source returned HTTP 404; redirects are not followed.'],
    ['host' => 'newidentity.example.com', 'venue' => [...$retryVenue, 'id' => 'Q282', 'website' => 'https://newidentity.example.com/'],
        'reason' => 'Structured venue name, country and coordinates did not corroborate the official website claim.'],
] as $row) {
    DB::table('venue_calendar_candidates')->insert(['host' => $row['host'], 'provider_item' => $row['venue']['id'],
        'official_url' => $row['venue']['website'], 'country_code' => 'US', 'status' => 'needs_review',
        'attempted_at' => now()->subDays(2), 'provider_evidence' => json_encode([...$row['venue'], 'verifier_revision' => 3]),
        'review_reason' => $row['reason'], 'created_at' => now()->subDays(2), 'updated_at' => now()->subDays(2)]);
}
$retryMethod = new ReflectionMethod(app(VenueCalendarDiscovery::class), 'identityRetryBatch');
$retryBatch = $retryMethod->invoke(app(VenueCalendarDiscovery::class), 1);
$assert(count($retryBatch) === 1 && $retryBatch[0]['id'] === 'Q281',
    'Recoverable stale 404 sites were starved by newer unresolved identity mismatches.');
$microdataHeld = ['id' => 'Q1309', 'name' => 'Repeated Microdata Hall', 'aliases' => [],
    'website' => 'https://repeated-microdata.example.com/', 'country_code' => 'US',
    'country_name' => 'United States', 'latitude' => 37.7, 'longitude' => -122.4];
DB::table('venue_calendar_candidates')->insert(['host' => 'repeated-microdata.example.com',
    'provider_item' => $microdataHeld['id'], 'official_url' => $microdataHeld['website'],
    'country_code' => 'US', 'status' => 'needs_review', 'attempted_at' => now()->subDays(2),
    'provider_evidence' => json_encode([...$microdataHeld, 'verifier_revision' => 32]),
    'review_reason' => 'Only arrays and Traversables can be unpacked',
    'created_at' => now()->subDays(2), 'updated_at' => now()->subDays(2)]);
$microdataRetry = new ReflectionMethod(app(VenueCalendarDiscovery::class), 'repeatedMicrodataRetryBatch');
$assert(collect($microdataRetry->invoke(app(VenueCalendarDiscovery::class), 1))
    ->contains(fn ($venue) => $venue['id'] === 'Q1309'),
    'A held official site crashed by repeated microdata was not queued for one bounded retry.');
DB::table('venue_calendar_candidates')->where('host', 'repeated-microdata.example.com')->update([
    'provider_evidence' => json_encode([...$microdataHeld, 'verifier_revision' => 33]),
]);
$assert(! collect($microdataRetry->invoke(app(VenueCalendarDiscovery::class), 10))
    ->contains(fn ($venue) => $venue['id'] === 'Q1309'),
    'A repeated-microdata host was queued again after its reviewed retry.');
DB::table('venue_calendar_candidates')->where('host', 'old404.example.com')->update([
    'provider_evidence' => json_encode([...$retryVenue, 'verifier_revision' => 13]),
]);
DB::table('venue_calendar_candidates')->insert(['host' => 'theater-treptower-park.de',
    'provider_item' => $germanVenue['id'], 'official_url' => $germanVenue['website'],
    'country_code' => 'DE', 'status' => 'needs_review', 'attempted_at' => now()->subDays(2),
    'provider_evidence' => json_encode([...$germanVenue, 'verifier_revision' => 4]),
    'review_reason' => 'Structured venue name, country and coordinates did not corroborate the official website claim.',
    'created_at' => now()->subDays(2), 'updated_at' => now()->subDays(2)]);
$germanRetry = $retryMethod->invoke(app(VenueCalendarDiscovery::class), 1);
$assert(count($germanRetry) === 1 && $germanRetry[0]['id'] === $germanVenue['id'],
    'The German country-label fix did not prioritize its matching held venue without retrying unrelated countries.');
$unrelatedGerman = [...$germanVenue, 'id' => 'Q117422473', 'website' => 'https://other-german.example.com/'];
DB::table('venue_calendar_candidates')->insert(['host' => 'other-german.example.com',
    'provider_item' => $unrelatedGerman['id'], 'official_url' => $unrelatedGerman['website'],
    'country_code' => 'DE', 'status' => 'needs_review', 'attempted_at' => now()->subDays(2),
    'provider_evidence' => json_encode([...$unrelatedGerman, 'verifier_revision' => 4]),
    'review_reason' => 'No complete, upcoming venue-bound Event announcements were verified.',
    'created_at' => now()->subDays(2), 'updated_at' => now()->subDays(2)]);
$assert(collect($retryMethod->invoke(app(VenueCalendarDiscovery::class), 10))->contains(fn ($venue) => $venue['id'] === $unrelatedGerman['id']),
    'The microdata verifier did not give a previously incomplete official announcement a bounded retry.');
$recentFrench = ['id' => 'Q1193', 'name' => 'Recent French Hall', 'aliases' => [],
    'website' => 'https://recent-french.example.com/', 'country_code' => 'FR', 'country_name' => 'France',
    'latitude' => 48.6, 'longitude' => 7.7];
$olderFrench = [...$recentFrench, 'id' => 'Q1194', 'name' => 'Older French Hall',
    'website' => 'https://older-french.example.com/'];
foreach ([[$olderFrench, now()->subDays(3)], [$recentFrench, now()->subDays(1)]] as [$heldVenue, $attemptedAt]) {
    DB::table('venue_calendar_candidates')->insert(['host' => parse_url($heldVenue['website'], PHP_URL_HOST),
        'provider_item' => $heldVenue['id'], 'official_url' => $heldVenue['website'],
        'country_code' => 'FR', 'status' => 'needs_review', 'attempted_at' => $attemptedAt,
        'provider_evidence' => json_encode([...$heldVenue, 'verifier_revision' => 20], JSON_THROW_ON_ERROR),
        'review_reason' => 'No complete, upcoming venue-bound Event announcements were verified.',
        'created_at' => $attemptedAt, 'updated_at' => $attemptedAt]);
}
$assert(($retryMethod->invoke(app(VenueCalendarDiscovery::class), 1)[0]['id'] ?? null) === $recentFrench['id'],
    'A recently observed French calendar hold was not prioritized for the revised French path verifier.');
DB::table('venue_calendar_candidates')->whereIn('host', ['recent-french.example.com', 'older-french.example.com'])->delete();
$addressRetryVenue = [...$retryVenue, 'id' => 'Q283', 'website' => 'https://address-retry.example.com/'];
DB::table('venue_calendar_candidates')->insert(['host' => 'address-retry.example.com',
    'provider_item' => $addressRetryVenue['id'], 'official_url' => $addressRetryVenue['website'],
    'country_code' => 'US', 'status' => 'needs_review', 'attempted_at' => now()->subDays(2),
    'provider_evidence' => json_encode([...$addressRetryVenue, 'verifier_revision' => 7]),
    'review_reason' => 'Structured venue name, country and coordinates did not corroborate the official website claim.',
    'created_at' => now()->subDays(2), 'updated_at' => now()->subDays(2)]);
$queuedFreshVenue = [...$addressRetryVenue, 'id' => 'Q284', 'website' => 'https://queued-fresh.example.com/'];
$savedCursor = Cache::get('events:calendar-discovery:cursor:v1');
$largeBacklog = [];
for ($i = 0; $i < 108; $i++) {
    $largeBacklog[] = [...$queuedFreshVenue, 'id' => 'Q'.(200000 + $i),
        'website' => sprintf('https://backlog-%03d.example.com/', $i)];
}
Cache::forever('events:calendar-discovery:pending:v1', $largeBacklog);
Cache::forever('events:calendar-discovery:fresh-turn:v1', 0);
Cache::forget('events:calendar-discovery:provider-retry-after');
Http::swap(new Factory);
Http::preventStrayRequests();
Http::fake(fn () => Http::response(['query' => ['search' => []]]));
$assert(Artisan::call('events:discover-calendars', ['--max-candidates' => '1']) === 0
    && Cache::get(VenueCalendarDiscovery::HEALTH_KEY)['provider_batches'] === 1
    && count(Cache::get('events:calendar-discovery:pending:v1', [])) === 107
    && (Cache::get('events:calendar-discovery:pending:v1')[0]['id'] ?? null) === $largeBacklog[1]['id'],
    'A 108-host pending queue starved the bounded fresh-market turn or discarded queued venues.');
DB::table('venue_calendar_candidates')->where('host', 'backlog-000.example.com')->delete();
$overfullBacklog = [];
for ($i = 0; $i < 126; $i++) {
    $overfullBacklog[] = [...$queuedFreshVenue, 'id' => 'Q'.(300000 + $i),
        'website' => sprintf('https://overfull-%03d.example.com/', $i)];
}
Cache::forever('events:calendar-discovery:pending:v1', $overfullBacklog);
Cache::forever('events:calendar-discovery:fresh-turn:v1', 0);
Http::swap(new Factory);
Http::preventStrayRequests();
Http::fake(fn () => Http::response(['query' => ['search' => []]]));
$assert(Artisan::call('events:discover-calendars', ['--max-candidates' => '1']) === 0
    && Cache::get(VenueCalendarDiscovery::HEALTH_KEY)['provider_batches'] === 0
    && count(Cache::get('events:calendar-discovery:pending:v1', [])) === 125,
    'A queue over the reserved capacity fetched more provider venues.');
DB::table('venue_calendar_candidates')->where('host', 'overfull-000.example.com')->delete();
if ($savedCursor === null) {
    Cache::forget('events:calendar-discovery:cursor:v1');
} else {
    Cache::forever('events:calendar-discovery:cursor:v1', $savedCursor);
}
Cache::forever('events:calendar-discovery:pending:v1', [$queuedFreshVenue]);
Cache::forever('events:calendar-discovery:fresh-turn:v1', 1);
Http::swap(new Factory);
Http::preventStrayRequests();
Http::fake(fn () => Http::response('<html><title>Unavailable calendar</title></html>'));
$assert(Artisan::call('events:discover-calendars', ['--max-candidates' => '1']) === 0
    && str_contains((string) DB::table('venue_calendar_candidates')->where('host', 'address-retry.example.com')->value('provider_evidence'), '"verifier_revision":23')
    && (Cache::get('events:calendar-discovery:pending:v1')[0]['id'] ?? null) === 'Q284',
    'A nonempty fresh queue starved the bounded older identity recheck or lost queued work.');
$assert(DB::table('venue_calendar_candidates')->where('host', 'other-german.example.com')
    ->where('status', 'needs_review')->count() === 1,
    'The incomplete-calendar retry fixture was not held before its bounded retry.');
Cache::forever('events:calendar-discovery:pending:v1', [$queuedFreshVenue]);
Cache::forever('events:calendar-discovery:fresh-turn:v1', 3);
Http::swap(new Factory);
Http::preventStrayRequests();
Http::fake(fn () => Http::response('<html><title>Unavailable calendar</title></html>'));
$assert(Artisan::call('events:discover-calendars', ['--max-candidates' => '1']) === 0
    && str_contains((string) DB::table('venue_calendar_candidates')->where('host', 'other-german.example.com')->value('provider_evidence'), '"verifier_revision":27')
    && (Cache::get('events:calendar-discovery:pending:v1')[0]['id'] ?? null) === 'Q284',
    'A nonempty fresh queue starved the bounded incomplete-calendar recheck or lost queued work.');
$retried = collect($retryMethod->invoke(app(VenueCalendarDiscovery::class), 10));
$assert(! $retried->contains(fn ($venue) => $venue['id'] === $unrelatedGerman['id'])
    && ! $retried->contains(fn ($venue) => $venue['id'] === $addressRetryVenue['id']),
    'The new calendar parser revision retried an already checked calendar or a completed identity hold.');
$streetPageVenue = [...$addressRetryVenue, 'id' => 'Q287', 'website' => 'https://street-page.example.com/'];
$otherIdentityVenue = [...$addressRetryVenue, 'id' => 'Q288', 'website' => 'https://other-identity.example.com/'];
$publisherHeadingVenue = [...$addressRetryVenue, 'id' => 'Q290', 'website' => 'https://publisher-heading.example.com/'];
foreach ([
    ['venue' => $streetPageVenue, 'reason' => 'Structured venue name, country and coordinates did not corroborate the official website claim. Address proof: address_field_mismatch_street.'],
    ['venue' => $otherIdentityVenue, 'reason' => 'Structured venue name, country and coordinates did not corroborate the official website claim.'],
    ['venue' => $publisherHeadingVenue, 'reason' => 'Structured venue name, country and coordinates did not corroborate the official website claim. Address proof: publisher_name.'],
] as $held) {
    DB::table('venue_calendar_candidates')->insert(['host' => parse_url($held['venue']['website'], PHP_URL_HOST),
        'provider_item' => $held['venue']['id'], 'official_url' => $held['venue']['website'],
        'country_code' => 'US', 'status' => 'needs_review', 'attempted_at' => now()->subDays(2),
        'provider_evidence' => json_encode([...$held['venue'], 'verifier_revision' => 23], JSON_THROW_ON_ERROR),
        'review_reason' => $held['reason'], 'created_at' => now()->subDays(2), 'updated_at' => now()->subDays(2)]);
}
$streetRetry = collect($retryMethod->invoke(app(VenueCalendarDiscovery::class), 50, true));
$assert($streetRetry->contains(fn ($venue) => $venue['id'] === 'Q287')
    && $streetRetry->contains(fn ($venue) => $venue['id'] === 'Q290')
    && ! $streetRetry->contains(fn ($venue) => $venue['id'] === 'Q288'),
    'The new address and exact-heading probes missed their held candidates or retried unrelated identities.');
$revisionMethod = new ReflectionMethod(VenueCalendarDiscovery::class, 'verifierRevision');
$assert($revisionMethod->invoke(app(VenueCalendarDiscovery::class), $streetPageVenue,
    (object) ['review_reason' => 'Structured venue name, country and coordinates did not corroborate the official website claim. Address proof: address_field_mismatch_street.']) === 29,
    'A held street mismatch did not receive the selective venue-address retry revision.');
$assert($revisionMethod->invoke(app(VenueCalendarDiscovery::class), $publisherHeadingVenue,
    (object) ['review_reason' => 'Structured venue name, country and coordinates did not corroborate the official website claim. Address proof: publisher_name.']) === 31,
    'An old publisher-name hold did not receive one exact-heading retry.');
$theaterRetryVenue = [...$publisherHeadingVenue, 'id' => 'Q2291', 'name' => 'Lyric Theater',
    'website' => 'https://theater-spelling.example.com/'];
$theaterHoldReason = 'Structured venue name, country and coordinates did not corroborate the official website claim. Address proof: publisher_name.';
DB::table('venue_calendar_candidates')->insert(['host' => 'theater-spelling.example.com',
    'provider_item' => $theaterRetryVenue['id'], 'official_url' => $theaterRetryVenue['website'],
    'country_code' => 'US', 'status' => 'needs_review', 'attempted_at' => now()->subDays(2),
    'provider_evidence' => json_encode([...$theaterRetryVenue, 'verifier_revision' => 31], JSON_THROW_ON_ERROR),
    'review_reason' => $theaterHoldReason, 'created_at' => now()->subDays(2), 'updated_at' => now()->subDays(2)]);
$assert($revisionMethod->invoke(app(VenueCalendarDiscovery::class), $theaterRetryVenue,
    (object) ['review_reason' => $theaterHoldReason]) === 35
    && collect($retryMethod->invoke(app(VenueCalendarDiscovery::class), 50, true))
        ->contains(fn ($venue) => $venue['id'] === $theaterRetryVenue['id']),
    'A previously held theater/theatre publisher-name claim was not selected for one strict retry.');
DB::table('venue_calendar_candidates')->where('host', 'theater-spelling.example.com')->update([
    'provider_evidence' => json_encode([...$theaterRetryVenue, 'verifier_revision' => 35], JSON_THROW_ON_ERROR)]);
$assert(! collect($retryMethod->invoke(app(VenueCalendarDiscovery::class), 50, true))
    ->contains(fn ($venue) => $venue['id'] === $theaterRetryVenue['id']),
    'A completed theater/theatre spelling retry remained in the daily queue.');
DB::table('venue_calendar_candidates')->where('host', 'theater-spelling.example.com')->delete();
$foldedVenue = [...$publisherHeadingVenue, 'id' => 'Q1290', 'name' => 'La Belle Électrique',
    'website' => 'https://folded-venue.example.com/'];
$foldedReason = 'Structured venue name, country and coordinates did not corroborate the official website claim. Address proof: publisher_name.';
DB::table('venue_calendar_candidates')->insert(['host' => 'folded-venue.example.com',
    'provider_item' => $foldedVenue['id'], 'official_url' => $foldedVenue['website'],
    'country_code' => 'US', 'status' => 'needs_review', 'attempted_at' => now()->subDays(2),
    'provider_evidence' => json_encode([...$foldedVenue, 'verifier_revision' => 31], JSON_THROW_ON_ERROR),
    'review_reason' => $foldedReason, 'created_at' => now()->subDays(2), 'updated_at' => now()->subDays(2)]);
$assert($revisionMethod->invoke(app(VenueCalendarDiscovery::class), $foldedVenue,
    (object) ['review_reason' => $foldedReason]) === 34
    && collect($retryMethod->invoke(app(VenueCalendarDiscovery::class), 50, true))
        ->contains(fn ($venue) => $venue['id'] === 'Q1290'),
    'A held accented publisher name was not selected for the exact folded venue-page retry.');
DB::table('venue_calendar_candidates')->where('host', 'folded-venue.example.com')->update([
    'provider_evidence' => json_encode([...$foldedVenue, 'verifier_revision' => 34], JSON_THROW_ON_ERROR),
]);
$assert(! collect($retryMethod->invoke(app(VenueCalendarDiscovery::class), 50, true))
    ->contains(fn ($venue) => $venue['id'] === 'Q1290'),
    'A folded venue-page retry was selected again after its verifier revision completed.');
DB::table('venue_calendar_candidates')->where('host', 'folded-venue.example.com')->delete();
$emptyReason = 'No complete, upcoming venue-bound Event announcements were verified.';
$oldEmptyVenue = [...$publisherHeadingVenue, 'id' => 'Q1291', 'name' => 'Old Empty Calendar',
    'website' => 'https://empty-calendar-old.example.com/'];
$recentEmptyVenue = [...$oldEmptyVenue, 'id' => 'Q1292',
    'website' => 'https://empty-calendar-recent.example.com/'];
foreach ([[$oldEmptyVenue, now()->subDays(15)], [$recentEmptyVenue, now()->subDays(13)]] as [$venue, $attempted]) {
    DB::table('venue_calendar_candidates')->insert(['host' => parse_url($venue['website'], PHP_URL_HOST),
        'provider_item' => $venue['id'], 'official_url' => $venue['website'],
        'country_code' => 'US', 'status' => 'needs_review', 'attempted_at' => $attempted,
        'provider_evidence' => json_encode([...$venue, 'verifier_revision' => 27], JSON_THROW_ON_ERROR),
        'review_reason' => $emptyReason, 'created_at' => $attempted, 'updated_at' => $attempted]);
}
$emptyRetry = new ReflectionMethod(VenueCalendarDiscovery::class, 'emptyCalendarRecheckBatch');
$eligibleEmpty = collect($emptyRetry->invoke(app(VenueCalendarDiscovery::class), 10));
$assert($eligibleEmpty->contains(fn ($venue) => $venue['id'] === 'Q1291')
    && ! $eligibleEmpty->contains(fn ($venue) => $venue['id'] === 'Q1292'),
    'The sparse empty-calendar retry did not respect its age threshold.');
Http::swap(new Factory);
Http::preventStrayRequests();
Http::fake(fn () => Http::response('<html><title>Still no announcements</title></html>'));
$emptyReport = app(VenueCalendarDiscovery::class)->run(1, 10, 'empty-calendar-old.example.com');
$assert($emptyReport['attempted'] === 1 && $emptyReport['verified_sources'] === 0
    && DB::table('venue_calendar_candidates')->where('host', 'empty-calendar-old.example.com')
        ->where('status', 'needs_review')->whereDate('attempted_at', now()->toDateString())->exists()
    && collect($emptyRetry->invoke(app(VenueCalendarDiscovery::class), 10))->isEmpty(),
    'A due empty calendar was not rechecked through the normal verifier or was immediately requeued.');
DB::table('venue_calendar_candidates')->whereIn('host',
    ['empty-calendar-old.example.com', 'empty-calendar-recent.example.com'])->delete();
$oldMoveVenue = [...$addressRetryVenue, 'id' => 'Q291', 'website' => 'https://old-redirect.example.com/'];
$oldMoveReason = 'Canonical redirect leaves the claimed official host.';
DB::table('venue_calendar_candidates')->insert(['host' => 'old-redirect.example.com',
    'provider_item' => $oldMoveVenue['id'], 'official_url' => $oldMoveVenue['website'],
    'country_code' => 'US', 'status' => 'needs_review', 'attempted_at' => now()->subDays(2),
    'provider_evidence' => json_encode([...$oldMoveVenue, 'verifier_revision' => 23], JSON_THROW_ON_ERROR),
    'review_reason' => $oldMoveReason, 'created_at' => now()->subDays(2), 'updated_at' => now()->subDays(2)]);
$assert($revisionMethod->invoke(app(VenueCalendarDiscovery::class), $oldMoveVenue,
    (object) ['review_reason' => $oldMoveReason]) === 32
    && collect($retryMethod->invoke(app(VenueCalendarDiscovery::class), 50))
        ->contains(fn ($venue) => $venue['id'] === 'Q291'),
    'An older official-host move was not selected for one bounded retry.');
Cache::forever('events:calendar-discovery:pending:v1', [$queuedFreshVenue]);
Cache::forever('events:calendar-discovery:fresh-turn:v1', 3);
Http::swap(new Factory);
Http::preventStrayRequests();
Http::fake(fn () => Http::response('<html><title>Unavailable calendar</title></html>'));
$assert(Artisan::call('events:discover-calendars', ['--max-candidates' => '1']) === 0
    && str_contains((string) DB::table('venue_calendar_candidates')->where('host', 'old-redirect.example.com')->value('provider_evidence'), '"verifier_revision":32')
    && (Cache::get('events:calendar-discovery:pending:v1')[0]['id'] ?? null) === 'Q284',
    'A held official-host move was starved by older calendar holds or displaced the pending fresh venue.');
$assert(! collect($retryMethod->invoke(app(VenueCalendarDiscovery::class), 50))
    ->contains(fn ($venue) => $venue['id'] === 'Q291'),
    'An already reviewed official-host move was scheduled repeatedly.');
DB::table('venue_calendar_candidates')->where('host', 'old-redirect.example.com')->delete();
DB::table('venue_calendar_candidates')->whereIn('host', ['street-page.example.com', 'other-identity.example.com', 'publisher-heading.example.com'])->delete();
$portugueseStreetVenue = [...$streetPageVenue, 'id' => 'Q289', 'country_code' => 'PT',
    'country_name' => 'Portugal', 'website' => 'https://portuguese-street.example.com/'];
$streetHoldReason = 'Structured venue name, country and coordinates did not corroborate the official website claim. Address proof: address_field_mismatch_street.';
DB::table('venue_calendar_candidates')->insert(['host' => 'portuguese-street.example.com',
    'provider_item' => $portugueseStreetVenue['id'], 'official_url' => $portugueseStreetVenue['website'],
    'country_code' => 'PT', 'status' => 'needs_review', 'attempted_at' => now()->subDays(2),
    'provider_evidence' => json_encode([...$portugueseStreetVenue, 'verifier_revision' => 24], JSON_THROW_ON_ERROR),
    'review_reason' => $streetHoldReason, 'created_at' => now()->subDays(2), 'updated_at' => now()->subDays(2)]);
$assert($revisionMethod->invoke(app(VenueCalendarDiscovery::class), $portugueseStreetVenue,
    (object) ['review_reason' => $streetHoldReason]) === 30
    && collect($retryMethod->invoke(app(VenueCalendarDiscovery::class), 50, true))
        ->contains(fn ($venue) => $venue['id'] === 'Q289'),
    'A previously checked Portuguese street mismatch did not receive one bounded retry.');
DB::table('venue_calendar_candidates')->where('host', 'portuguese-street.example.com')->delete();
foreach ([
    ['host' => 'calendar-v11.example.com', 'id' => 'Q285', 'reason' => 'No complete, upcoming venue-bound Event announcements were verified.'],
    ['host' => 'identity-v11.example.com', 'id' => 'Q286', 'reason' => 'Structured venue name, country and coordinates did not corroborate the official website claim.'],
] as $row) {
    $venue = [...$addressRetryVenue, 'id' => $row['id'], 'website' => 'https://'.$row['host'].'/'];
    DB::table('venue_calendar_candidates')->insert(['host' => $row['host'], 'provider_item' => $row['id'],
        'official_url' => $venue['website'], 'country_code' => 'US', 'status' => 'needs_review',
        'attempted_at' => now()->subDays(2), 'provider_evidence' => json_encode([...$venue, 'verifier_revision' => 11]),
        'review_reason' => $row['reason'], 'created_at' => now()->subDays(2), 'updated_at' => now()->subDays(2)]);
}
$selectiveRetry = collect($retryMethod->invoke(app(VenueCalendarDiscovery::class), 10));
$assert($selectiveRetry->contains(fn ($venue) => $venue['id'] === 'Q285')
    && $selectiveRetry->contains(fn ($venue) => $venue['id'] === 'Q286'),
    'Revision-11 calendar and identity holds were not selected for their distinct bounded retries.');
foreach ([['host' => 'forward-address.example.com', 'id' => 'Q287',
    'reason' => 'Structured venue name, country and coordinates did not corroborate the official website claim. Address proof: address_field_mismatch_postcode.'],
    ['host' => 'generic-identity.example.com', 'id' => 'Q288',
        'reason' => 'Structured venue name, country and coordinates did not corroborate the official website claim. Address proof: publisher_name.']] as $row) {
    $venue = [...$addressRetryVenue, 'id' => $row['id'], 'website' => 'https://'.$row['host'].'/'];
    DB::table('venue_calendar_candidates')->insert(['host' => $row['host'], 'provider_item' => $row['id'],
        'official_url' => $venue['website'], 'country_code' => 'US', 'status' => 'needs_review',
        'attempted_at' => now()->subDays(2), 'provider_evidence' => json_encode([...$venue, 'verifier_revision' => 20]),
        'review_reason' => $row['reason'], 'created_at' => now()->subDays(2), 'updated_at' => now()->subDays(2)]);
}
$addressPriority = $retryMethod->invoke(app(VenueCalendarDiscovery::class), 1, true);
$assert(($addressPriority[0]['id'] ?? null) === 'Q287',
    'A high-signal address mismatch did not precede a generic identity hold in bounded retries.');
DB::table('venue_calendar_candidates')->whereIn('host',
    ['forward-address.example.com', 'generic-identity.example.com'])->delete();
$queuedPolish = ['id' => 'Q778899', 'name' => 'Grand Theatre, Test City', 'aliases' => [],
    'website' => 'https://plqueued.example.com/', 'country_code' => 'PL', 'country_name' => 'Poland',
    'latitude' => 52.41, 'longitude' => 16.9175];
Cache::forever('events:calendar-discovery:pending:v1', [$queuedPolish]);
Cache::forever('events:calendar-discovery:fresh-turn:v1', 0);
Http::swap(new Factory);
Http::preventStrayRequests();
Http::fake(function ($request) {
    parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $parameters);
    if (($parameters['action'] ?? '') === 'query') {
        return Http::response(['query' => ['search' => []]]);
    }
    if (($parameters['action'] ?? '') === 'wbgetentities') {
        return Http::response(['entities' => ['Q778899' => ['labels' => [
            'en' => ['value' => 'Grand Theatre, Test City'],
            'pl' => ['value' => 'Teatr Wielki w Testowym Mieście']], 'aliases' => []]]]);
    }
    if (str_contains($request->url(), 'geoapify.com')) {
        return Http::response(['results' => []]);
    }

    return Http::response('<html><title>Teatr Wielki w Testowym Mieście</title><body>No address announced.</body></html>');
});
$assert(Artisan::call('events:discover-calendars', ['--max-candidates' => '1']) === 0,
    'An English-only queued source was not processed with bounded localized-name enrichment.');
$queuedRecord = DB::table('venue_calendar_candidates')->where('host', 'plqueued.example.com')->first();
$queuedEvidence = json_decode((string) ($queuedRecord->provider_evidence ?? ''), true);
$assert(($queuedEvidence['local_aliases_checked'] ?? false) === true
    && in_array('Teatr Wielki w Testowym Mieście', $queuedEvidence['aliases'] ?? [], true)
    && $queuedRecord->status === 'needs_review'
    && DB::table('event_sources')->where('url', 'https://plqueued.example.com/')->count() === 0,
    'Queued local names were not preserved, or an unverified source gained trust.');
Cache::forever('events:calendar-discovery:pending:v1', []);
// A static one-off event listing must not prevent discovery of a separate
// official calendar on that host. A paused dynamic source still reserves it.
$originalDefinitions = config('event_sources.sources');
config(['event_sources.sources' => [...$originalDefinitions,
    'one-off-host-test' => ['fetch_enabled' => false]]]);
DB::table('event_sources')->insert(['key' => 'one-off-host-test', 'name' => 'One-off host',
    'url' => 'https://www.oneoff.example.com/one-show', 'format' => 'json',
    'enabled' => true, 'is_official' => true, 'auto_publish' => true,
    'created_at' => now(), 'updated_at' => now()]);
$coverage = app(App\Services\EventSources\SourceHostCoverage::class);
$assert(! isset($coverage->reservedHosts()['oneoff.example.com']),
    'A non-refreshing static listing blocked official calendar discovery.');
DB::table('event_sources')->insert(['key' => 'paused-calendar-test', 'name' => 'Paused calendar',
    'url' => 'https://oneoff.example.com/events.ics', 'format' => 'ics',
    'enabled' => false, 'is_official' => true, 'auto_publish' => false,
    'created_at' => now(), 'updated_at' => now()]);
$assert(isset($coverage->reservedHosts()['oneoff.example.com']),
    'A paused calendar did not protect its host from duplicate rediscovery.');
config(['event_sources.sources' => $originalDefinitions]);
$sharedHost = 'shared-operator.example.com';
DB::table('event_sources')->insert(['key' => 'shared-operator-hall-a', 'name' => 'Hall A',
    'url' => 'https://'.$sharedHost.'/venues/hall-a/calendar', 'format' => 'ics',
    'enabled' => true, 'is_official' => true, 'auto_publish' => true,
    'verification_evidence' => json_encode(['provider_item' => 'Q9090',
        'claim_website' => 'https://'.$sharedHost.'/venues/hall-a/'], JSON_THROW_ON_ERROR),
    'created_at' => now(), 'updated_at' => now()]);
DB::table('venue_calendar_candidates')->insert(['host' => $sharedHost, 'provider_item' => 'Q9090',
    'official_url' => 'https://'.$sharedHost.'/venues/hall-a/', 'country_code' => 'US',
    'status' => 'verified', 'attempted_at' => now()->subDay(),
    'provider_evidence' => '{}', 'created_at' => now(), 'updated_at' => now()]);
$sharedClaims = $coverage->reservedVenueClaims();
$assert(isset($sharedClaims['provider_items']['Q9090'])
    && isset($sharedClaims['websites'][$sharedHost.'/venues/hall-a'])
    && ! isset($sharedClaims['websites'][$sharedHost.'/venues/hall-b']),
    'A shared operator did not reserve the exact registered venue claim.');
$sharedVenue = ['id' => 'Q9091', 'name' => 'Hall B', 'aliases' => [],
    'website' => 'https://'.$sharedHost.'/venues/hall-b/', 'country_code' => 'US',
    'country_name' => 'United States', 'latitude' => 42.37, 'longitude' => -71.12];
Cache::forever('events:calendar-discovery:pending:v1', [$sharedVenue]);
Cache::forever('events:calendar-discovery:fresh-turn:v1', 0);
config(['event_discovery.daily_host_limit' => 650]);
Http::swap(new Factory);
Http::preventStrayRequests();
Http::fake(fn ($request) => Http::response(str_contains($request->url(), 'wikidata.org')
    ? ['query' => ['search' => []]] : (str_contains($request->url(), 'geoapify.com')
        ? ['results' => []] : '<html><title>Shared Operator</title></html>')));
$assert(Artisan::call('events:discover-calendars', ['--max-candidates' => '1']) === 0
    && DB::table('venue_calendar_candidates')->where('host', $sharedHost)->count() === 2
    && DB::table('venue_calendar_candidates')->where('provider_item', 'Q9091')->value('status') === 'needs_review'
    && DB::table('event_sources')->where('name', 'Hall B')->count() === 0,
    'A second venue on an operator host was skipped, published without evidence, or overwrote another candidate.');
Cache::forever('events:calendar-discovery:pending:v1', []);
config(['event_discovery.daily_host_limit' => 10]);
// A signed organizer feed must originate in an explicit same-host page link,
// preserve per-event physical venues, and reject a distant GEO row.
$organizerVenue = ['id' => 'Q999', 'name' => 'Example Dance Organizer', 'website' => 'https://organizer.example.com/events/',
    'country_code' => 'US', 'latitude' => 43.03, 'longitude' => -76.01];
$organizerPage = '<html><a href="/events.ics">Calendar</a></html>';
$organizerFeed = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\n"
    ."BEGIN:VEVENT\r\nUID:near-1\r\nSUMMARY:Friday Dance\r\nDTSTART;TZID=America/New_York:20270115T190000\r\nDTEND;TZID=America/New_York:20270115T220000\r\nLOCATION:Town Hall\\, 1 Main St\\, Syracuse\\, NY\r\nGEO:43.03;-76.01\r\nURL:https://organizer.example.com/events/friday-dance\r\nEND:VEVENT\r\n"
    ."BEGIN:VEVENT\r\nUID:far-1\r\nSUMMARY:Distant Dance\r\nDTSTART;TZID=America/New_York:20270115T190000\r\nDTEND;TZID=America/New_York:20270115T220000\r\nLOCATION:Other Hall\r\nGEO:30;-90\r\nURL:https://organizer.example.com/events/distant-dance\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n";
Http::swap(new Factory);
Http::preventStrayRequests();
Http::fake(fn ($request) => Http::response(str_ends_with($request->url(), '.ics') ? $organizerFeed : $organizerPage));
$organizerProof = app(App\Services\EventSources\OfficialOrganizerIcsDiscovery::class)->verify($organizerVenue, microtime(true) + 20);
$assert(count($organizerProof['rows']) === 1 && $organizerProof['rows'][0]['id'] === 'near-1',
    'Organizer discovery accepted a distant event or missed the linked physical event.');
$assert(($organizerProof['evidence']['authority'] ?? null) === 'official-organizer-ics-v1'
    && $organizerProof['definition']['url'] === 'https://organizer.example.com/events.ics',
    'Organizer discovery did not preserve signed official-link evidence.');
$organizerShowsVenue = [...$organizerVenue, 'id' => 'Q998', 'website' => 'https://organizer-shows.example.com/'];
Http::swap(new Factory);
Http::preventStrayRequests();
Http::fake(fn ($request) => Http::response(match (parse_url($request->url(), PHP_URL_PATH) ?: '/') {
    '/' => '<html><a href="/eventsandshows">What is on</a></html>',
    '/eventsandshows' => '<html><a href="/events.ics">Subscribe to official calendar</a></html>',
    '/events.ics' => str_replace('organizer.example.com', 'organizer-shows.example.com', $organizerFeed),
    default => '<html></html>',
}));
$organizerShowsProof = app(App\Services\EventSources\OfficialOrganizerIcsDiscovery::class)->verify(
    $organizerShowsVenue, microtime(true) + 20);
$assert($organizerShowsProof['definition']['url'] === 'https://organizer-shows.example.com/events.ics'
    && count($organizerShowsProof['rows']) === 1,
    'An official iCalendar link behind an eventsandshows hub was not verified.');
$noLinkVenue = [...$organizerVenue, 'website' => 'https://no-link.example.com/'];
Http::swap(new Factory);
Http::preventStrayRequests();
Http::fake(fn () => Http::response('<html><title>Official organizer</title></html>'));
$noLinkReason = '';
try {
    app(App\Services\EventSources\OfficialOrganizerIcsDiscovery::class)->verify($noLinkVenue, microtime(true) + 20);
} catch (RuntimeException $exception) {
    $noLinkReason = $exception->getMessage();
}
$assert(str_contains($noLinkReason, 'No explicit same-host iCalendar link'),
    'Organizer discovery did not distinguish missing official feed links.');
$emptyFeedVenue = [...$organizerVenue, 'website' => 'https://empty-feed.example.com/'];
Http::swap(new Factory);
Http::preventStrayRequests();
Http::fake(fn ($request) => Http::response(str_ends_with($request->url(), '.ics')
    ? "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nEND:VCALENDAR\r\n"
    : '<html><a href="/events.ics">Calendar</a></html>'));
$emptyFeedReason = '';
try {
    app(App\Services\EventSources\OfficialOrganizerIcsDiscovery::class)->verify($emptyFeedVenue, microtime(true) + 20);
} catch (RuntimeException $exception) {
    $emptyFeedReason = $exception->getMessage();
}
$assert(str_contains($emptyFeedReason, 'Linked official iCalendar had no complete upcoming physical event'),
    'Organizer discovery did not distinguish linked but unpublishable feeds.');
$organizerKey = 'organizer-q999-test';
DB::table('event_sources')->insert(['key' => $organizerKey, 'name' => 'Example Dance Organizer',
    'url' => $organizerProof['definition']['url'], 'format' => 'ics', 'enabled' => true,
    'is_official' => true, 'auto_publish' => true, 'verified_at' => now(), 'discovery_status' => 'verified',
    'discovery_definition' => json_encode($organizerProof['definition'], JSON_THROW_ON_ERROR),
    'verification_evidence' => json_encode($organizerProof['evidence'], JSON_THROW_ON_ERROR),
    'discovery_signature' => app(DiscoveredSourceTrust::class)->signature($organizerProof['definition'], $organizerProof['evidence']),
    'created_at' => now(), 'updated_at' => now()]);
$assert(app(ConfiguredEventSources::class)->definition($organizerKey)['organizer_calendar'] === true,
    'Signed official organizer ICS was not loaded by source trust.');
DB::table('event_sources')->where('key', $organizerKey)->update(['discovery_signature' => str_repeat('0', 64)]);
$assert(! isset(app(DiscoveredSourceTrust::class)->definitions()[$organizerKey]),
    'Tampered organizer source remained trusted.');
$agendaVenue = ['id' => 'Q995', 'name' => 'Agenda Club', 'aliases' => [], 'website' => 'https://agenda.example.com/',
    'country_code' => 'US', 'country_name' => 'United States', 'latitude' => 42.37, 'longitude' => -71.12];
$agendaPlace = [...$place, 'name' => 'Agenda Club'];
$agendaHome = '<html><script type="application/ld+json">'.json_encode($agendaPlace, JSON_THROW_ON_ERROR)
    .'</script><a href="/agenda">Calendar</a></html>';
$agendaIndex = '<html><a href="/agenda/official-night">Official Night</a></html>';
$agendaDetail = '<html><script type="application/ld+json"></script><script type="application/ld+json">'.json_encode([...$announcement,
    '@id' => 'https://agenda.example.com/agenda/official-night?publisher='.str_repeat('x', 220),
    'name' => 'Agenda Club Official Night', 'url' => 'https://agenda.example.com/agenda/official-night',
    'startDate' => '2027-01-10T20:00:00', 'endDate' => '2027-01-11T02:00:00',
    'location' => $agendaPlace, 'image' => null, 'offers' => null], JSON_THROW_ON_ERROR).'</script></html>';
config(['services.geoapify.key' => 'fake-test-key']);
Http::swap(new Factory);
Http::preventStrayRequests();
Http::fake(fn ($request) => parse_url($request->url(), PHP_URL_HOST) === 'api.geoapify.com'
    ? Http::response(['lat' => 42.37, 'lon' => -71.12, 'timezones' => [['name' => 'America/New_York']], 'tzdb_version' => '2026e'])
    : Http::response(match (parse_url($request->url(), PHP_URL_PATH)) {
        '/agenda' => $agendaIndex, '/agenda/official-night' => $agendaDetail, default => $agendaHome,
    }));
$agendaProof = app(App\Services\EventSources\VenueCalendarVerifier::class)->verify($agendaVenue, microtime(true) + 15, true);
$assert($agendaProof['definition']['format'] === 'venue-index-jsonld'
    && $agendaProof['definition']['url'] === 'https://agenda.example.com/agenda'
    && $agendaProof['definition']['default_timezone'] === 'America/New_York'
    && $agendaProof['definition']['allow_local_datetime'] === true
    && count($agendaProof['rows']) === 1
    && $agendaProof['rows'][0]['title'] === 'Agenda Club Official Night'
    && str_starts_with($agendaProof['rows'][0]['id'], 'sha256-')
    && $agendaProof['rows'][0]['start_date'] === '2027-01-10T20:00:00-05:00',
    'A same-host /agenda calendar with long publisher IDs did not verify as a repeatable venue-bound source.');
$localizedHome = str_replace(['/agenda', 'agenda.example.com'], ['/nl/agenda', 'localized.example.com'], $agendaHome);
$localizedIndex = '<html><a href="/nl/agenda/official-night">Official Night</a></html>';
$localizedDetail = str_replace(['agenda.example.com', '\/agenda\/'],
    ['localized.example.com', '\/nl\/agenda\/'], $agendaDetail);
Http::swap(new Factory);
Http::preventStrayRequests();
Http::fake(fn ($request) => parse_url($request->url(), PHP_URL_HOST) === 'api.geoapify.com'
    ? Http::response(['lat' => 42.37, 'lon' => -71.12, 'timezones' => [['name' => 'America/New_York']], 'tzdb_version' => '2026e'])
    : Http::response(match (parse_url($request->url(), PHP_URL_PATH)) {
        '/nl/agenda' => $localizedIndex, '/nl/agenda/official-night' => $localizedDetail, default => $localizedHome,
    }));
$localizedProof = app(App\Services\EventSources\VenueCalendarVerifier::class)->verify(
    [...$agendaVenue, 'website' => 'https://localized.example.com/'], microtime(true) + 15, true);
$assert($localizedProof['definition']['format'] === 'venue-index-jsonld'
    && $localizedProof['definition']['url'] === 'https://localized.example.com/nl/agenda'
    && count($localizedProof['rows']) === 1,
    'A localized official venue index did not verify as a repeatable source.');
$rowsVenue = [...$agendaVenue, 'id' => 'Q994', 'website' => 'https://index-rows.example.com/'];
$rowsPlace = [...$agendaPlace, 'name' => 'Agenda Club'];
$rowsHome = '<html><script type="application/ld+json">'.json_encode($rowsPlace, JSON_THROW_ON_ERROR)
    .'</script><a href="/events/">Events</a></html>';
$rowsEvents = [];
$rowsLinks = '';
foreach (['friday-night', 'saturday-night'] as $day => $slug) {
    $url = 'https://index-rows.example.com/events/'.$slug;
    $rowsLinks .= '<a href="/events/'.$slug.'">'.ucwords(str_replace('-', ' ', $slug)).'</a>';
    $rowsEvents[] = [...$announcement, '@id' => $url, 'url' => $url,
        'name' => 'Agenda Club '.ucwords(str_replace('-', ' ', $slug)),
        'startDate' => '2027-01-'.(15 + $day).'T20:00:00',
        'endDate' => '2027-01-'.(16 + $day).'T02:00:00',
        'location' => $rowsPlace, 'image' => null, 'offers' => null];
}
$rowsEvents[] = [...$announcement, '@id' => 'https://index-rows.example.com/events/unlinked-night',
    'url' => 'https://index-rows.example.com/events/unlinked-night', 'name' => 'Agenda Club Unlinked Night',
    'startDate' => '2027-01-17T20:00:00', 'endDate' => '2027-01-18T02:00:00',
    'location' => $rowsPlace, 'image' => null, 'offers' => null];
$rowsLinks .= '<a href="/events/cancelled-night">Cancelled night</a>';
$rowsEvents[] = [...$announcement, '@id' => 'https://index-rows.example.com/events/cancelled-night',
    'url' => 'https://index-rows.example.com/events/cancelled-night', 'name' => 'Agenda Club Night (CANCELLED)',
    'startDate' => '2027-01-18T20:00:00', 'endDate' => '2027-01-19T02:00:00',
    'location' => $rowsPlace, 'image' => null, 'offers' => null];
$rowsIndex = '<html>'.$rowsLinks.'<script type="application/ld+json">'
    .json_encode(['@context' => 'https://schema.org', '@graph' => $rowsEvents], JSON_THROW_ON_ERROR)
    .'</script></html>';
Http::swap(new Factory);
Http::preventStrayRequests();
Http::fake(fn ($request) => parse_url($request->url(), PHP_URL_HOST) === 'api.geoapify.com'
    ? Http::response(['lat' => 42.37, 'lon' => -71.12, 'timezones' => [['name' => 'America/New_York']], 'tzdb_version' => '2026e'])
    : Http::response(parse_url($request->url(), PHP_URL_PATH) === '/events/' ? $rowsIndex : $rowsHome));
$rowsProof = app(App\Services\EventSources\VenueCalendarVerifier::class)->verify($rowsVenue, microtime(true) + 15, true);
$assert($rowsProof['definition']['format'] === 'venue-index-rows-jsonld'
    && $rowsProof['definition']['url'] === 'https://index-rows.example.com/events/'
    && count($rowsProof['rows']) === 2,
    'Two distinct linked Event rows on an official venue index were not admitted as a repeatable calendar.');
$rowsKey = 'venue-q994-index-rows';
DB::table('event_sources')->insert(['key' => $rowsKey, 'name' => 'Agenda Club index rows',
    'url' => $rowsProof['definition']['url'], 'format' => $rowsProof['definition']['format'], 'enabled' => true,
    'is_official' => true, 'auto_publish' => true, 'verified_at' => now(), 'discovery_status' => 'verified',
    'discovery_definition' => json_encode($rowsProof['definition'], JSON_THROW_ON_ERROR),
    'verification_evidence' => json_encode($rowsProof['evidence'], JSON_THROW_ON_ERROR),
    'discovery_signature' => app(DiscoveredSourceTrust::class)->signature($rowsProof['definition'], $rowsProof['evidence']),
    'created_at' => now(), 'updated_at' => now()]);
$assert(app(ConfiguredEventSources::class)->definition($rowsKey)['format'] === 'venue-index-rows-jsonld',
    'A signed index-row source was not loaded by source trust.');
// A once-attested venue may retain a stale show-specific index even though
// its already-attested homepage now links a complete official calendar.
$reattestKey = 'venue-q994-12345678';
$reattestOld = [...$rowsProof['definition'], 'url' => 'https://index-rows.example.com/shows/stale',
    'format' => 'venue-index-jsonld'];
$reattestEvidence = [...$rowsProof['evidence'],
    'index_url' => 'https://index-rows.example.com/shows/stale',
    'calendar_url' => 'https://index-rows.example.com/shows/stale'];
$reattestOldSignature = app(DiscoveredSourceTrust::class)->signature($reattestOld, $reattestEvidence);
DB::table('event_sources')->insert(['key' => $reattestKey, 'name' => 'Agenda Club stale index',
    'url' => $reattestOld['url'], 'format' => $reattestOld['format'],
    'enabled' => true, 'is_official' => true, 'auto_publish' => true,
    'verified_at' => now()->subDays(3), 'last_succeeded_at' => now()->subDays(2),
    'last_error' => 'No verified current event survived stale links.',
    'discovery_status' => 'verified',
    'discovery_definition' => json_encode($reattestOld, JSON_THROW_ON_ERROR),
    'verification_evidence' => json_encode($reattestEvidence, JSON_THROW_ON_ERROR),
    'discovery_signature' => $reattestOldSignature, 'created_at' => now(), 'updated_at' => now()]);
$reattestFake = static function (bool $past = false) use ($rowsIndex, $rowsHome): void {
    Http::swap(new Factory);
    Http::preventStrayRequests();
    Http::fake(fn ($request) => parse_url($request->url(), PHP_URL_HOST) === 'api.geoapify.com'
        ? Http::response(['lat' => 42.37, 'lon' => -71.12,
            'timezones' => [['name' => 'America/New_York']], 'tzdb_version' => '2026e'])
        : Http::response(parse_url($request->url(), PHP_URL_PATH) === '/events/'
            ? ($past ? str_replace('2027-01-', '2026-01-', $rowsIndex) : $rowsIndex) : $rowsHome));
};
$reattestFake();
$assert(Artisan::call('events:reattest-discovered-venue', ['--source' => $reattestKey]) === 0
    && DB::table('event_sources')->where('key', $reattestKey)->value('discovery_signature') === $reattestOldSignature,
    'A no-write re-attestation preview changed the signed source.');
$reattestFake();
$assert(Artisan::call('events:reattest-discovered-venue', ['--source' => $reattestKey, '--apply' => true]) === 0
    && DB::table('event_sources')->where('key', $reattestKey)->value('url') === 'https://index-rows.example.com/events/'
    && DB::table('event_sources')->where('key', $reattestKey)->value('last_error') !== null
    && DB::table('event_sources')->where('key', $reattestKey)->value('last_succeeded_at') < now()->subDay()->toDateTimeString()
    && app(ConfiguredEventSources::class)->definition($reattestKey)['format'] === 'venue-index-rows-jsonld',
    'A verified same-host calendar did not replace a stale index while preserving failure state.');
$reattestNewSignature = DB::table('event_sources')->where('key', $reattestKey)->value('discovery_signature');
$assert($reattestNewSignature !== $reattestOldSignature,
    'A new official index was accepted without replacing the signed attestation.');
$variantKey = 'venue-q998-abcdef12';
$variantOld = [...$rowsProof['definition'], 'url' => 'https://index-rows.example.com/events/'];
$variantEvidence = $rowsProof['evidence'];
$variantSignature = app(DiscoveredSourceTrust::class)->signature($variantOld, $variantEvidence);
DB::table('event_sources')->insert(['key' => $variantKey, 'name' => 'Agenda Club bare-host index',
    'url' => $variantOld['url'], 'format' => $variantOld['format'],
    'enabled' => true, 'is_official' => true, 'auto_publish' => true,
    'verified_at' => now()->subDays(3), 'last_succeeded_at' => now()->subDays(2),
    'last_error' => 'Source returned HTTP 301; redirects are not followed.',
    'discovery_status' => 'verified',
    'discovery_definition' => json_encode($variantOld, JSON_THROW_ON_ERROR),
    'verification_evidence' => json_encode($variantEvidence, JSON_THROW_ON_ERROR),
    'discovery_signature' => $variantSignature, 'created_at' => now(), 'updated_at' => now()]);
$variantFake = static function (int $redirectStatus) use ($rowsHome, $rowsIndex): void {
    Http::swap(new Factory);
    Http::preventStrayRequests();
    Http::fake(static function ($request) use ($rowsHome, $rowsIndex, $redirectStatus) {
        $host = parse_url($request->url(), PHP_URL_HOST);
        if ($host === 'index-rows.example.com') {
            return Http::response('', $redirectStatus,
                ['Location' => 'https://www.index-rows.example.com'.(parse_url($request->url(), PHP_URL_PATH) ?: '/')]);
        }
        if ($host === 'api.geoapify.com') {
            return Http::response(['lat' => 42.37, 'lon' => -71.12,
                'timezones' => [['name' => 'America/New_York']], 'tzdb_version' => '2026e']);
        }
        $body = parse_url($request->url(), PHP_URL_PATH) === '/events/' ? $rowsIndex : $rowsHome;

        return Http::response(str_replace('index-rows.example.com', 'www.index-rows.example.com', $body));
    });
};
$variantFake(301);
$assert(Artisan::call('events:reattest-discovered-venue', ['--source' => $variantKey]) === 0
    && DB::table('event_sources')->where('key', $variantKey)->value('discovery_signature') === $variantSignature,
    'A permanent www move could not be previewed without writing.');
$variantFake(302);
$assert(Artisan::call('events:reattest-discovered-venue', ['--source' => $variantKey, '--apply' => true]) !== 0
    && DB::table('event_sources')->where('key', $variantKey)->value('discovery_signature') === $variantSignature,
    'A temporary www move changed the signed source.');
$variantFake(301);
$assert(Artisan::call('events:reattest-discovered-venue', ['--source' => $variantKey, '--apply' => true]) === 0
    && DB::table('event_sources')->where('key', $variantKey)->value('url') === 'https://www.index-rows.example.com/events/'
    && app(ConfiguredEventSources::class)->definition($variantKey)['allowed_hosts'] === ['www.index-rows.example.com']
    && DB::table('event_sources')->where('key', $variantKey)->value('last_error') !== null,
    'A proven permanent bare-to-www move did not replace the signed host and index together.');
DB::table('event_sources')->where('key', $variantKey)->delete();
$reattestFake(true);
$assert(Artisan::call('events:reattest-discovered-venue', ['--source' => $reattestKey, '--apply' => true]) !== 0
    && DB::table('event_sources')->where('key', $reattestKey)->value('discovery_signature') === $reattestNewSignature,
    'Past-only calendar data changed a signed source.');
DB::table('event_sources')->where('key', $reattestKey)->update(['discovery_signature' => str_repeat('0', 64)]);
$reattestFake();
$assert(Artisan::call('events:reattest-discovered-venue', ['--source' => $reattestKey, '--apply' => true]) !== 0
    && DB::table('event_sources')->where('key', $reattestKey)->value('url') === 'https://index-rows.example.com/events/',
    'A tampered old attestation changed the source.');
DB::table('event_sources')->where('key', $reattestKey)->update(['discovery_signature' => $reattestNewSignature]);
Cache::put('events:source-refresh:retry:'.hash('sha256', $reattestKey),
    ['streak' => 1, 'until' => now()->addMinutes(15)->timestamp], now()->addDay());
$reattestFake();
$assert(Artisan::call('events:reattest-discovered-venue', ['--source' => $reattestKey, '--apply' => true]) !== 0
    && DB::table('event_sources')->where('key', $reattestKey)->value('discovery_signature') === $reattestNewSignature,
    'The general re-attestation path bypassed the source cooldown.');
Cache::forget('events:source-refresh:retry:'.hash('sha256', $reattestKey));
$detailRequests = 0;
Http::swap(new Factory);
Http::preventStrayRequests();
Http::fake(function ($request) use ($rowsIndex, &$detailRequests) {
    if (parse_url($request->url(), PHP_URL_PATH) !== '/events/') {
        $detailRequests++;
    }
    return Http::response($rowsIndex);
});
$rowsExit = Artisan::call('events:refresh-sources', ['--source' => $rowsKey]);
$rowsCount = DB::table('event_source_records')->join('events', 'events.id', '=', 'event_source_records.event_id')
    ->where('event_source_records.event_source_id', DB::table('event_sources')->where('key', $rowsKey)->value('id'))
    ->where('events.status', 'approved')->count();
$assert($rowsExit === 0 && $rowsCount === 2 && $detailRequests === 0,
    'An index-row refresh did not publish its two linked events directly from the index: '.json_encode([
        'exit' => $rowsExit, 'count' => $rowsCount, 'detail_requests' => $detailRequests,
        'output' => mb_substr(Artisan::output(), 0, 600),
    ], JSON_THROW_ON_ERROR));
$homeVenue = [...$agendaVenue, 'id' => 'Q993', 'website' => 'https://calendar-home.example.com/#events'];
$homeEvents = [];
foreach (['first-show', 'second-show'] as $day => $slug) {
    $homeEvents[] = [...$announcement, '@id' => 'https://calendar-home.example.com/tw_event/'.$slug,
        'url' => 'https://calendar-home.example.com/tw_event/'.$slug,
        'name' => 'Agenda Club '.ucwords(str_replace('-', ' ', $slug)),
        'startDate' => '2027-01-'.(20 + $day).'T20:00:00-05:00',
        'endDate' => '2027-01-'.(20 + $day).'T22:00:00-05:00',
        'location' => $agendaPlace, 'image' => null, 'offers' => null];
}
$homeCalendar = '<html><script type="application/ld+json">'
    .json_encode($agendaPlace, JSON_THROW_ON_ERROR).'</script><script type="application/ld+json">'
    .json_encode($homeEvents, JSON_THROW_ON_ERROR).'</script></html>';
Http::swap(new Factory);
Http::preventStrayRequests();
Http::fake(fn ($request) => Http::response(parse_url($request->url(), PHP_URL_PATH) === '/'
    ? $homeCalendar : '<html></html>'));
$homeProof = app(App\Services\EventSources\VenueCalendarVerifier::class)->verify($homeVenue, microtime(true) + 15, true);
$assert($homeProof['definition']['format'] === 'venue-jsonld-calendar'
    && $homeProof['definition']['url'] === 'https://calendar-home.example.com/'
    && count($homeProof['rows']) === 2,
    'A venue-bound homepage with two distinct future Event URLs was not verified as a repeatable source.');
$filmVenue = [...$agendaVenue, 'id' => 'Q9931', 'website' => 'https://film-calendar.example.com/coming-soon/'];
$filmEvents = array_map(static function (array $event): array {
    return [...$event,
        '@id' => str_replace(['calendar-home.example.com/tw_event', 'calendar-home.example.com/events'],
            'film-calendar.example.com/special_events', (string) $event['@id']),
        'url' => str_replace(['calendar-home.example.com/tw_event', 'calendar-home.example.com/events'],
            'film-calendar.example.com/special_events', (string) $event['url'])];
}, $homeEvents);
$filmCalendar = '<html><script type="application/ld+json">'
    .json_encode($agendaPlace, JSON_THROW_ON_ERROR).'</script><script type="application/ld+json">'
    .json_encode($filmEvents, JSON_THROW_ON_ERROR).'</script></html>';
Http::swap(new Factory);
Http::preventStrayRequests();
Http::fake(fn ($request) => Http::response(parse_url($request->url(), PHP_URL_PATH) === '/coming-soon/'
    ? $filmCalendar : '<html></html>'));
$filmProof = app(App\Services\EventSources\VenueCalendarVerifier::class)->verify($filmVenue, microtime(true) + 15, true);
$assert($filmProof['definition']['format'] === 'venue-jsonld-calendar'
    && $filmProof['definition']['url'] === 'https://film-calendar.example.com/coming-soon/'
    && count($filmProof['rows']) === 2,
    'Two venue-bound future special_events URLs were not verified as a repeatable film calendar.');
$freeVenue = [...$agendaVenue, 'id' => 'Q9932', 'website' => 'https://free-calendar.example.com/'];
$freeEvents = array_map(static function (array $event): array {
    return [...$event,
        '@id' => str_replace('calendar-home.example.com/tw_event', 'free-calendar.example.com/event', (string) $event['@id']),
        'url' => str_replace('calendar-home.example.com/tw_event', 'free-calendar.example.com/event', (string) $event['url'])];
}, $homeEvents);
$freeHome = '<html><script type="application/ld+json">'
    .json_encode($agendaPlace, JSON_THROW_ON_ERROR).'</script><a href="/free-events/">Free events</a></html>';
$freeIndex = '<html><script type="application/ld+json">'
    .json_encode($agendaPlace, JSON_THROW_ON_ERROR).'</script><script type="application/ld+json">'
    .json_encode($freeEvents, JSON_THROW_ON_ERROR).'</script>'
    .'<a href="/event/first-show/">First show</a><a href="/event/second-show/">Second show</a></html>';
Http::swap(new Factory);
Http::preventStrayRequests();
Http::fake(fn ($request) => Http::response(parse_url($request->url(), PHP_URL_PATH) === '/free-events/'
    ? $freeIndex : $freeHome));
$freeProof = app(App\Services\EventSources\VenueCalendarVerifier::class)->verify($freeVenue, microtime(true) + 15, true);
$assert($freeProof['definition']['format'] === 'venue-index-rows-jsonld'
    && $freeProof['definition']['url'] === 'https://free-calendar.example.com/free-events/'
    && count($freeProof['rows']) === 2,
    'A linked free-events index with two distinct future venue-bound shows was not verified as repeatable: '.json_encode([
        'format' => $freeProof['definition']['format'], 'url' => $freeProof['definition']['url'],
        'rows' => count($freeProof['rows']),
    ], JSON_THROW_ON_ERROR));
$projectionVenue = [...$agendaVenue, 'id' => 'Q9933', 'website' => 'https://projection-cinema.example.com/'];
$projectionEvents = [];
foreach ($homeEvents as $number => $event) {
    $projectionUrl = 'https://projection-cinema.example.com/?projection='.(10001 + $number);
    $projectionEvents[] = [...$event, '@id' => $projectionUrl, 'url' => $projectionUrl];
}
$projectionHome = '<html><script type="application/ld+json">'
    .json_encode($agendaPlace, JSON_THROW_ON_ERROR).'</script><script type="application/ld+json">'
    .json_encode($projectionEvents, JSON_THROW_ON_ERROR).'</script></html>';
Http::swap(new Factory);
Http::preventStrayRequests();
Http::fake(fn () => Http::response($projectionHome));
$projectionProof = app(App\Services\EventSources\VenueCalendarVerifier::class)
    ->verify($projectionVenue, microtime(true) + 15, true);
$assert($projectionProof['definition']['format'] === 'venue-jsonld-calendar'
    && $projectionProof['definition']['url'] === 'https://projection-cinema.example.com/'
    && count($projectionProof['rows']) === 2,
    'Distinct numeric projection IDs with future venue-bound screenings were not verified as a repeatable cinema calendar.');
$trackingEvents = [];
foreach ($homeEvents as $number => $event) {
    $trackingUrl = 'https://projection-cinema.example.com/?utm_source='.(10001 + $number);
    $trackingEvents[] = [...$event, '@id' => $trackingUrl, 'url' => $trackingUrl];
}
$trackingHome = '<html><script type="application/ld+json">'
    .json_encode($agendaPlace, JSON_THROW_ON_ERROR).'</script><script type="application/ld+json">'
    .json_encode($trackingEvents, JSON_THROW_ON_ERROR).'</script></html>';
Http::swap(new Factory);
Http::preventStrayRequests();
Http::fake(fn () => Http::response($trackingHome));
$trackingRejected = false;
try {
    app(App\Services\EventSources\VenueCalendarVerifier::class)
        ->verify($projectionVenue, microtime(true) + 15, true);
} catch (RuntimeException) {
    $trackingRejected = true;
}
$assert($trackingRejected, 'Tracking query variants were mistaken for distinct cinema screening details.');
$cinemaVenue = [...$agendaVenue, 'id' => 'Q994', 'website' => 'https://cinema-programm.example.com/'];
$cinemaRows = [];
foreach (['film-one', 'film-two'] as $day => $slug) {
    $cinemaRows[] = [...$announcement, '@type' => 'ScreeningEvent',
        '@id' => 'https://cinema-programm.example.com/detail/'.(101 + $day).'/'.$slug,
        'url' => 'https://cinema-programm.example.com/detail/'.(101 + $day).'/'.$slug,
        'name' => 'Agenda Club '.ucwords(str_replace('-', ' ', $slug)),
        'startDate' => '2027-01-'.(25 + $day).'T20:00:00-05:00',
        'endDate' => '2027-01-'.(25 + $day).'T22:00:00-05:00',
        'location' => $agendaPlace, 'image' => null, 'offers' => null];
}
$cinemaHome = '<html><script type="application/ld+json">'
    .json_encode($agendaPlace, JSON_THROW_ON_ERROR).'</script><a href="/programm">Programm</a></html>';
$cinemaCalendar = '<html><script type="application/ld+json">'
    .json_encode($cinemaRows, JSON_THROW_ON_ERROR).'</script></html>';
Http::swap(new Factory);
Http::preventStrayRequests();
Http::fake(fn ($request) => Http::response(parse_url($request->url(), PHP_URL_PATH) === '/programm'
    ? $cinemaCalendar : $cinemaHome));
$cinemaProof = app(App\Services\EventSources\VenueCalendarVerifier::class)->verify($cinemaVenue, microtime(true) + 15, true);
$assert($cinemaProof['definition']['format'] === 'venue-jsonld-calendar'
    && $cinemaProof['definition']['url'] === 'https://cinema-programm.example.com/programm'
    && count($cinemaProof['rows']) === 2,
    'A German Programm page with distinct venue-bound screenings was not verified as a repeatable calendar.');
$linkedHomeVenue = [...$agendaVenue, 'id' => 'Q992', 'website' => 'https://linked-home.example.com'];
$linkedHome = '<html><script type="application/ld+json">'
    .json_encode($agendaPlace, JSON_THROW_ON_ERROR).'</script>'
    .'<a href="/events/">Events</a><a href="/shows/">Shows</a>'
    .'<a href="/agenda/">Agenda</a><a href="/calendar/">Calendar</a>'
    .'<a href="/event/first-show">First show</a><a href="/event/second-show">Second show</a></html>';
$linkedDetails = [];
foreach (['first-show', 'second-show'] as $day => $slug) {
    $url = 'https://linked-home.example.com/event/'.$slug;
    $linkedDetails['/event/'.$slug] = '<html><script type="application/ld+json">'
        .json_encode([...$announcement, '@id' => $url, 'url' => $url,
            'name' => 'Agenda Club '.ucwords(str_replace('-', ' ', $slug)),
            'startDate' => '2027-01-'.(24 + $day).'T20:00:00-05:00',
            'endDate' => '2027-01-'.(24 + $day).'T22:00:00-05:00',
            'location' => $agendaPlace, 'image' => null, 'offers' => null], JSON_THROW_ON_ERROR)
        .'</script></html>';
}
Http::swap(new Factory);
Http::preventStrayRequests();
Http::fake(fn ($request) => Http::response((parse_url($request->url(), PHP_URL_PATH) ?: '/') === '/'
    ? $linkedHome : ($linkedDetails[parse_url($request->url(), PHP_URL_PATH)] ?? '<html></html>')));
$linkedHomeProof = app(App\Services\EventSources\VenueCalendarVerifier::class)->verify(
    $linkedHomeVenue, microtime(true) + 15, true);
$assert($linkedHomeProof['definition']['format'] === 'venue-index-jsonld'
    && $linkedHomeProof['definition']['url'] === $linkedHomeVenue['website']
    && count($linkedHomeProof['rows']) === 1,
    'Homepage show details were starved behind generic calendar navigation links.');
$gigsVenue = [...$agendaVenue, 'id' => 'Q9911', 'website' => 'https://venue-gigs.example.com/'];
$gigsHome = '<html><script type="application/ld+json">'.json_encode($agendaPlace, JSON_THROW_ON_ERROR)
    .'</script><a href="/gigs/past-one">Past</a><a href="/gigs/past-two">Past</a>'
    .'<a href="/gigs/past-three">Past</a><a href="/gigs/past-four">Past</a></html>';
$gigsIndex = '<html><script type="application/ld+json">'.json_encode($agendaPlace, JSON_THROW_ON_ERROR)
    .'</script><a href="/gigs/future-one">One</a><a href="/gigs/future-two">Two</a></html>';
$gigsDetails = [];
foreach (['future-one', 'future-two'] as $day => $slug) {
    $url = 'https://venue-gigs.example.com/gigs/'.$slug;
    $gigsDetails['/gigs/'.$slug] = '<html><script type="application/ld+json">'
        .json_encode([...$announcement, '@id' => $url, 'url' => $url,
            'name' => 'Agenda Club '.ucwords(str_replace('-', ' ', $slug)),
            'startDate' => '2027-01-'.(24 + $day).'T20:00:00-05:00',
            'endDate' => '2027-01-'.(24 + $day).'T22:00:00-05:00',
            'location' => $agendaPlace, 'image' => null, 'offers' => null], JSON_THROW_ON_ERROR)
        .'</script></html>';
}
Http::swap(new Factory);
Http::preventStrayRequests();
Http::fake(fn ($request) => Http::response(match (parse_url($request->url(), PHP_URL_PATH)) {
    '/gigs' => $gigsIndex,
    '/gigs/future-one', '/gigs/future-two' => $gigsDetails[parse_url($request->url(), PHP_URL_PATH)],
    default => $gigsHome,
}));
$gigsProof = app(App\Services\EventSources\VenueCalendarVerifier::class)->verify(
    $gigsVenue, microtime(true) + 15, true);
$assert($gigsProof['definition']['format'] === 'venue-index-jsonld'
    && $gigsProof['definition']['url'] === 'https://venue-gigs.example.com/gigs'
    && count($gigsProof['rows']) === 1,
    'A linked homepage with older gig details starved its official /gigs calendar.');
$eventsAndShowsVenue = [...$agendaVenue, 'id' => 'Q9912', 'website' => 'https://venue-shows.example.com/'];
$eventsAndShowsHome = '<html><script type="application/ld+json">'.json_encode($agendaPlace, JSON_THROW_ON_ERROR)
    .'</script><a href="/eventsandshows">What is on</a></html>';
$eventsAndShowsIndex = '<html><script type="application/ld+json">'.json_encode($agendaPlace, JSON_THROW_ON_ERROR)
    .'</script><a href="/eventsandshows/first-show">First</a><a href="/eventsandshows/second-show">Second</a></html>';
$eventsAndShowsDetails = [];
foreach (['first-show', 'second-show'] as $day => $slug) {
    $url = 'https://venue-shows.example.com/eventsandshows/'.$slug;
    $eventsAndShowsDetails['/eventsandshows/'.$slug] = '<html><script type="application/ld+json">'
        .json_encode([...$announcement, '@id' => $url, 'url' => $url,
            'name' => 'Agenda Club '.ucwords(str_replace('-', ' ', $slug)),
            'startDate' => '2027-01-'.(24 + $day).'T20:00:00-05:00',
            'endDate' => '2027-01-'.(24 + $day).'T22:00:00-05:00',
            'location' => $agendaPlace, 'image' => null, 'offers' => null], JSON_THROW_ON_ERROR)
        .'</script></html>';
}
Http::swap(new Factory);
Http::preventStrayRequests();
Http::fake(fn ($request) => Http::response(match (parse_url($request->url(), PHP_URL_PATH) ?: '/') {
    '/eventsandshows' => $eventsAndShowsIndex,
    '/eventsandshows/first-show', '/eventsandshows/second-show' => $eventsAndShowsDetails[parse_url($request->url(), PHP_URL_PATH)],
    default => $eventsAndShowsHome,
}));
$eventsAndShowsProof = app(App\Services\EventSources\VenueCalendarVerifier::class)->verify(
    $eventsAndShowsVenue, microtime(true) + 15, true);
$assert($eventsAndShowsProof['definition']['format'] === 'venue-index-jsonld'
    && $eventsAndShowsProof['definition']['url'] === 'https://venue-shows.example.com/eventsandshows'
    && count($eventsAndShowsProof['rows']) === 1,
    'An official eventsandshows index failed to lead to its future venue-bound detail pages.');
$navVenue = [...$agendaVenue, 'id' => 'Q9913', 'website' => 'https://venue-nav.example.com/'];
$navHome = '<html><script type="application/ld+json">'.json_encode($agendaPlace, JSON_THROW_ON_ERROR)
    .'</script><a href="/events/">Events</a></html>';
$navIndex = '<html><a href="/events/membership/">Membership</a>'
    .'<a href="/events/season-tickets/">Season tickets</a><a href="/events/gift-cards/">Gift cards</a>'
    .'<a href="/events/group-sales/">Group sales</a>'
    .'<a href="/events/future-one/">First show</a><a href="/events/future-two/">Second show</a></html>';
$navDetails = [];
foreach (['future-one', 'future-two'] as $day => $slug) {
    $url = 'https://venue-nav.example.com/events/'.$slug.'/';
    $navDetails['/events/'.$slug.'/'] = '<html><script type="application/ld+json">'
        .json_encode([...$announcement, '@id' => $url, 'url' => $url,
            'name' => 'Agenda Club '.ucwords(str_replace('-', ' ', $slug)),
            'startDate' => '2027-01-'.(26 + $day).'T20:00:00-05:00',
            'endDate' => '2027-01-'.(26 + $day).'T22:00:00-05:00',
            'location' => $agendaPlace, 'image' => null, 'offers' => null], JSON_THROW_ON_ERROR)
        .'</script></html>';
}
$navLinks = app(App\Services\EventSources\VenueCalendarIndex::class)->details(
    $navIndex, 'https://venue-nav.example.com/events/', 'venue-nav.example.com');
$assert($navLinks === ['https://venue-nav.example.com/events/future-one/',
    'https://venue-nav.example.com/events/future-two/'],
    'Calendar sales and navigation links displaced official show details.');
Http::swap(new Factory);
Http::preventStrayRequests();
Http::fake(fn ($request) => Http::response(match (parse_url($request->url(), PHP_URL_PATH) ?: '/') {
    '/events/' => $navIndex,
    '/events/future-one/', '/events/future-two/' => $navDetails[parse_url($request->url(), PHP_URL_PATH)],
    default => $navHome,
}));
$navProof = app(App\Services\EventSources\VenueCalendarVerifier::class)->verify(
    $navVenue, microtime(true) + 15, true);
$assert($navProof['definition']['format'] === 'venue-index-jsonld'
    && $navProof['definition']['url'] === 'https://venue-nav.example.com/events/'
    && $navProof['rows'][0]['source_url'] === 'https://venue-nav.example.com/events/future-one/',
    'Official show details were starved by preceding sales and navigation links.');
$wixVenue = [...$agendaVenue, 'id' => 'Q991', 'website' => 'https://wix-calendar.example.com/'];
$wixHome = '<html><script type="application/ld+json">'.json_encode($agendaPlace, JSON_THROW_ON_ERROR)
    .'</script><a href="/event-details/first-show">First</a>'
    .'<a href="/event-details/second-show">Second</a></html>';
$wixDetailUrl = 'https://wix-calendar.example.com/event-details/first-show';
$wixEvent = [...$announcement, '@id' => null, 'url' => null,
    'name' => 'Agenda Club First Show', 'location' => $agendaPlace,
    'startDate' => '2027-01-27T20:00:00-05:00',
    'endDate' => '2027-01-27T22:00:00-05:00', 'image' => null, 'offers' => null];
$wixDetail = '<html><script type="application/ld+json">'
    .json_encode($wixEvent, JSON_THROW_ON_ERROR).'</script></html>';
Http::swap(new Factory);
Http::preventStrayRequests();
Http::fake(fn ($request) => Http::response(match (parse_url($request->url(), PHP_URL_PATH)) {
    '/event-details/first-show' => $wixDetail, default => $wixHome,
}));
$wixProof = app(App\Services\EventSources\VenueCalendarVerifier::class)->verify(
    $wixVenue, microtime(true) + 15, true);
$assert($wixProof['definition']['format'] === 'venue-index-jsonld'
    && $wixProof['definition']['url'] === $wixVenue['website']
    && $wixProof['rows'][0]['source_url'] === $wixDetailUrl,
    'Official /event-details/ show pages were missed as linked, venue-bound announcements.');
$piecesVenue = [...$agendaVenue, 'id' => 'Q990', 'website' => 'https://theatre-pieces.example.com/'];
$piecesHome = '<html><script type="application/ld+json">'.json_encode($agendaPlace, JSON_THROW_ON_ERROR)
    .'</script><a href="/pieces/first-show/">First</a><a href="/pieces/second-show/">Second</a></html>';
$piecesDetailUrl = 'https://theatre-pieces.example.com/pieces/first-show/';
$piecesDetail = '<html><script type="application/ld+json">'
    .json_encode([...$wixEvent, '@id' => $piecesDetailUrl, 'url' => $piecesDetailUrl], JSON_THROW_ON_ERROR)
    .'</script></html>';
Http::swap(new Factory);
Http::preventStrayRequests();
Http::fake(fn ($request) => Http::response(match (parse_url($request->url(), PHP_URL_PATH)) {
    '/pieces/first-show/' => $piecesDetail, default => $piecesHome,
}));
$piecesProof = app(App\Services\EventSources\VenueCalendarVerifier::class)->verify(
    $piecesVenue, microtime(true) + 15, true);
$assert($piecesProof['definition']['format'] === 'venue-index-jsonld'
    && $piecesProof['definition']['url'] === $piecesVenue['website']
    && $piecesProof['rows'][0]['source_url'] === $piecesDetailUrl,
    'A linked official /pieces/ show was not verified as a refreshing venue calendar.');
$venueHub = [...$agendaVenue, 'id' => 'Q989', 'website' => 'https://venue-hub.example.com/venues/agenda-club/'];
$hubHome = '<html><script type="application/ld+json">'.json_encode($agendaPlace, JSON_THROW_ON_ERROR)
    .'</script><a href="/venues/agenda-club/whats-on/">What is on</a></html>';
$hubIndex = '<html><a href="/whats-on/productions/first-show">First</a>'
    .'<a href="/whats-on/productions/second-show">Second</a></html>';
$hubDetailUrl = 'https://venue-hub.example.com/whats-on/productions/first-show';
$hubDetail = '<html><script type="application/ld+json">'
    .json_encode([...$wixEvent, '@id' => $hubDetailUrl, 'url' => $hubDetailUrl], JSON_THROW_ON_ERROR)
    .'</script></html>';
Http::swap(new Factory);
Http::preventStrayRequests();
Http::fake(fn ($request) => Http::response(match (parse_url($request->url(), PHP_URL_PATH)) {
    '/venues/agenda-club/whats-on/' => $hubIndex,
    '/whats-on/productions/first-show' => $hubDetail,
    default => $hubHome,
}));
$hubProof = app(App\Services\EventSources\VenueCalendarVerifier::class)->verify(
    $venueHub, microtime(true) + 15, true);
$assert($hubProof['definition']['format'] === 'venue-index-jsonld'
    && $hubProof['definition']['url'] === 'https://venue-hub.example.com/venues/agenda-club/whats-on/'
    && $hubProof['rows'][0]['source_url'] === $hubDetailUrl,
    'A venue-specific calendar did not verify its linked production page.');
$manyEvents = [];
for ($number = 0; $number < 201; $number++) {
    $url = 'https://linked-home.example.com/event/other-'.$number;
    $manyEvents[] = [...$announcement, '@id' => $url, 'url' => $url,
        'name' => 'Unrelated show '.$number, 'location' => $agendaPlace];
}
$detailUrl = 'https://linked-home.example.com/event/first-show';
foreach ([24, 25] as $day) {
    $manyEvents[] = [...$announcement, '@id' => $detailUrl, 'url' => $detailUrl,
        'name' => 'Agenda Club First Show', 'location' => $agendaPlace,
        'startDate' => '2027-01-'.$day.'T20:00:00-05:00',
        'endDate' => '2027-01-'.$day.'T22:00:00-05:00'];
}
$largeDetail = '<html><script type="application/ld+json">'
    .json_encode($manyEvents, JSON_THROW_ON_ERROR).'</script></html>';
$detailRows = app(App\Services\EventSources\EventFeedParser::class)->parse(
    $largeDetail, 'jsonld', $detailUrl, ['only_source_url' => $detailUrl]);
$assert(count($detailRows) === 2 && count(array_unique(array_column($detailRows, 'id'))) === 2,
    'A linked show detail did not exclude the sitewide list and distinguish its dated occurrences.');
try {
    app(App\Services\EventSources\EventFeedParser::class)->parse($largeDetail, 'jsonld', $detailUrl);
    $assert(false, 'An unscoped sitewide Event list bypassed the per-page limit.');
} catch (RuntimeException $exception) {
    $assert(str_contains($exception->getMessage(), '200 event limit'),
        'The unscoped Event list failed for an unexpected reason.');
}
$italianVenue = [...$agendaVenue, 'id' => 'Q987',
    'website' => 'https://italian-programme.example.com/programmazione/tutto/'];
$italianRows = [];
$italianLinks = '';
foreach (['first-performance', 'second-performance'] as $day => $slug) {
    $url = 'https://italian-programme.example.com/eventi/'.$slug.'/';
    $italianLinks .= '<a href="/eventi/'.$slug.'/">'.ucwords(str_replace('-', ' ', $slug)).'</a>';
    $italianRows[] = [...$announcement, '@type' => 'TheaterEvent', '@id' => $url, 'url' => $url,
        'name' => 'Agenda Club '.ucwords(str_replace('-', ' ', $slug)),
        'startDate' => '2027-01-'.(22 + $day).'T20:00:00-05:00',
        'endDate' => '2027-01-'.(22 + $day).'T22:00:00-05:00',
        'location' => $agendaPlace, 'image' => null, 'offers' => null];
}
$italianIndex = '<html><script type="application/ld+json">'.json_encode($agendaPlace, JSON_THROW_ON_ERROR)
    .'</script><script type="application/ld+json">'.json_encode($italianRows, JSON_THROW_ON_ERROR)
    .'</script>'.$italianLinks.'</html>';
Http::swap(new Factory);
Http::preventStrayRequests();
Http::fake(fn ($request) => Http::response(parse_url($request->url(), PHP_URL_PATH) === '/programmazione/tutto/'
    ? $italianIndex : '<html></html>'));
$italianProof = app(App\Services\EventSources\VenueCalendarVerifier::class)->verify(
    $italianVenue, microtime(true) + 15, true);
$assert($italianProof['definition']['format'] === 'venue-index-rows-jsonld'
    && $italianProof['definition']['url'] === $italianVenue['website']
    && count($italianProof['rows']) === 2,
    'A same-host Italian programme index with distinct venue-bound TheaterEvents was not verified.');
$localizedPathVenue = [...$agendaVenue, 'id' => 'Q986',
    'website' => 'https://localized-programme.example.com/pl/repertuar/'];
$localizedRows = [];
$localizedLinks = '';
foreach (['first-performance', 'second-performance'] as $day => $slug) {
    $url = 'https://localized-programme.example.com/pl/repertuar/'.$slug.'/';
    $localizedLinks .= '<a href="/pl/repertuar/'.$slug.'/">Performance</a>';
    $localizedRows[] = [...$announcement, '@id' => $url, 'url' => $url,
        'name' => 'Agenda Club '.ucwords(str_replace('-', ' ', $slug)),
        'startDate' => '2027-02-'.(20 + $day).'T20:00:00-05:00',
        'endDate' => '2027-02-'.(20 + $day).'T22:00:00-05:00',
        'location' => $agendaPlace, 'image' => null, 'offers' => null];
}
$localizedIndex = '<html><script type="application/ld+json">'.json_encode($agendaPlace, JSON_THROW_ON_ERROR)
    .'</script><script type="application/ld+json">'.json_encode($localizedRows, JSON_THROW_ON_ERROR)
    .'</script>'.$localizedLinks.'</html>';
Http::swap(new Factory);
Http::preventStrayRequests();
Http::fake(fn ($request) => Http::response(parse_url($request->url(), PHP_URL_PATH) === '/pl/repertuar/'
    ? $localizedIndex : '<html></html>'));
$localizedProof = app(App\Services\EventSources\VenueCalendarVerifier::class)->verify(
    $localizedPathVenue, microtime(true) + 15, true);
$assert($localizedProof['definition']['format'] === 'venue-index-rows-jsonld'
    && count($localizedProof['rows']) === 2,
    'A localized same-host programme path did not verify its distinct structured shows.');
Http::swap(new Factory);
Http::preventStrayRequests();
Http::fake(fn ($request) => Http::response(parse_url($request->url(), PHP_URL_PATH) === '/'
    ? $homeCalendar : '<html></html>'));
$homeKey = 'venue-q993-home-calendar';
DB::table('event_sources')->insert(['key' => $homeKey, 'name' => 'Agenda Club home calendar',
    'url' => $homeProof['definition']['url'], 'format' => $homeProof['definition']['format'], 'enabled' => true,
    'is_official' => true, 'auto_publish' => true, 'verified_at' => now(), 'discovery_status' => 'verified',
    'discovery_definition' => json_encode($homeProof['definition'], JSON_THROW_ON_ERROR),
    'verification_evidence' => json_encode($homeProof['evidence'], JSON_THROW_ON_ERROR),
    'discovery_signature' => app(DiscoveredSourceTrust::class)->signature($homeProof['definition'], $homeProof['evidence']),
    'created_at' => now(), 'updated_at' => now()]);
$homeExit = Artisan::call('events:refresh-sources', ['--source' => $homeKey]);
$homeCount = DB::table('event_source_records')->where('event_source_id',
    DB::table('event_sources')->where('key', $homeKey)->value('id'))->count();
$assert($homeExit === 0 && $homeCount === 2 && app(ConfiguredEventSources::class)->definition($homeKey)['format'] === 'venue-jsonld-calendar',
    'The signed JSON-LD homepage calendar did not refresh its two distinct shows.');
$homeSuccess = DB::table('event_sources')->where('key', $homeKey)->value('last_succeeded_at');
$emptyHomeCalendar = '<html><script type="application/ld+json">'
    .json_encode($agendaPlace, JSON_THROW_ON_ERROR).'</script></html>';
Http::swap(new Factory);
Http::preventStrayRequests();
Http::fake(fn ($request) => Http::response(parse_url($request->url(), PHP_URL_PATH) === '/'
    ? $emptyHomeCalendar : '<html></html>'));
Artisan::call('events:refresh-sources', ['--source' => $homeKey]);
$emptyHomeSource = DB::table('event_sources')->where('key', $homeKey)->first();
$assert($emptyHomeSource->last_succeeded_at === $homeSuccess
    && str_contains((string) $emptyHomeSource->last_error, 'No verified current event survived')
    && DB::table('event_source_records')->where('event_source_id', $emptyHomeSource->id)->count() === 2,
    'An empty repeatable calendar was marked healthy or removed previously verified events.');
Http::swap(new Factory);
Http::preventStrayRequests();
$oneShowCalendar = str_replace(json_encode($homeEvents, JSON_THROW_ON_ERROR),
    json_encode([$homeEvents[0], [...$homeEvents[0], 'startDate' => '2027-01-22T20:00:00-05:00',
        'endDate' => '2027-01-22T22:00:00-05:00']], JSON_THROW_ON_ERROR), $homeCalendar);
Http::fake(fn ($request) => Http::response(parse_url($request->url(), PHP_URL_PATH) === '/'
    ? $oneShowCalendar : '<html></html>'));
try {
    $oneShow = app(App\Services\EventSources\VenueCalendarVerifier::class)->verify($homeVenue, microtime(true) + 12, true);
    $assert(false, 'One show on multiple dates was counted as a repeatable calendar.');
} catch (RuntimeException $exception) {
    $assert(str_contains($exception->getMessage(), 'No complete, upcoming'),
        'One-show calendar was held for an unexpected reason.');
}
$addressVenue = ['id' => 'Q996', 'name' => 'Grand Theatre', 'aliases' => [],
    'website' => 'https://grand.example.com/', 'country_code' => 'NL', 'country_name' => 'Netherlands',
    'latitude' => 53.21818, 'longitude' => 6.56868];
$addressHome = '<html><head><title>Grand Theatre Groningen</title></head><body>'
    .'<footer><span>Adres Grote Markt 35</span><br><span>9711 LV Groningen</span></footer></body></html>';
$reverseAddress = ['results' => [['country_code' => 'nl', 'city' => 'Groningen', 'postcode' => '9711 LV',
    'street' => 'Grote Markt', 'housenumber' => '35', 'lat' => 53.21818, 'lon' => 6.56868,
    'distance' => 11.3, 'result_type' => 'amenity']]];
Cache::forget('events:verified-venue-address:v1:'.hash('sha256', sprintf('%.5f,%.5f', 53.21818, 6.56868)));
Http::swap(new Factory);
Http::preventStrayRequests();
Http::fake(fn () => Http::response($reverseAddress));
$addressVerifier = app(App\Services\EventSources\VerifiedVenueAddress::class);
$addressProof = $addressVerifier->resolve($addressHome, $addressVenue,
    'https://grand.example.com/', microtime(true) + 12);
$assert(($addressProof['city'] ?? null) === 'Groningen'
    && ($addressProof['address_provider'] ?? null) === 'geoapify-reverse-v1'
    && ($addressProof['verified_address']['street'] ?? null) === 'Grote Markt'
    && ($addressProof['verified_address']['housenumber'] ?? null) === '35'
    && ($addressProof['verified_address']['postcode'] ?? null) === '9711 LV'
    && ($addressProof['document_url'] ?? null) === 'https://grand.example.com/',
    'A publisher name and rendered address were not independently corroborated.');
$theaterVenue = ['id' => 'Q9999', 'name' => 'Lyric Theater', 'aliases' => [],
    'website' => 'https://lyric.example.com/', 'country_code' => 'US', 'country_name' => 'United States',
    'latitude' => 33.5151, 'longitude' => -86.8025];
$theatrePage = '<html><head><title>Contact Us - The Lyric Theatre</title></head><body>'
    .'<footer>1800 Third Avenue North, Birmingham, AL 35203</footer></body></html>';
$theatreReverse = ['results' => [['country_code' => 'us', 'city' => 'Birmingham', 'postcode' => '35203',
    'street' => 'Third Avenue North', 'housenumber' => '1800', 'lat' => 33.5151, 'lon' => -86.8025,
    'distance' => 12, 'result_type' => 'building']]];
Cache::forget('events:verified-venue-address:v1:'.hash('sha256', sprintf('%.5f,%.5f', 33.5151, -86.8025)));
Http::swap(new Factory);
Http::preventStrayRequests();
Http::fake(fn () => Http::response($theatreReverse));
$theatreProof = $addressVerifier->resolve($theatrePage, $theaterVenue,
    $theaterVenue['website'], microtime(true) + 12);
$assert(($theatreProof['verified_address']['housenumber'] ?? null) === '1800'
    && ($theatreProof['verified_address']['postcode'] ?? null) === '35203',
    'Theater/theatre spelling kept an otherwise fully corroborated venue on hold.');
$assert($addressVerifier->resolve(str_replace('1800 Third', '1801 Third', $theatrePage),
    $theaterVenue, $theaterVenue['website'], microtime(true) + 12) === null
    && $addressVerifier->lastRejectionReason() === 'address_field_mismatch_housenumber',
    'Theater/theatre spelling bypassed the independent house-number check.');
$movedVenue = [...$addressVenue, 'id' => 'Q997', 'website' => 'https://old-grand.example.com/'];
$movedPlace = ['@type' => 'MusicVenue', 'name' => 'Grand Theatre',
    'address' => ['@type' => 'PostalAddress', 'addressCountry' => 'NL',
        'addressLocality' => 'Groningen', 'streetAddress' => 'Grote Markt 35'],
    'geo' => ['@type' => 'GeoCoordinates', 'latitude' => 53.21818, 'longitude' => 6.56868]];
$movedShows = [];
foreach (['first', 'second'] as $day => $slug) {
    $movedShows[] = [...$announcement, '@id' => 'https://new-grand.example.com/events/'.$slug,
        'url' => 'https://new-grand.example.com/events/'.$slug,
        'name' => 'Grand Theatre '.ucfirst($slug).' Show',
        'startDate' => '2027-02-'.(12 + $day).'T20:00:00+01:00',
        'endDate' => '2027-02-'.(12 + $day).'T22:00:00+01:00',
        'location' => $movedPlace, 'image' => null, 'offers' => null];
}
$movedHome = str_replace('</body>', '<script type="application/ld+json">'
    .json_encode($movedPlace, JSON_THROW_ON_ERROR).'</script><script type="application/ld+json">'
    .json_encode($movedShows, JSON_THROW_ON_ERROR).'</script></body>', $addressHome);
$moveFetcher = new class($movedHome) extends App\Services\EventSources\EventSourceFetcher {
    public array $requests = [];
    public int $status = 301;
    public string $target = 'https://new-grand.example.com/';
    public ?string $secondTarget = null;
    public function __construct(public string $body) {}
    public function fetch(array $definition): string {
        $this->requests[] = $definition['url'];
        if ($definition['url'] === 'https://old-grand.example.com/') {
            throw new App\Services\EventSources\SourceRedirect($this->status, $this->target);
        }
        if ($this->secondTarget !== null) {
            throw new App\Services\EventSources\SourceRedirect(301, $this->secondTarget);
        }

        return $this->body;
    }
};
$makeMoveVerifier = static fn () => new App\Services\EventSources\VenueCalendarVerifier(
    $moveFetcher, app(App\Services\EventSources\EventFeedParser::class),
    app(App\Services\EventSources\SourceUrlPolicy::class), $dns,
    app(App\Services\EventSources\AnnouncedEventNormalizer::class),
    app(App\Services\EventSources\VenueCalendarIndex::class),
    app(App\Services\EventSources\VerifiedTribeRestUpgrade::class));
$moveResult = $makeMoveVerifier()->verify($movedVenue, microtime(true) + 15, true);
$assert($moveResult['definition']['format'] === 'venue-jsonld-calendar'
    && $moveResult['definition']['allowed_hosts'] === ['new-grand.example.com']
    && count($moveResult['rows']) === 2
    && ($moveResult['evidence']['official_host_move']['status'] ?? null) === 301
    && isset($moveResult['evidence']['identity']['verified_address']),
    'A permanent official host move with independent address and future events was not verified.');
$moveFetcher->requests = [];
$moveFetcher->body = str_replace('Grote Markt 35', 'Grote Markt 36', $movedHome);
try {
    $makeMoveVerifier()->verify($movedVenue, microtime(true) + 15, true);
    $assert(false, 'A moved host with a conflicting venue address was admitted.');
} catch (RuntimeException $exception) {
    $assert(str_contains($exception->getMessage(), 'independent venue address verification'),
        'A moved host without independent address proof failed for the wrong reason.');
}
$moveFetcher->body = $movedHome;
$moveFetcher->requests = [];
$moveFetcher->status = 302;
try {
    $makeMoveVerifier()->verify($movedVenue, microtime(true) + 8, true);
    $assert(false, 'A temporary off-host redirect became a trusted venue source.');
} catch (RuntimeException $exception) {
    $assert(str_contains($exception->getMessage(), 'leaves the claimed official host')
        && $moveFetcher->requests === ['https://old-grand.example.com/'],
        'A temporary off-host redirect was followed.');
}
$moveFetcher->status = 301;
$moveFetcher->target = 'https://private.example.com/';
$moveFetcher->requests = [];
try {
    $makeMoveVerifier()->verify($movedVenue, microtime(true) + 8, true);
    $assert(false, 'An internal redirected host was fetched.');
} catch (RuntimeException $exception) {
    $assert($moveFetcher->requests === ['https://old-grand.example.com/'],
        'A redirected private host passed public DNS verification.');
}
$moveFetcher->target = 'https://new-grand.example.com/';
$moveFetcher->secondTarget = 'https://third.example.com/';
$moveFetcher->requests = [];
try {
    $makeMoveVerifier()->verify($movedVenue, microtime(true) + 8, true);
    $assert(false, 'A second off-host redirect was followed.');
} catch (RuntimeException $exception) {
    $assert(str_contains($exception->getMessage(), 'leaves the claimed official host')
        && $moveFetcher->requests === ['https://old-grand.example.com/', 'https://new-grand.example.com/'],
        'A second off-host redirect escaped the one-move policy.');
}
$operatorPage = '<html><head><title>Operator visitor information</title></head><body>'
    .'<h1>Grand Theatre</h1><address>Grote Markt 35, 9711 LV Groningen</address></body></html>';
$operatorProof = $addressVerifier->resolve($operatorPage, $addressVenue,
    'https://grand.example.com/grand-theatre/', microtime(true) + 12);
$assert(($operatorProof['verified_address']['housenumber'] ?? null) === '35'
    && ($operatorProof['document_url'] ?? null) === 'https://grand.example.com/grand-theatre/',
    'An exact venue heading on an operator page did not retain independent full-address proof.');
$assert($addressVerifier->resolve(str_replace('<h1>Grand Theatre</h1>', '<h1>Another Hall</h1>', $operatorPage),
    $addressVenue, 'https://grand.example.com/grand-theatre/', microtime(true) + 12) === null,
    'A different venue heading on an operator page was accepted as identity proof.');
$assert($addressVerifier->resolve(str_replace('Grote Markt 35', 'Grote Markt 36', $operatorPage),
    $addressVenue, 'https://grand.example.com/grand-theatre/', microtime(true) + 12) === null,
    'An exact venue heading bypassed a conflicting street number.');
$shortStreetVenue = ['name' => 'Akron Civic Theatre', 'aliases' => [], 'country_code' => 'US',
    'country_name' => 'United States', 'latitude' => 41.08081, 'longitude' => -81.51801];
$shortStreetMap = ['results' => [['name' => 'Akron Civic Theatre', 'country_code' => 'us',
    'city' => 'Akron', 'postcode' => '44308', 'street' => 'South Main Street',
    'housenumber' => '182', 'lat' => 41.08081, 'lon' => -81.51801,
    'distance' => 12, 'result_type' => 'amenity']]];
Cache::forget('events:verified-venue-address:v1:'.hash('sha256', sprintf('%.5f,%.5f',
    $shortStreetVenue['latitude'], $shortStreetVenue['longitude'])));
Http::swap(new Factory);
Http::preventStrayRequests();
Http::fake(fn () => Http::response($shortStreetMap));
$shortStreetBody = '<html><head><title>Contact Us | Akron Civic Theatre</title></head>'
    .'<body><address>Akron Civic Theatre, 182 S Main St., Akron, Ohio 44308</address></body></html>';
$shortStreetProof = $addressVerifier->resolve($shortStreetBody, $shortStreetVenue,
    'https://akroncivic.example.com/contact-us/', microtime(true) + 12);
$assert(($shortStreetProof['verified_address']['street'] ?? null) === 'South Main Street',
    'A publisher street abbreviation did not match the independent full street name.');
$assert($addressVerifier->resolve(str_replace('S Main St.', 'N Main St.', $shortStreetBody),
    $shortStreetVenue, 'https://akroncivic.example.com/contact-us/', microtime(true) + 12) === null,
    'A conflicting street direction passed independent address proof.');
$assert($addressVerifier->resolve(str_replace('S Main St.', 'S Main Rd.', $shortStreetBody),
    $shortStreetVenue, 'https://akroncivic.example.com/contact-us/', microtime(true) + 12) === null,
    'A conflicting street type passed independent address proof.');
$assert($addressVerifier->resolve(str_replace('44308', '44309', $shortStreetBody),
    $shortStreetVenue, 'https://akroncivic.example.com/contact-us/', microtime(true) + 12) === null,
    'A street abbreviation weakened the required exact postcode.');
$casaVenue = ['name' => 'Casa da Música', 'aliases' => [], 'country_code' => 'PT',
    'country_name' => 'Portugal', 'latitude' => 41.15889, 'longitude' => -8.63071];
$casaMap = ['name' => 'Casa da Música', 'country_code' => 'pt', 'city' => 'Porto',
    'postcode' => '4149-071', 'street' => 'Avenida da Boavista', 'housenumber' => '604-610',
    'lat' => 41.15889, 'lon' => -8.63071, 'distance' => 12, 'result_type' => 'amenity'];
$casaCache = 'events:verified-venue-address:v1:'.hash('sha256', sprintf('%.5f,%.5f',
    $casaVenue['latitude'], $casaVenue['longitude']));
Cache::put($casaCache, $casaMap, now()->addMinute());
$casaBody = '<html><head><title>Contactos - Casa da Música</title></head><body>'
    .'<address>Casa da Música, Av. da Boavista, 604-610 4149-071 Porto</address></body></html>';
$casaProof = $addressVerifier->resolve($casaBody, $casaVenue,
    'https://casadamusica.com/informacoes/contactos/', microtime(true) + 12);
$assert(($casaProof['verified_address']['street'] ?? null) === 'Avenida da Boavista',
    'The official Casa da Música Av. address did not match the full mapped Avenida.');
Cache::put($casaCache, [...$casaMap, 'street' => 'Av. da Boavista'], now()->addMinute());
$assert($addressVerifier->resolve(str_replace('Av. da Boavista', 'Avenida da Boavista', $casaBody), $casaVenue,
    'https://casadamusica.com/informacoes/contactos/', microtime(true) + 12) !== null,
    'The full official Avenida did not match a mapped Av. street.');
Cache::put($casaCache, $casaMap, now()->addMinute());
$assert($addressVerifier->resolve(str_replace('604-610', '605-610', $casaBody), $casaVenue,
    'https://casadamusica.com/informacoes/contactos/', microtime(true) + 12) === null,
    'The Portuguese street abbreviation weakened the exact house-number check.');
$assert($addressVerifier->resolve(str_replace('4149-071', '4149-072', $casaBody), $casaVenue,
    'https://casadamusica.com/informacoes/contactos/', microtime(true) + 12) === null,
    'The Portuguese street abbreviation weakened the exact postcode check.');
$assert($addressVerifier->resolve(str_replace('Contactos - Casa da Música', 'Contactos - Another Venue', $casaBody),
    $casaVenue, 'https://casadamusica.com/informacoes/contactos/', microtime(true) + 12) === null,
    'A Portuguese address without the publisher venue name passed corroboration.');
$casinoVenue = ['name' => 'Casino Figueira', 'aliases' => [], 'country_code' => 'PT',
    'country_name' => 'Portugal', 'latitude' => 40.15019, 'longitude' => -8.86374];
$casinoMap = ['name' => 'Casino Figueira', 'country_code' => 'pt', 'city' => 'Figueira da Foz',
    'postcode' => '3080-153', 'street' => 'Rua Doutor Calado', 'housenumber' => '1',
    'lat' => 40.15019, 'lon' => -8.86374, 'distance' => 10, 'result_type' => 'amenity'];
$casinoCache = 'events:verified-venue-address:v1:'.hash('sha256', sprintf('%.5f,%.5f',
    $casinoVenue['latitude'], $casinoVenue['longitude']));
Cache::put($casinoCache, $casinoMap, now()->addMinute());
$casinoBody = '<html><head><title>Contactos - Casino Figueira</title></head><body>'
    .'<address>Casino Figueira, Rua Dr. Calado, 1 3080-153 Figueira da Foz</address></body></html>';
$casinoProof = $addressVerifier->resolve($casinoBody, $casinoVenue,
    'https://www.casinofigueira.pt/contactos/', microtime(true) + 12);
$assert(($casinoProof['verified_address']['street'] ?? null) === 'Rua Doutor Calado',
    'The official Casino Figueira Dr. address did not match the full mapped Doutor.');
$assert($addressVerifier->resolve(str_replace('Rua Dr. Calado', 'Rua Doutor Calado', $casinoBody), $casinoVenue,
    'https://www.casinofigueira.pt/contactos/', microtime(true) + 12) !== null,
    'The full Portuguese street form should remain valid.');
Cache::put($casinoCache, [...$casinoMap, 'street' => 'Rua Dr. Calado'], now()->addMinute());
$assert($addressVerifier->resolve(str_replace('Rua Dr. Calado', 'Rua Doutor Calado', $casinoBody), $casinoVenue,
    'https://www.casinofigueira.pt/contactos/', microtime(true) + 12) !== null,
    'The full official Doutor did not match a mapped Dr. street.');
Cache::put($casinoCache, $casinoMap, now()->addMinute());
$assert($addressVerifier->resolve(str_replace('Calado, 1', 'Calado, 2', $casinoBody), $casinoVenue,
    'https://www.casinofigueira.pt/contactos/', microtime(true) + 12) === null,
    'The Portuguese Dr. abbreviation weakened the exact house-number check.');
$assert($addressVerifier->resolve(str_replace('3080-153', '3080-154', $casinoBody), $casinoVenue,
    'https://www.casinofigueira.pt/contactos/', microtime(true) + 12) === null,
    'The Portuguese Dr. abbreviation weakened the exact postcode check.');
Cache::forget($casaCache);
Cache::forget($casinoCache);
$forwardVenue = ['name' => 'White Rock Theatre', 'aliases' => [], 'country_code' => 'GB',
    'country_name' => 'United Kingdom', 'latitude' => 50.85417, 'longitude' => 0.57227];
$forwardBody = '<html><head><title>Contact Us | White Rock Theatre</title></head>'
    .'<body><address>White Rock Theatre, White Rock, Hastings TN34 1JX</address></body></html>';
$nearbyAddress = ['results' => [['name' => 'Nearby Hotel', 'country_code' => 'gb', 'city' => 'Hastings',
    'postcode' => 'TN34 1JU', 'street' => 'White Rock', 'housenumber' => '12',
    'lat' => 50.85417, 'lon' => 0.57227, 'distance' => 9, 'result_type' => 'amenity']]];
$exactForward = ['results' => [['name' => 'White Rock Theatre', 'country_code' => 'gb',
    'city' => 'Hastings', 'postcode' => 'TN34 1JX', 'lat' => 50.85418,
    'lon' => 0.57228, 'result_type' => 'amenity']]];
$forwardCache = 'events:verified-venue-forward:v1:'.hash('sha256',
    App\Services\EventSources\VerifiedVenueIdentity::name($forwardVenue['name']).sprintf('%.5f,%.5f',
        $forwardVenue['latitude'], $forwardVenue['longitude']));
Cache::forget($forwardCache);
Cache::forget('events:verified-venue-address:v1:'.hash('sha256', sprintf('%.5f,%.5f',
    $forwardVenue['latitude'], $forwardVenue['longitude'])));
Http::swap(new Factory);
Http::preventStrayRequests();
Http::fake(fn ($request) => Http::response(str_contains($request->url(), '/geocode/search')
    ? $exactForward : $nearbyAddress));
$forwardProof = $addressVerifier->resolve($forwardBody, $forwardVenue,
    'https://whiterocktheatre.example.com/contact-us/', microtime(true) + 12);
$assert(($forwardProof['address_provider'] ?? null) === 'geoapify-forward-exact-v1'
    && ($forwardProof['city'] ?? null) === 'Hastings',
    'An exact nearby venue map result did not displace a neighbouring reverse-geocoded business.');
$unnamedReverseKey = 'events:verified-venue-address:v1:'.hash('sha256', sprintf('%.5f,%.5f',
    $forwardVenue['latitude'], $forwardVenue['longitude']));
Cache::put($unnamedReverseKey, [...$nearbyAddress['results'][0], 'name' => ''], now()->addMinute());
$assert(($addressVerifier->resolve($forwardBody, $forwardVenue,
    'https://whiterocktheatre.example.com/contact-us/', microtime(true) + 12)['address_provider'] ?? null)
    === 'geoapify-forward-exact-v1',
    'An unnamed reverse-geocoded street blocked an exact independently named venue on its official contact page.');
$assert($addressVerifier->resolve($forwardBody, $forwardVenue,
    'https://whiterocktheatre.example.com/events/', microtime(true) + 12) === null,
    'An unnamed reverse street allowed forward corroboration without an official contact page.');
$assert($addressVerifier->resolve(str_replace('TN34 1JX', 'TN34 1JU', $forwardBody), $forwardVenue,
    'https://whiterocktheatre.example.com/contact-us/', microtime(true) + 12) === null,
    'A publisher postcode conflicting with the exact venue map result passed corroboration.');
// Cached forward results must also undergo exact-name and distance checks.
Cache::put($forwardCache, [[...$exactForward['results'][0], 'name' => 'Nearby Hotel']], now()->addMinute());
$assert($addressVerifier->resolve($forwardBody, $forwardVenue,
    'https://whiterocktheatre.example.com/contact-us/', microtime(true) + 12) === null,
    'A nearby business with a different name passed the forward venue proof.');
Cache::put($forwardCache, [[...$exactForward['results'][0], 'lat' => 50.856]], now()->addMinute());
$assert($addressVerifier->resolve($forwardBody, $forwardVenue,
    'https://whiterocktheatre.example.com/contact-us/', microtime(true) + 12) === null,
    'An exact-name map result too far from the candidate coordinates passed corroboration.');
Cache::forget($forwardCache);
$assert($addressVerifier->resolve(str_replace('9711 LV', '9999 ZZ', $addressHome), $addressVenue,
    'https://grand.example.com/', microtime(true) + 12) === null,
    'A publisher with a conflicting postcode passed independent address corroboration.');
$assert($addressVerifier->resolve(str_replace('9711 LV Groningen', '9711 LV',
    str_replace('<body>', '<body><div>Groningen '.str_repeat('Other page content. ', 20).'</div>', $addressHome)), $addressVenue,
    'https://grand.example.com/', microtime(true) + 12) === null,
    'A city mentioned only in the title passed the compact address check.');
$assert($addressVerifier->resolve('<title>Unrelated company</title><body>Grote Markt 35 9711 LV Groningen</body>',
    $addressVenue, 'https://grand.example.com/', microtime(true) + 12) === null,
    'An address without the publisher venue name passed independent corroboration.');
$assert($addressVerifier->resolve('<title>Grand Theatre Groningen</title><body>'
    .'<script>Grote Markt 35 9711 LV Groningen</script></body>', $addressVenue,
    'https://grand.example.com/', microtime(true) + 12) === null,
    'An unrendered script address passed independent corroboration.');
$campusVenue = ['name' => 'Gulbenkian Theatre', 'aliases' => [], 'country_code' => 'GB',
    'country_name' => 'United Kingdom', 'latitude' => 51.298355, 'longitude' => 1.069402];
$campusBody = '<html><head><title>Contact - Gulbenkian</title></head><body>'
    .'<address>Gulbenkian, University of Kent, Canterbury, Kent CT2 7NB</address></body></html>';
$campusAddress = ['name' => 'Gulbenkian Theatre', 'country_code' => 'gb', 'city' => 'Canterbury',
    'postcode' => 'CT2 7NB', 'street' => 'Giles Lane', 'lat' => 51.2983775, 'lon' => 1.0693957,
    'distance' => 2.54, 'result_type' => 'amenity'];
$campusKey = 'events:verified-venue-address:v1:'.hash('sha256', sprintf('%.5f,%.5f', 51.298355, 1.069402));
Cache::put($campusKey, $campusAddress, now()->addMinute());
$assert(($addressVerifier->resolve($campusBody, $campusVenue,
    'https://gulbenkian.example.com/contact/', microtime(true) + 12)['city'] ?? null) === 'Canterbury',
    'An exact named amenity, near coordinates and printed city/postcode were rejected without a building number.');
$assert($addressVerifier->resolve(str_replace('CT2 7NB', 'CT2 7ZZ', $campusBody), $campusVenue,
    'https://gulbenkian.example.com/contact/', microtime(true) + 12) === null,
    'A named amenity with a conflicting publisher postcode passed corroboration.');
Cache::put($campusKey, [...$campusAddress, 'name' => 'Another Theatre'], now()->addMinute());
$assert($addressVerifier->resolve($campusBody, $campusVenue,
    'https://gulbenkian.example.com/contact/', microtime(true) + 12) === null,
    'An amenity without the exact independent venue name passed the short address proof.');
Cache::put($campusKey, [...$campusAddress, 'lat' => 51.300, 'distance' => 120], now()->addMinute());
$assert($addressVerifier->resolve($campusBody, $campusVenue,
    'https://gulbenkian.example.com/contact/', microtime(true) + 12) === null,
    'A distant amenity passed the short address proof.');
Cache::forget($campusKey);
$shortVenue = ['name' => 'Notting Hill Coronet', 'aliases' => [], 'country_code' => 'GB',
    'country_name' => 'United Kingdom', 'latitude' => 51.50902, 'longitude' => -0.19635];
$shortBody = '<html><head><title>Home – The Coronet Theatre</title>'
    .'<meta property="og:site_name" content="The Coronet Theatre"></head>'
    .'<body><footer>103 Notting Hill Gate, London W11 3LB</footer></body></html>';
$shortAddress = ['results' => [['country_code' => 'gb', 'city' => 'London', 'postcode' => 'W11 3LB',
    'street' => 'Notting Hill Gate', 'housenumber' => '103', 'lat' => 51.50902, 'lon' => -0.19635,
    'distance' => 8, 'result_type' => 'building']]];
Cache::forget('events:verified-venue-address:v1:'.hash('sha256', sprintf('%.5f,%.5f', 51.50902, -0.19635)));
Http::swap(new Factory);
Http::preventStrayRequests();
Http::fake(fn () => Http::response($shortAddress));
$shortProof = $addressVerifier->resolve($shortBody, $shortVenue,
    'https://thecoronettheatre.example.com/', microtime(true) + 12);
$assert(in_array('thecoronettheatre', $shortProof['names'] ?? [], true)
    && $addressVerifier->resolve(str_replace('W11 3LB', 'W11 3LA', $shortBody), $shortVenue,
        'https://thecoronettheatre.example.com/', microtime(true) + 12) === null,
    'A shortened official name with a fully corroborated address failed, or a conflicting postcode passed.');
$assert($addressVerifier->resolve(str_replace('Coronet', 'Metropolitan', $shortBody), $shortVenue,
    'https://thecoronettheatre.example.com/', microtime(true) + 12) === null,
    'A generic theatre name was accepted without a shared distinctive venue token.');
$assert(App\Services\EventSources\VerifiedVenueIdentity::reorderedNameMatches(
    'Porgy & Bess - Jazz & Music Club', 'Jazz- & Music-Club Porgy & Bess')
    && ! App\Services\EventSources\VerifiedVenueIdentity::reorderedNameMatches(
        'Porgy & Bess - Music Club', 'Jazz- & Music-Club Porgy & Bess'),
    'Complete reordered venue names were rejected or a partial name was trusted.');
$spellingBinder = new App\Services\EventSources\VerifiedVenueIdentity;
$spellingSource = ['url' => 'https://venue.example.com/events/', 'allowed_hosts' => ['venue.example.com'],
    'verified_venue_identity' => ['names' => ['ordwaymusictheatre'], 'country_code' => 'US',
        'country_names' => ['us'], 'city' => 'Saint Paul', 'latitude' => 44.9448, 'longitude' => -93.0982]];
$spellingRow = ['location_type' => 'venue', 'venue_name' => 'Ordway Music Theater',
    'country_code' => 'US', 'city' => 'Saint Paul', 'source_url' => 'https://venue.example.com/events/music-man/'];
$assert($spellingBinder->bind($spellingRow, $spellingSource)['venue_latitude'] === 44.9448,
    'The exact theater/theatre spelling variant was rejected.');
try {
    $spellingBinder->bind([...$spellingRow, 'venue_name' => 'Another Music Theater'], $spellingSource);
    throw new RuntimeException('An unrelated hall borrowed the verified venue identity.');
} catch (InvalidArgumentException $expected) {
    $assert(str_contains($expected->getMessage(), 'verified venue'),
        'An unrelated hall was rejected for the wrong reason.');
}
$viennaVenue = ['name' => 'Jazz- & Music-Club Porgy & Bess', 'aliases' => [], 'country_code' => 'AT',
    'country_name' => 'Austria', 'latitude' => 48.206829, 'longitude' => 16.376698];
$viennaBody = '<html><title>Kontakt - Porgy & Bess - Jazz & Music Club</title><body>'
    .'<p>PORGY & BESS<br>Riemergasse 11<br>A-1010 Wien</p></body></html>';
$viennaAddress = ['results' => [['country_code' => 'at', 'city' => 'Vienna', 'postcode' => '1010',
    'street' => 'Riemergasse', 'housenumber' => '11', 'lat' => 48.20689, 'lon' => 16.37667,
    'distance' => 8, 'result_type' => 'building']]];
Cache::forget('events:verified-venue-address:v1:'.hash('sha256', sprintf('%.5f,%.5f', 48.206829, 16.376698)));
Http::swap(new Factory);
Http::preventStrayRequests();
Http::fake(fn () => Http::response($viennaAddress));
$viennaProof = $addressVerifier->resolve($viennaBody, $viennaVenue, 'https://jazz.example.com/contact/', microtime(true) + 12);
$assert(($viennaProof['city'] ?? null) === 'Vienna'
    && $addressVerifier->resolve(str_replace('Riemergasse 11', 'Riemergasse 12', $viennaBody),
        $viennaVenue, 'https://jazz.example.com/contact/', microtime(true) + 12) === null,
    'A reordered Austrian venue name and Wien address failed verification or mismatched the building number.');
$polishVenue = ['name' => 'Grand Theatre, Poznań', 'aliases' => ['Teatr Wielki im. Stanisława Moniuszki w Poznaniu'],
    'country_code' => 'PL', 'country_name' => 'Poland', 'latitude' => 52.41, 'longitude' => 16.9175];
$polishBody = '<html><title>Kontakt | Teatr Wielki im. Stanisława Moniuszki w Poznaniu</title><body>'
    .'<p>Teatr Wielki im. Stanisława Moniuszki w Poznaniu<br>ul. Fredry 9<br>61-701 Poznań</p></body></html>';
$polishAddress = ['results' => [['country_code' => 'pl', 'city' => 'Poznan', 'postcode' => '61-701',
    'street' => 'Aleksandra Fredry', 'housenumber' => '9', 'lat' => 52.4099519, 'lon' => 16.9174285,
    'distance' => 7.3, 'result_type' => 'amenity']]];
Cache::forget('events:verified-venue-address:v1:'.hash('sha256', sprintf('%.5f,%.5f', 52.41, 16.9175)));
Http::swap(new Factory);
Http::preventStrayRequests();
Http::fake(fn () => Http::response($polishAddress));
$polishProof = $addressVerifier->resolve($polishBody, $polishVenue,
    'https://opera.example.com/pl/kontakt', microtime(true) + 12);
$assert(($polishProof['city'] ?? null) === 'Poznan'
    && $addressVerifier->resolve(str_replace('Fredry 9', 'Fredry 8', $polishBody), $polishVenue,
        'https://opera.example.com/pl/kontakt', microtime(true) + 12) === null
    && $addressVerifier->resolve(str_replace('61-701', '61-702', $polishBody), $polishVenue,
        'https://opera.example.com/pl/kontakt', microtime(true) + 12) === null,
    'A localized official address failed, or a conflicting house number/postcode passed.');
$venueMethod = new ReflectionMethod(App\Services\EventSources\VenueCalendarDiscovery::class, 'venue');
$wikidataVenue = ['labels' => ['en' => ['value' => 'Grand Theatre, Poznań'],
        'pl' => ['value' => 'Teatr Wielki im. Stanisława Moniuszki w Poznaniu']],
    'aliases' => ['pl' => [['value' => 'Teatr Wielki w Poznaniu']]],
    'descriptions' => ['en' => ['value' => 'opera house']],
    'claims' => [
        'P31' => [['mainsnak' => ['datavalue' => ['value' => ['id' => 'Q24354']]]]],
        'P17' => [['mainsnak' => ['datavalue' => ['value' => ['id' => 'Q36']]]]],
        'P625' => [['mainsnak' => ['datavalue' => ['value' => ['latitude' => 52.41,
            'longitude' => 16.9175, 'globe' => 'http://www.wikidata.org/entity/Q2']]]]],
        'P856' => [['mainsnak' => ['datavalue' => ['value' => 'https://opera.poznan.pl/']]]],
    ]];
$localizedVenue = $venueMethod->invoke(app(App\Services\EventSources\VenueCalendarDiscovery::class),
    'Q53209', $wikidataVenue, ['item' => 'Q36', 'code' => 'PL', 'name' => 'Poland']);
$assert(in_array('Teatr Wielki im. Stanisława Moniuszki w Poznaniu', $localizedVenue['aliases'] ?? [], true)
    && in_array('Teatr Wielki w Poznaniu', $localizedVenue['aliases'] ?? [], true),
    'Country-relevant official-language Wikidata labels did not reach venue identity checks.');
$festivalSeries = $wikidataVenue;
$festivalSeries['labels']['en']['value'] = 'Grand Summer Festival';
$festivalSeries['descriptions']['en']['value'] = 'annual music festival';
$festivalSeries['claims']['P31'] = [['mainsnak' => ['datavalue' => ['value' => ['id' => 'Q132241']]]]];
$assert($venueMethod->invoke(app(App\Services\EventSources\VenueCalendarDiscovery::class),
    'Q53210', $festivalSeries, ['item' => 'Q36', 'code' => 'PL', 'name' => 'Poland']) === null,
    'A festival series without a physical venue type must not consume venue-verification capacity.');
$contactVenue = [...$viennaVenue, 'id' => 'Q997', 'website' => 'https://jazz.example.com/'];
$contactHome = '<html><title>Porgy & Bess - Jazz & Music Club</title><body>'
    .'<a href="/kontakt-und-team/">Contact</a><a href="/events/">Events</a></body></html>';
$contactPlace = ['@type' => 'MusicVenue', 'name' => 'Jazz- & Music-Club Porgy & Bess',
    'address' => ['@type' => 'PostalAddress', 'addressCountry' => 'Austria', 'addressLocality' => 'Vienna'],
    'geo' => ['@type' => 'GeoCoordinates', 'latitude' => 48.206829, 'longitude' => 16.376698]];
$contactRows = [];
foreach (['one', 'two'] as $day => $slug) {
    $url = 'https://jazz.example.com/events/'.$slug;
    $contactRows[] = [...$announcement, '@id' => $url, 'url' => $url,
        'name' => 'Jazz Night '.($day + 1), 'location' => $contactPlace,
        'startDate' => '2027-01-'.(10 + $day).'T20:00:00+01:00',
        'endDate' => '2027-01-'.(10 + $day).'T22:00:00+01:00', 'offers' => null, 'image' => null];
}
$contactIndex = '<html><a href="/events/one">One</a><a href="/events/two">Two</a>'
    .'<script type="application/ld+json">'.json_encode(['@context' => 'https://schema.org', '@graph' => $contactRows], JSON_THROW_ON_ERROR)
    .'</script></html>';
Http::swap(new Factory);
Http::preventStrayRequests();
Http::fake(fn ($request) => str_contains($request->url(), 'api.geoapify.com')
    ? Http::response($viennaAddress)
    : Http::response(match (parse_url($request->url(), PHP_URL_PATH)) {
        '/kontakt-und-team/' => $viennaBody, '/events/' => $contactIndex, default => $contactHome,
    }));
$contactProof = app(App\Services\EventSources\VenueCalendarVerifier::class)->verify($contactVenue, microtime(true) + 15, true);
$assert($contactProof['definition']['format'] === 'venue-index-rows-jsonld'
    && ($contactProof['evidence']['identity']['address_provider'] ?? null) === 'geoapify-reverse-v1'
    && count($contactProof['rows']) === 2,
    'A same-host contact address and calendar with complete venue claims failed strict verified discovery.');
// FAQ links commonly appear before the real venue address link. The bounded
// verifier has room for only one identity page before the calendar; choose
// the explicit address page while retaining the independent address gate.
$prioritizedHome = '<html><title>Porgy & Bess - Jazz & Music Club</title><body>'
    .'<a href="/faq/">FAQ</a><a href="/informations/">Information and address</a>'
    .'<link href="/events.ics" type="text/calendar"></body></html>';
$prioritizedFeed = str_replace(
    ['Calendar Club\\, Cambridge', 'calendar.example.com', '42.37;-71.12'],
    ['Jazz- & Music-Club Porgy & Bess\\, Vienna', 'jazz.example.com', '48.206829;16.376698'], $icsFeed);
$requestedIdentityPages = [];
Http::swap(new Factory);
Http::preventStrayRequests();
Http::fake(function ($request) use ($prioritizedHome, $prioritizedFeed, $viennaBody, $viennaAddress, &$requestedIdentityPages) {
    $path = (string) parse_url($request->url(), PHP_URL_PATH);
    if (parse_url($request->url(), PHP_URL_HOST) === 'jazz.example.com') {
        $requestedIdentityPages[] = $path;
    }
    return Http::response(str_contains($request->url(), 'api.geoapify.com') ? $viennaAddress : match ($path) {
        '/informations/' => $viennaBody,
        '/events.ics' => $prioritizedFeed,
        default => $prioritizedHome,
    });
});
$prioritizedProof = app(App\Services\EventSources\VenueCalendarVerifier::class)
    ->verify($contactVenue, microtime(true) + 15, true);
$assert($prioritizedProof['definition']['format'] === 'ics'
    && ($prioritizedProof['evidence']['identity']['document_url'] ?? null) === 'https://jazz.example.com/informations/'
    && in_array('/informations/', $requestedIdentityPages, true)
    && ! in_array('/faq/', $requestedIdentityPages, true),
    'A generic FAQ displaced the linked venue address page and held a valid official calendar.');
Http::swap(new Factory);
Http::preventStrayRequests();
Http::fake(fn ($request) => Http::response(str_contains($request->url(), 'api.geoapify.com')
    ? $viennaAddress : match (parse_url($request->url(), PHP_URL_PATH)) {
        '/informations/' => str_replace('Riemergasse 11', 'Riemergasse 12', $viennaBody),
        '/events.ics' => $prioritizedFeed,
        default => $prioritizedHome,
    }));
try {
    app(App\Services\EventSources\VenueCalendarVerifier::class)->verify($contactVenue, microtime(true) + 15, true);
    $assert(false, 'A contact page with a conflicting house number verified the venue.');
} catch (RuntimeException $expected) {
    $assert(str_contains($expected->getMessage(), 'did not corroborate')
        && str_contains($expected->getMessage(), 'address_field_mismatch_housenumber'),
        'A conflicting address was held for an unexpected reason.');
}
$localizedHome = str_replace('/events/', '/spielplan/', $contactHome);
$localizedIndex = str_replace(['/events/', '\\/events\\/'], ['/spielplan/', '\\/spielplan\\/'], $contactIndex);
Http::swap(new Factory);
Http::preventStrayRequests();
Http::fake(fn ($request) => str_contains($request->url(), 'api.geoapify.com')
    ? Http::response($viennaAddress)
    : Http::response(match (parse_url($request->url(), PHP_URL_PATH)) {
        '/kontakt-und-team/' => $viennaBody, '/spielplan/' => $localizedIndex, default => $localizedHome,
    }));
$localizedProof = app(App\Services\EventSources\VenueCalendarVerifier::class)->verify($contactVenue, microtime(true) + 15, true);
$assert($localizedProof['definition']['format'] === 'venue-index-rows-jsonld'
    && count($localizedProof['rows']) === 2,
    'A linked German Spielplan index with complete, venue-bound events was missed.');
$fallbackHome = '<html><script type="application/ld+json">'
    .json_encode($contactPlace, JSON_THROW_ON_ERROR).'</script></html>';
Http::swap(new Factory);
Http::preventStrayRequests();
Http::fake(fn ($request) => Http::response(
    parse_url($request->url(), PHP_URL_PATH) === '/spielplan/' ? $localizedIndex : $fallbackHome));
$fallbackProof = app(App\Services\EventSources\VenueCalendarVerifier::class)->verify($contactVenue, microtime(true) + 15, true);
$assert($fallbackProof['definition']['format'] === 'venue-index-rows-jsonld'
    && count($fallbackProof['rows']) === 2,
    'A locale-specific calendar fallback was attempted only after the English-only page budget.');
$programmIndex = str_replace(['/events/', '\\/events\\/'], ['/programm/', '\\/programm\\/'], $contactIndex);
Http::swap(new Factory);
Http::preventStrayRequests();
Http::fake(fn ($request) => Http::response(
    parse_url($request->url(), PHP_URL_PATH) === '/programm/' ? $programmIndex : $fallbackHome));
$programmProof = app(App\Services\EventSources\VenueCalendarVerifier::class)->verify($contactVenue, microtime(true) + 15, true);
$assert($programmProof['definition']['format'] === 'venue-index-rows-jsonld'
    && count($programmProof['rows']) === 2,
    'An unlinked same-host German Programm index was not found after venue identity verification.');
$swedishDetails = app(App\Services\EventSources\VenueCalendarIndex::class)->details(
    '<a href="/evenemang/musik-show/bruno-mars/">Event</a>'
    .'<a href="/evenemang/musik-show/bruno-mars/premiumexperience/">Upsell</a>',
    'https://jazz.example.com/evenemang/', 'jazz.example.com');
$assert($swedishDetails === ['https://jazz.example.com/evenemang/musik-show/bruno-mars/'],
    'A Swedish nested event detail was missed or an upsell page was treated as an announcement.');
$contactLinks = new ReflectionMethod(App\Services\EventSources\VenueCalendarVerifier::class, 'identityLinks');
foreach (['/faq/', '/faqs/', '/faq-kontakt/', '/en/infor-besoket/kontakta-oss'] as $contactPath) {
    $links = $contactLinks->invoke(app(App\Services\EventSources\VenueCalendarVerifier::class),
        '<a href="/about/">About</a><a href="'.$contactPath.'">Contact</a><a href="https://other.example.com/contact/">Other</a>',
        'https://jazz.example.com/', 'jazz.example.com');
    $assert($links === ['https://jazz.example.com'.$contactPath],
        'A linked, nested official contact page was missed or an unrelated host was followed.');
}
foreach (['/localizacao/', '/como-chegar/', '/ubicacion/', '/como-llegar/', '/acces/', '/aanfahrt/'] as $contactPath) {
    $links = $contactLinks->invoke(app(App\Services\EventSources\VenueCalendarVerifier::class),
        '<a href="/faq/">FAQ</a><a href="'.$contactPath.'">Venue address</a>'
        .'<a href="https://other.example.com/contact/">Other venue</a>',
        'https://jazz.example.com/', 'jazz.example.com');
    $assert($links === ['https://jazz.example.com'.$contactPath],
        'A same-host localized address page lost its identity probe to a generic FAQ.');
}
$ambiguousDetail = str_replace('2027-01-10T20:00:00', '2027-03-14T02:30:00', $agendaDetail);
$agendaParser = app(App\Services\EventSources\EventFeedParser::class);
$ambiguousRows = $agendaParser->parse($ambiguousDetail, 'jsonld',
    'https://agenda.example.com/agenda/official-night', [
        'timezone' => 'America/New_York', 'country_code' => 'US', 'city' => 'Cambridge',
        'allow_local_datetime' => true, 'match_wall_timezone' => true,
    ]);
$assert($ambiguousRows === [] && collect($agendaParser->reviewIssues())
    ->contains(fn ($issue) => str_contains($issue, 'Ambiguous or nonexistent DST wall time')),
    'A nonexistent local DST time was silently accepted: '.json_encode([$ambiguousRows,
        $agendaParser->reviewIssues()]));
$movieDocument = ['@context' => 'https://schema.org', '@type' => 'Movie', '@id' => '/agenda/film-one',
    'name' => 'A named film', 'image' => 'https://agenda.example.com/film-one.jpg',
    'subjectOf' => [['@type' => 'ScreeningEvent', 'workPresented' => ['@id' => '/agenda/film-one'],
        'startDate' => '2027-01-10T20:00:00', 'endDate' => '2027-01-10T21:30:00',
        'url' => 'https://agenda.example.com/tickets?reference='.str_repeat('y', 200),
        'location' => $agendaPlace]]];
$movieRows = $agendaParser->parse('<script type="application/ld+json">'.json_encode($movieDocument, JSON_THROW_ON_ERROR).'</script>',
    'jsonld', 'https://agenda.example.com/agenda/film-one', [
        'timezone' => 'America/New_York', 'country_code' => 'US', 'city' => 'Cambridge',
        'allow_local_datetime' => true, 'match_wall_timezone' => true,
    ]);
$assert(count($movieRows) === 1 && $movieRows[0]['title'] === 'A named film'
    && $movieRows[0]['artwork_url'] === 'https://agenda.example.com/film-one.jpg'
    && str_starts_with($movieRows[0]['id'], 'sha256-'),
    'A dated screening did not inherit its explicitly linked film title and artwork.');
$malformedSchemaHeld = false;
try {
    $agendaParser->parse('<script type="application/ld+json">{broken}</script>'.$agendaDetail,
        'jsonld', 'https://agenda.example.com/agenda/official-night');
} catch (RuntimeException $exception) {
    $malformedSchemaHeld = str_contains($exception->getMessage(), 'invalid JSON');
}
$assert($malformedSchemaHeld, 'A malformed nonempty JSON-LD block was silently skipped.');
$repeatedIdEvents = [['@type' => 'TheaterEvent', '@id' => '/agenda/one-show', 'name' => 'One show',
    'startDate' => '2027-01-10T20:00:00', 'endDate' => '2027-01-10T21:00:00', 'location' => $agendaPlace],
    ['@type' => 'TheaterEvent', '@id' => '/agenda/one-show', 'name' => 'One show',
        'startDate' => '2027-01-11T20:00:00', 'endDate' => '2027-01-11T21:00:00', 'location' => $agendaPlace]];
$repeatedIdRows = $agendaParser->parse('<script type="application/ld+json">'.json_encode($repeatedIdEvents, JSON_THROW_ON_ERROR).'</script>',
    'jsonld', 'https://agenda.example.com/agenda/one-show', [
        'timezone' => 'America/New_York', 'country_code' => 'US', 'city' => 'Cambridge',
        'allow_local_datetime' => true, 'match_wall_timezone' => true,
    ]);
$assert(count($repeatedIdRows) === 2 && $repeatedIdRows[0]['id'] !== $repeatedIdRows[1]['id']
    && str_starts_with($repeatedIdRows[0]['id'], 'occurrence-')
    && str_starts_with($repeatedIdRows[1]['id'], 'occurrence-'),
    'Distinct official show dates reused one publisher page ID.');
$millisecondRows = $agendaParser->parse('<script type="application/ld+json">'.json_encode([
    ...$announcement, '@id' => 'milliseconds-show', 'url' => 'https://official.example.com/events/milliseconds-show',
    'startDate' => '2027-01-10T20:00:00.000Z', 'endDate' => '2027-01-10T22:00:00.000Z',
], JSON_THROW_ON_ERROR).'</script>', 'jsonld', 'https://official.example.com/events/milliseconds-show', [
    'timezone' => 'UTC', 'country_code' => 'US', 'city' => 'Cambridge',
]);
$assert(count($millisecondRows) === 1 && $millisecondRows[0]['start_date'] === '2027-01-10T20:00:00Z',
    'An exact official UTC timestamp with milliseconds was treated as an unknown time.');
$dianaVenue = ['id' => 'Q5401636', 'name' => 'Teatro Diana', 'aliases' => [],
    'website' => 'http://teatrodiana.com', 'country_code' => 'MX', 'country_name' => 'Mexico',
    'latitude' => 20.66528, 'longitude' => -103.3495];
$dianaPlace = ['@type' => 'Place', 'name' => 'Teatro Diana', 'address' => [
    '@type' => 'PostalAddress', 'streetAddress' => 'Av. 16 de Septiembre 710',
    'addressLocality' => 'Guadalajara', 'addressCountry' => 'MX']];
$dianaJson = json_encode(['@context' => 'https://schema.org', '@graph' => [$dianaPlace,
    ['@type' => 'MusicEvent', 'name' => 'A "Night" Show',
        'url' => 'https://teatrodiana.com/evento/12345/a-night-show',
        'startDate' => '2027-01-10 20:00:00', 'endDate' => '2027-01-10 22:00:00',
        'location' => $dianaPlace]]], JSON_THROW_ON_ERROR);
$dianaJson = str_replace('\\"', '\\&quot;', $dianaJson);
$dianaHtml = '<script type="application/ld+json">'.$dianaJson.'</script>';
$dianaRows = $agendaParser->parse($dianaHtml, 'jsonld', 'https://teatrodiana.com/', [
    'timezone' => 'America/Mexico_City', 'country_code' => 'MX', 'city' => 'Guadalajara',
    'allow_local_datetime' => true, 'match_wall_timezone' => true,
]);
$assert(count($dianaRows) === 1 && $dianaRows[0]['start_date'] === '2027-01-10T20:00:00-06:00'
    && $dianaRows[0]['title'] === 'A "Night" Show',
    'A verified local timestamp with a space and entity-escaped JSON quotation marks was lost.');
$dianaIdentity = (new ReflectionMethod(App\Services\EventSources\VenueCalendarVerifier::class, 'identity'))
    ->invoke(app(App\Services\EventSources\VenueCalendarVerifier::class), $dianaHtml, $dianaVenue, 'https://teatrodiana.com/');
$assert(($dianaIdentity['name'] ?? null) === 'Teatro Diana'
    && ($dianaIdentity['city'] ?? null) === 'Guadalajara',
    'Entity-escaped JSON-LD could not corroborate the official venue identity.');
$aegVenue = ['id' => 'Q777', 'name' => 'The Novo', 'aliases' => [],
    'website' => 'https://novo.example.com/', 'country_code' => 'US',
    'country_name' => 'United States', 'latitude' => 34.04467, 'longitude' => -118.26536];
$aegFeedUrl = 'https://aegwebprod.blob.core.windows.net/json/events/17/events.json';
$aegHome = '<html><head><title>The Novo</title></head><body>'
    .'<a href="/faq/">FAQ</a><ul class="js-axs-events-section" data-file="'.$aegFeedUrl.'"></ul></body></html>';
$aegFaq = '<html><head><title>FAQ - The Novo</title></head><body>'
    .'<address>The Novo, 800 West Olympic Boulevard, Los Angeles CA 90015</address></body></html>';
$aegStart = CarbonImmutable::parse('2027-02-01 20:00:00', 'America/Los_Angeles');
$aegEvent = static function (string $id, string $title) use ($aegStart): array {
    return ['eventId' => $id, 'active' => true, 'publishStatus' => 1, 'private' => false,
        'title' => ['eventTitleText' => $title],
        'eventDateTimeISO' => $aegStart->format('Y-m-d\TH:i:sP'),
        'eventDateTimeUTC' => $aegStart->utc()->format('Y-m-d\TH:i:s'),
        'eventDateTimeZone' => 'America/Los_Angeles',
        'venue' => ['venueId' => '101912', 'title' => 'The Novo',
            'address_line' => '800 W Olympic Blvd, Los Angeles, CA 90015',
            'city' => 'Los Angeles', 'countryCode' => 'US', 'timezone' => 'America/Los_Angeles'],
        'ticketing' => ['eventUrl' => 'https://www.axs.com/events/'.$id.'/official-show-tickets'],
        'media' => ['18' => ['file_name' => 'https://images.discovery-prod.axs.com/2026/12/official-show_'.$id.'.png']],
    ];
};
$aegFeed = json_encode(['meta' => ['total' => 2], 'events' => [
    $aegEvent('1700634', 'First Novo Show'), $aegEvent('1700635', 'Second Novo Show'),
]], JSON_THROW_ON_ERROR);
$aegMap = ['results' => [['name' => 'The Novo', 'country_code' => 'us',
    'city' => 'Los Angeles', 'postcode' => '90015', 'street' => 'West Olympic Boulevard',
    'housenumber' => '800', 'state_code' => 'CA', 'lat' => 34.04467,
    'lon' => -118.26536, 'distance' => 10, 'result_type' => 'amenity']]];
Cache::forget('events:verified-venue-address:v1:'.hash('sha256', sprintf('%.5f,%.5f', 34.04467, -118.26536)));
Cache::forget('events:verified-venue-timezone:v1:'.hash('sha256', sprintf('%.5f,%.5f', 34.04467, -118.26536)));
Http::swap(new Factory);
Http::preventStrayRequests();
Http::fake(fn ($request) => Http::response(match (parse_url($request->url(), PHP_URL_HOST)) {
    'api.geoapify.com' => str_contains($request->url(), '/timezone')
        ? ['lat' => 34.04467, 'lon' => -118.26536,
            'timezones' => [['name' => 'America/Los_Angeles']], 'tzdb_version' => '2026e'] : $aegMap,
    'aegwebprod.blob.core.windows.net' => $aegFeed,
    default => str_contains($request->url(), '/faq/') ? $aegFaq : $aegHome,
}));
$aegProof = app(App\Services\EventSources\VenueCalendarVerifier::class)
    ->verify($aegVenue, microtime(true) + 25, true);
$assert($aegProof['definition']['format'] === 'aeg-official-calendar'
    && ($aegProof['definition']['aeg_venue_id'] ?? null) === '101912'
    && count($aegProof['rows']) === 2
    && ($aegProof['evidence']['identity']['verified_address']['housenumber'] ?? null) === '800',
    'An officially linked AEG event list and FAQ address did not pass independent discovery.');
$concordiaKey = 'venue-q13475287-f18e9751';
$concordiaIndex = 'https://www.concordia.nl/en/agenda';
$concordiaPlace = ['@type' => 'Place', 'name' => 'Concordia',
    'address' => ['@type' => 'PostalAddress', 'streetAddress' => 'Langestraat 56',
        'addressLocality' => 'Enschede', 'addressCountry' => 'NL']];
$concordiaOldDefinition = ['name' => 'Concordia', 'url' => 'https://www.concordia.nl/nl/agenda',
    'format' => 'venue-index-jsonld', 'allowed_hosts' => ['www.concordia.nl'],
    'enabled' => true, 'official' => true, 'auto_publish' => true];
$concordiaOldEvidence = ['authority' => 'wikidata-venue-worker-v1', 'provider_item' => 'Q13475287',
    'origin_host' => 'www.concordia.nl', 'claim_latitude' => 52.2215,
    'claim_longitude' => 6.8937];
DB::table('event_sources')->insert(['key' => $concordiaKey, 'name' => 'Concordia',
    'url' => $concordiaOldDefinition['url'], 'format' => 'venue-index-jsonld',
    'enabled' => true, 'is_official' => true, 'auto_publish' => true,
    'verified_at' => now()->subDay(), 'discovery_status' => 'verified',
    'discovery_definition' => json_encode($concordiaOldDefinition, JSON_THROW_ON_ERROR),
    'verification_evidence' => json_encode($concordiaOldEvidence, JSON_THROW_ON_ERROR),
    'discovery_signature' => app(DiscoveredSourceTrust::class)->signature($concordiaOldDefinition, $concordiaOldEvidence),
    'created_at' => now(), 'updated_at' => now()]);
$concordiaIndexBody = '<html><script type="application/ld+json">'.json_encode($concordiaPlace, JSON_THROW_ON_ERROR)
    .'</script><a href="/en/agenda?'.'page=2">Next page</a><a href="/en/agenda/first">First event</a></html>';
$concordiaSecondBody = '<html><script type="application/ld+json">'.json_encode($concordiaPlace, JSON_THROW_ON_ERROR)
    .'</script><a href="?page=3">Unattested third page</a><a href="/en/agenda/second">Second event</a></html>';
$concordiaDetail = static function (string $slug) use ($concordiaPlace): string {
    return '<html><script type="application/ld+json">'.json_encode([
        '@type' => 'Event', 'name' => 'Concordia '.$slug,
        'url' => 'https://www.concordia.nl/en/agenda/'.$slug,
        'startDate' => '2026-12-27T20:00:00+01:00',
        'endDate' => '2026-12-27T22:00:00+01:00',
        'location' => $concordiaPlace,
        'image' => 'https://www.concordia.nl/media/'.$slug.'.png',
    ], JSON_THROW_ON_ERROR).'</script></html>';
};
$concordiaFake = static function (bool $brokenPageTwo = false, bool $stale = false, bool $missingArtwork = false) use ($concordiaIndex, $concordiaIndexBody,
    $concordiaSecondBody, $concordiaDetail, $png): void {
    Http::swap(new Factory);
    Http::preventStrayRequests();
    Http::fake(static function ($request) use ($concordiaIndex, $concordiaIndexBody, $concordiaSecondBody,
        $concordiaDetail, $brokenPageTwo, $stale, $missingArtwork, $png) {
        $url = $request->url();
        if ($url === $concordiaIndex) {
            return Http::response($concordiaIndexBody);
        }
        if ($url === $concordiaIndex.'?page=2') {
            return Http::response($brokenPageTwo ? '<html>No linked announcements</html>' : $concordiaSecondBody);
        }
        if (str_contains($url, '/media/')) {
            return $missingArtwork ? Http::response('', 404) : Http::response($png, 200, ['Content-Type' => 'image/png']);
        }
        if (str_ends_with($url, '/first') || str_ends_with($url, '/second')) {
            $slug = basename(parse_url($url, PHP_URL_PATH));
            $body = $concordiaDetail($slug);
            return Http::response($stale ? str_replace('2026-12-27', '2026-01-27', $body) : $body);
        }
        return Http::response('', 404);
    });
};
$concordiaFake();
$assert(Artisan::call('events:reattest-concordia') === 0
    && DB::table('event_sources')->where('key', $concordiaKey)->value('url') === $concordiaOldDefinition['url'],
    'Concordia preview modified the signed source.');
$assert(Artisan::call('events:reattest-concordia', ['--apply' => true]) === 0
    && DB::table('event_sources')->where('key', $concordiaKey)->value('url') === $concordiaIndex
    && app(ConfiguredEventSources::class)->definition($concordiaKey)['pages'] === [$concordiaIndex, $concordiaIndex.'?page=2'],
    'Distinct official page-two proof did not re-sign the bounded English agenda.');
$concordiaFake();
$assert(Artisan::call('events:refresh-sources', ['--source' => $concordiaKey,
    '--max-seconds' => '30', '--dry-run' => true]) === 0,
    'A signed two-page Concordia index failed the bounded refresh.');
$assert(Http::recorded(fn ($request) => $request->url() === $concordiaIndex.'?page=2')->isNotEmpty(),
    'Concordia refresh did not request its attested second page.');
$assert(Http::recorded(fn ($request) => $request->url() === $concordiaIndex.'?page=3')->isEmpty(),
    'Concordia refresh followed an unattested third page.');
$assert(count(app(ConfiguredEventSources::class)->definition($concordiaKey)['pages']) === 2,
    'Concordia pagination exceeded the two attested index pages.');
$concordiaNewSignature = DB::table('event_sources')->where('key', $concordiaKey)->value('discovery_signature');
$concordiaFake(true);
$assert(Artisan::call('events:reattest-concordia', ['--apply' => true]) !== 0
    && DB::table('event_sources')->where('key', $concordiaKey)->value('discovery_signature') === $concordiaNewSignature,
    'An empty second index changed the signed source.');
$concordiaFake(false, true);
$assert(Artisan::call('events:reattest-concordia', ['--apply' => true]) !== 0
    && DB::table('event_sources')->where('key', $concordiaKey)->value('discovery_signature') === $concordiaNewSignature,
    'Past-only details changed the signed source.');
$concordiaFake(false, false, true);
$assert(Artisan::call('events:reattest-concordia', ['--apply' => true]) !== 0
    && DB::table('event_sources')->where('key', $concordiaKey)->value('discovery_signature') === $concordiaNewSignature,
    'Missing official artwork changed the signed source.');
Cache::put('events:source-refresh:retry:'.hash('sha256', $concordiaKey),
    ['streak' => 1, 'until' => now()->addMinutes(15)->timestamp], now()->addDay());
$concordiaFake();
$assert(Artisan::call('events:reattest-concordia', ['--apply' => true]) !== 0
    && DB::table('event_sources')->where('key', $concordiaKey)->value('discovery_signature') === $concordiaNewSignature,
    'The re-attestation command bypassed the ordinary source cooldown.');
Cache::forget('events:source-refresh:retry:'.hash('sha256', $concordiaKey));
// The unattended lane may fetch three distinct stale venues per UTC day. It
// reserves each attempt before network work, while a cooled-down venue waits.
DB::table('event_sources')->where('discovery_status', 'verified')->where('key', '!=', $reattestKey)
    ->update(['last_error' => null]);
DB::table('event_sources')->where('key', $reattestKey)->update([
    'url' => $reattestOld['url'], 'format' => $reattestOld['format'],
    'discovery_definition' => json_encode($reattestOld, JSON_THROW_ON_ERROR),
    'verification_evidence' => json_encode($reattestEvidence, JSON_THROW_ON_ERROR),
    'discovery_signature' => $reattestOldSignature,
    'last_succeeded_at' => now()->subDays(2),
    'last_error' => 'No verified current event survived stale links.',
]);
$autoState = app(App\Services\EventSources\SourceRefreshCheckpoint::class);
Cache::put('events:source-refresh:retry:'.hash('sha256', $reattestKey),
    ['streak' => 1, 'until' => now()->addMinutes(15)->timestamp], now()->addDay());
$reattestFake();
$assert(Artisan::call('events:reattest-discovered-venue', ['--auto' => true, '--apply' => true]) === 0
    && DB::table('event_sources')->where('key', $reattestKey)->value('discovery_signature') === $reattestOldSignature
    && $autoState->get('events:venue-reattest:auto-batch') === null,
    'An automatic re-attestation ignored source cooldown.');
Cache::forget('events:source-refresh:retry:'.hash('sha256', $reattestKey));
$reattestFake();
$assert(Artisan::call('events:reattest-discovered-venue', ['--auto' => true]) !== 0,
    'Automatic re-attestation ran without the explicit apply mode.');
$assert(Artisan::call('events:reattest-discovered-venue', ['--auto' => true, '--apply' => true]) === 0
    && DB::table('event_sources')->where('key', $reattestKey)->value('url') === 'https://index-rows.example.com/events/'
    && $autoState->get('events:venue-reattest:auto-batch') === ['day' => now('UTC')->toDateString(), 'attempts' => 1],
    'The unattended lane did not reserve its first stale venue.');
$autoRequests = count(Http::recorded());
$secondKey = 'venue-q995-12345679';
$secondSource = (array) DB::table('event_sources')->where('key', $reattestKey)->first();
unset($secondSource['id']);
$secondSource['key'] = $secondKey;
$secondSource['url'] = $reattestOld['url'];
$secondSource['format'] = $reattestOld['format'];
$secondSource['discovery_definition'] = json_encode($reattestOld, JSON_THROW_ON_ERROR);
$secondSource['verification_evidence'] = json_encode($reattestEvidence, JSON_THROW_ON_ERROR);
$secondSource['discovery_signature'] = $reattestOldSignature;
$secondSource['last_error'] = 'No verified current event survived stale links.';
DB::table('event_sources')->insert($secondSource);
$reattestFake();
$secondResult = Artisan::call('events:reattest-discovered-venue', ['--auto' => true, '--apply' => true]);
$assert($secondResult === 0
    && DB::table('event_sources')->where('key', $secondKey)->value('url') === 'https://index-rows.example.com/events/'
    && $autoState->get('events:venue-reattest:auto-batch') === ['day' => now('UTC')->toDateString(), 'attempts' => 2],
    'The second scheduled attempt did not reverify a distinct stale venue: '.json_encode([
        'result' => $secondResult, 'output' => Artisan::output(),
        'url' => DB::table('event_sources')->where('key', $secondKey)->value('url'),
        'batch' => $autoState->get('events:venue-reattest:auto-batch'),
        'requests' => count(Http::recorded()) - $autoRequests,
    ]));
$autoRequests = count(Http::recorded());
$assert(Artisan::call('events:reattest-discovered-venue', ['--auto' => true, '--apply' => true]) === 0
    && count(Http::recorded()) === $autoRequests,
    'The unattended lane retried a venue already attempted today.');
$autoState->forget('events:venue-reattest:attempt:'.hash('sha256', $reattestKey));
DB::table('event_sources')->where('key', $reattestKey)->update([
    'url' => $reattestOld['url'], 'format' => $reattestOld['format'],
    'discovery_definition' => json_encode($reattestOld, JSON_THROW_ON_ERROR),
    'verification_evidence' => json_encode($reattestEvidence, JSON_THROW_ON_ERROR),
    'discovery_signature' => $reattestOldSignature,
]);
$reattestFake(true);
$assert(Artisan::call('events:reattest-discovered-venue', ['--auto' => true, '--apply' => true]) !== 0
    && DB::table('event_sources')->where('key', $reattestKey)->value('discovery_signature') === $reattestOldSignature
    && $autoState->get('events:venue-reattest:auto-batch') === ['day' => now('UTC')->toDateString(), 'attempts' => 3],
    'A failed unattended verification changed the signed source or lost its daily attempt marker.');
$thirdKey = 'venue-q996-1234567a';
$thirdSource = $secondSource;
$thirdSource['key'] = $thirdKey;
DB::table('event_sources')->insert($thirdSource);
$reattestFake();
$assert(Artisan::call('events:reattest-discovered-venue', ['--auto' => true, '--apply' => true]) === 0
    && DB::table('event_sources')->where('key', $thirdKey)->value('url') === $reattestOld['url']
    && $autoState->get('events:venue-reattest:auto-batch') === ['day' => now('UTC')->toDateString(), 'attempts' => 3]
    && str_contains(Artisan::output(), 'no_due_automatic_attempt'),
    'The third reserved attempt did not stop further provider requests that day.');
// A free nearby-map result is merely a lead. Only a direct website claim is
// queued, and the publisher still needs a full address and future event proof.
Cache::flush();
config(['services.geoapify.key' => 'synthetic-test-key', 'event_discovery.geoapify_venue_pilot' => [
    'enabled' => true, 'daily_credit_limit' => 2, 'shared_budget_ceiling' => 1000,
    'categories' => ['adult.nightclub'],
    'centers' => [['country_code' => 'GH', 'country_name' => 'Ghana', 'city' => 'Accra',
        'latitude' => 5.6037, 'longitude' => -0.1870]],
]]);
$mapFeature = static fn (string $id, string $website, string $country = 'gh', float $lat = 5.604): array => [
    'properties' => ['place_id' => $id, 'name' => 'Night Hall', 'website' => $website,
        'country_code' => $country, 'lat' => $lat, 'lon' => -0.187],
    'geometry' => ['coordinates' => [-0.187, $lat]],
];
Http::swap(new Factory);
Http::preventStrayRequests();
Http::fake(['https://api.geoapify.com/v2/places' => Http::response(['features' => [
    $mapFeature('valid-place', 'https://night-hall.example.com/'),
    $mapFeature('social-place', 'https://instagram.com/night-hall'),
    $mapFeature('wrong-country', 'https://other.example.com/', 'ng'),
    $mapFeature('far-away', 'https://far.example.com/', 'gh', 6.2),
    $mapFeature('missing-website', ''),
]])]);
$mapRequests = count(Http::recorded());
$geoLeads = app(App\Services\EventSources\GeoapifyVenueLeads::class);
$leads = $geoLeads->batch(microtime(true) + 20);
$assert(count($leads) === 1 && $leads[0]['id'] === 'gp-'.substr(hash('sha256', 'valid-place'), 0, 24)
    && $leads[0]['website'] === 'https://night-hall.example.com/'
    && $leads[0]['provider_authority'] === 'geoapify-venue-worker-v1',
    'The map lane admitted an off-country, far-away, social or websiteless listing: '.json_encode($leads)
        .'; error='.Cache::get('events:geoapify-leads:last-error', 'none')
        .'; key='.(config('services.geoapify.key') !== '' ? 'set' : 'missing')
        .'; requested='.(count(Http::recorded()) - $mapRequests)
        .'; slot='.(Cache::has('events:geoapify-leads:slot:v1:GH:Accra:adult.nightclub') ? 'set' : 'absent')
        .'; credits='.(int) Cache::get('events:geoapify-leads:budget:'.gmdate('Y-m-d'), 0));
$assert((int) Cache::get('places:geoapify:budget:'.gmdate('Y-m-d')) === 1
    && (int) Cache::get('events:geoapify-leads:budget:'.gmdate('Y-m-d')) === 1
    && count(Http::recorded()) === $mapRequests + 1,
    'Map lead discovery did not share the visitor budget or reserve one request.');
$assert($geoLeads->batch(microtime(true) + 20) === [] && count(Http::recorded()) === $mapRequests + 1,
    'A completed nearby-map slot was requested again instead of waiting for refresh.');
Cache::forget('events:geoapify-leads:slot:v1:GH:Accra:adult.nightclub');
Cache::put('places:geoapify:budget:'.gmdate('Y-m-d'), 1000, now()->addDay());
$assert($geoLeads->batch(microtime(true) + 20) === [] && count(Http::recorded()) === $mapRequests + 1,
    'Map leads exhausted the reserved visitor headroom.');
$addressGate = new ReflectionMethod(App\Services\EventSources\VenueCalendarVerifier::class, 'geoapifyLeadAddressVerified');
$verifier = app(App\Services\EventSources\VenueCalendarVerifier::class);
$assert($addressGate->invoke($verifier, $leads[0], ['name' => 'Night Hall']) === false
    && $addressGate->invoke($verifier, $leads[0], ['name' => 'Night Hall',
        'verified_address' => ['street' => 'Main Road', 'housenumber' => '1', 'postcode' => '12345']]) === true,
    'A map name or coordinates could bypass the independent official-address gate.');
$mapIdentityMethod = new ReflectionMethod(App\Services\EventSources\VenueCalendarVerifier::class, 'identity');
$publisherPlace = ['@type' => 'MusicVenue', 'name' => 'Night Hall',
    'address' => ['addressCountry' => 'GH', 'addressLocality' => 'Accra'],
    'geo' => ['latitude' => 5.604, 'longitude' => -0.187]];
$publisherPage = '<script type="application/ld+json">'.json_encode($publisherPlace).'</script>';
$mapIdentity = $mapIdentityMethod->invoke($verifier, $publisherPage, $leads[0], $leads[0]['website']);
$assert(($mapIdentity['publisher_geo_100m'] ?? false) === true
    && $addressGate->invoke($verifier, $leads[0], $mapIdentity) === true,
    'Exact country-matched publisher coordinates were not accepted as independent proof.');
$publisherPlace['geo']['latitude'] = 5.61;
$distantIdentity = $mapIdentityMethod->invoke($verifier,
    '<script type="application/ld+json">'.json_encode($publisherPlace).'</script>',
    $leads[0], $leads[0]['website']);
$assert(($distantIdentity['publisher_geo_100m'] ?? false) === false
    && $addressGate->invoke($verifier, $leads[0], $distantIdentity) === false,
    'Loose publisher coordinates passed the 100-metre map-lead identity gate.');
$rowId = DB::table('venue_calendar_candidates')->insertGetId(['host' => 'night-hall.example.com',
    'provider_item' => $leads[0]['id'], 'official_url' => $leads[0]['website'], 'country_code' => 'GH',
    'status' => 'needs_review', 'attempted_at' => now(), 'provider_evidence' => json_encode($leads[0]),
    'created_at' => now(), 'updated_at' => now()]);
$storedVenue = new ReflectionMethod(App\Services\EventSources\VenueCalendarDiscovery::class, 'storedVenue');
$row = DB::table('venue_calendar_candidates')->find($rowId);
$assert($storedVenue->invoke(app(VenueCalendarDiscovery::class), $row)['id'] === $leads[0]['id'],
    'A genuine map provider lead did not survive the durable queue.');
$forged = $leads[0];
$forged['provider_place_id'] = 'different-place';
DB::table('venue_calendar_candidates')->where('id', $rowId)->update(['provider_evidence' => json_encode($forged)]);
$assert($storedVenue->invoke(app(VenueCalendarDiscovery::class), DB::table('venue_calendar_candidates')->find($rowId)) === null,
    'A forged map provider identifier survived durable queue validation.');
$geoTrust = app(DiscoveredSourceTrust::class);
$geoIdentity = ['name' => 'Night Hall', 'country_code' => 'GH', 'verified_address' =>
    ['street' => 'Main Road', 'housenumber' => '1', 'postcode' => '12345']];
$geoDefinition = ['name' => 'Night Hall', 'url' => 'https://night-hall.example.com/events',
    'format' => 'jsonld', 'allowed_hosts' => ['night-hall.example.com'],
    'default_country_code' => 'GH', 'verified_venue_identity' => $geoIdentity,
    'enabled' => true, 'official' => true, 'auto_publish' => true];
$geoEvidence = ['authority' => 'geoapify-venue-worker-v1', 'provider_item' => $leads[0]['id'],
    'provider_place_id' => 'valid-place', 'origin_host' => 'night-hall.example.com',
    'claim_website' => 'https://night-hall.example.com/', 'claim_country' => 'GH', 'identity' => $geoIdentity];
DB::table('event_sources')->insert(['key' => 'venue-geoapify-test', 'name' => 'Night Hall',
    'url' => $geoDefinition['url'], 'format' => 'jsonld', 'enabled' => true, 'is_official' => true,
    'auto_publish' => true, 'verified_at' => now(), 'discovery_status' => 'verified',
    'discovery_definition' => json_encode($geoDefinition), 'verification_evidence' => json_encode($geoEvidence),
    'discovery_signature' => $geoTrust->signature($geoDefinition, $geoEvidence),
    'created_at' => now(), 'updated_at' => now()]);
$assert(isset($geoTrust->definitions()['venue-geoapify-test']),
    'A separately attested map-authority venue could not load as a verified source.');
$weakEvidence = $geoEvidence;
unset($weakEvidence['identity']['verified_address']);
DB::table('event_sources')->where('key', 'venue-geoapify-test')->update([
    'verification_evidence' => json_encode($weakEvidence),
    'discovery_signature' => $geoTrust->signature($geoDefinition, $weakEvidence)]);
$assert(! isset($geoTrust->definitions()['venue-geoapify-test']),
    'A newly signed map-authority source without publisher address proof was loaded.');
(require database_path('migrations/2026_12_06_180000_add_verified_calendar_discovery.php'))->down();
$assert(! Schema::hasTable('venue_calendar_candidates') && ! Schema::hasColumn('event_sources', 'discovery_definition'), 'Discovery migration rollback failed.');
echo "PASS {$checks} checks: automatic verified publication, source identity and venue binding, explicit clock offsets, signed dynamic definitions, static precedence, public raster/booking links, private DNS, durable quotas/cursors, no repeated hosts, quiet review, locks and rollback. In-memory/fake HTTP only; no live messages or paid requests.\n";
