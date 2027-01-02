<?php

use App\Http\Middleware\GrowthMetrics;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Database\Schema\Blueprint;

$testRoot = getenv('TRYBE_APP_ROOT') ?: dirname(__DIR__, 2);
require $testRoot.'/vendor/autoload.php';
foreach (['APP_ENV' => 'testing', 'DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => ':memory:', 'CACHE_STORE' => 'array', 'SESSION_DRIVER' => 'array', 'LOG_CHANNEL' => 'null'] as $key => $value) {
    putenv($key.'='.$value);
}
$app = require $testRoot.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
set_exception_handler(static function (Throwable $error): void {
    fwrite(STDERR, 'FAIL '.get_class($error).': '.$error->getMessage()."\n");
    exit(1);
});
config(['cache.default' => 'array', 'app.key' => 'test-growth-metrics-secret',
    'database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
DB::setDefaultConnection('sqlite');
DB::purge('sqlite');
Cache::flush();
Schema::create('growth_daily_metrics', function (Blueprint $table) {
    $table->date('day')->primary();
    $table->json('metrics');
    $table->timestamps();
});
Schema::create('growth_visit_markers', function (Blueprint $table) {
    $table->date('day');
    $table->char('digest', 64);
    $table->timestamp('created_at');
    $table->primary(['day', 'digest']);
});

$check = static function (bool $condition, string $label): void {
    if (! $condition) {
        throw new RuntimeException($label);
    }
};
$sessions = [];
$visit = static function (string $path, ?string $sessionId, string $referrer = '', string $agent = 'Mozilla/5.0') use (&$sessions) {
    $request = Request::create('https://9yttrybe.com'.$path, 'GET', [], [], [], [
        'HTTP_USER_AGENT' => $agent,
        'HTTP_REFERER' => $referrer,
    ]);
    if ($sessionId !== null) {
        if (! isset($sessions[$sessionId])) {
            $sessions[$sessionId] = new Store('growth-test', new ArraySessionHandler(120));
            $sessions[$sessionId]->setId($sessionId);
        }
        $request->setLaravelSession($sessions[$sessionId]);
    }
    return (new GrowthMetrics)->handle($request, static fn () => new Response('ok', 200));
};

$browserOne = str_repeat('a', 40);
$browserTwo = str_repeat('b', 40);
$visit('/events', $browserOne, 'https://www.google.com/search?q=events');
$visit('/news', $browserOne);
$visit('/places/accra', $browserTwo, 'https://www.bing.com/search?q=accra+places');
$visit('/events', null);
$visit('/events', 'crawler', '', 'Googlebot/2.1');
$visit('/events', 'server-job', '', 'GuzzleHttp/7');
$visit('/news', 'link-preview', '', 'Snap URL Preview Service; bot; snapchat');
$day = gmdate('Y-m-d');
$metrics = app(\App\Services\Operations\GrowthMetricStore::class)->forDay($day);
$check($metrics['views'] === 4 && $metrics['visits'] === 2, 'visits count distinct browser sessions while views count page loads');
$check(($metrics['first_visit_sections']['events'] ?? 0) === 1
    && ($metrics['first_visit_sections']['places'] ?? 0) === 1
    && ! isset($metrics['first_visit_sections']['news']),
    'entry sections count a session only where it first arrived, not on later page views');
$check($metrics['sources']['search'] === 2 && $metrics['visit_sources']['search'] === 2, 'first search landings count search visits');
$check(($metrics['search_landing_pages']['events'] ?? 0) === 1 && ($metrics['search_landing_pages']['places'] ?? 0) === 1
    && ($metrics['search_first_visits']['events'] ?? 0) === 1 && ($metrics['search_first_visits']['places'] ?? 0) === 1,
    'search landings are attributed by content section without storing URLs');
$check($metrics['pages']['events'] === 2 && $metrics['pages']['news'] === 1 && $metrics['pages']['places'] === 1, 'public page groups remain tracked');
$check(($metrics['section_visits']['events'] ?? 0) === 1
    && ($metrics['section_visits']['news'] ?? 0) === 1
    && ($metrics['section_visits']['places'] ?? 0) === 1,
    'each browser session counts once in every section it actually opens');
$check(! str_contains(json_encode($metrics), $browserOne) && ! str_contains(json_encode($metrics), $browserTwo), 'aggregate metrics contain no raw session IDs');
$check(DB::table('growth_visit_markers')->where('day', $day)->where('digest', hash_hmac('sha256', $browserOne, config('app.key')))->exists(), 'visit marker uses a keyed digest');
$visit('/news', $browserTwo, 'https://www.google.com/search?q=music');
$metrics = app(\App\Services\Operations\GrowthMetricStore::class)->forDay($day);
$check(($metrics['search_landing_pages']['news'] ?? 0) === 1 && !isset($metrics['search_first_visits']['news'])
    && $metrics['visits'] === 2, 'a later search referral adds a page view but not a second first visit');
$check($visit('/events', $browserOne)->getStatusCode() === 200, 'measurement never blocks page delivery');
$metrics = app(\App\Services\Operations\GrowthMetricStore::class)->forDay($day);
$check($metrics['views'] === 6 && $metrics['visits'] === 2, 'returning sessions add views but no second daily visit');
Cache::flush();
$check(app(\App\Services\Operations\GrowthMetricStore::class)->forDay($day)['visits'] === 2,
    'clearing temporary application cache does not reset measured visits');
$visit('/events', $browserOne);
$metrics = app(\App\Services\Operations\GrowthMetricStore::class)->forDay($day);
$check($metrics['views'] === 7 && $metrics['visits'] === 2, 'daily visit markers survive cache clearing');
$check(($metrics['section_visits']['events'] ?? 0) === 1,
    'returning to an opened section does not inflate section visits');

$search = static function (string $query, array $outcome) use ($browserOne): void {
    $request = Request::create('https://9yttrybe.com/search?q='.rawurlencode($query), 'GET', [], [], [], [
        'HTTP_USER_AGENT' => 'Mozilla/5.0',
    ]);
    $session = new Store('growth-test', new ArraySessionHandler(120));
    $session->setId($browserOne);
    $request->setLaravelSession($session);
    (new GrowthMetrics)->handle($request, static function ($request) use ($outcome) {
        $request->attributes->set('growth_search_outcome', $outcome);

        return new Response('results', 200);
    });
};
$search('private event words', ['empty' => false, 'groups' => ['events', 'news', 'events', 'untrusted']]);
$search('no result words', ['empty' => true, 'groups' => []]);
$metrics = app(\App\Services\Operations\GrowthMetricStore::class)->forDay($day);
$check(($metrics['pages']['search'] ?? 0) === 2 && $metrics['visits'] === 2
    && ($metrics['section_visits']['search'] ?? 0) === 1
    && ($metrics['search_submissions'] ?? 0) === 2 && ($metrics['search_no_results'] ?? 0) === 1
    && ($metrics['search_results_by_group']['events'] ?? 0) === 1
    && ($metrics['search_results_by_group']['news'] ?? 0) === 1
    && ! isset($metrics['search_results_by_group']['untrusted']),
    'Search result pages and anonymous outcome groups were not aggregated correctly.');
$check(! str_contains(json_encode($metrics), 'private event words')
    && ! str_contains(json_encode($metrics), 'no result words'),
    'Search text leaked into anonymous growth metrics.');

$visit('/news?utm_medium=email', str_repeat('c', 40));
$visit('/places', str_repeat('d', 40), 'https://l.instagram.com/redirect');
$visit('/events', str_repeat('e', 40), 'https://wa.me/123456789');
$visit('/events?utm_medium%5B%5D=bogus', str_repeat('f', 40));
$metrics = app(\App\Services\Operations\GrowthMetricStore::class)->forDay($day);
$check(($metrics['visit_sources']['tagged_email'] ?? 0) === 1
    && ($metrics['visit_sources']['social'] ?? 0) === 1
    && ($metrics['visit_sources']['messaging'] ?? 0) === 1
    && ($metrics['visit_sources']['direct_or_unknown'] ?? 0) === 1,
    'Entry attribution did not distinguish campaign, social, messaging and unknown visits.');
$visit('/events', str_repeat('g', 40), '', 'Mozilla/5.0 (iPhone) Snapchat/14.36.1.0');
$metrics = app(\App\Services\Operations\GrowthMetricStore::class)->forDay($day);
$check(($metrics['visit_sources']['social'] ?? 0) === 2,
    'A real Snapchat in-app browser visit with no referrer should count as social.');
$visit('/events/nimo-live?utm_source=instagram&utm_medium=social&utm_campaign=december_events', str_repeat('h', 40));
$visit('/events/nimo-live?utm_source=tiktok&utm_medium=social&utm_campaign=december_events', str_repeat('i', 40));
$metrics = app(\App\Services\Operations\GrowthMetricStore::class)->forDay($day);
$check(($metrics['social_platform_visits']['instagram'] ?? 0) === 2
    && ($metrics['social_platform_visits']['tiktok'] ?? 0) === 1
    && ($metrics['social_platform_entry_sections']['instagram']['events'] ?? 0) === 1
    && ($metrics['social_platform_entry_sections']['instagram']['places'] ?? 0) === 1
    && ($metrics['social_platform_entry_sections']['tiktok']['events'] ?? 0) === 1,
    'Tracked Instagram and TikTok links should count distinct entry visits by platform.');
$visit('/events/nimo-live?utm_source=facebook&utm_medium=social', str_repeat('k', 40));
$visit('/news', str_repeat('l', 40), 'https://l.facebook.com/redirect');
$visit('/events/nimo-live?utm_source=x&utm_medium=social', str_repeat('m', 40));
$visit('/places', str_repeat('n', 40), 'https://t.co/example');
$metrics = app(\App\Services\Operations\GrowthMetricStore::class)->forDay($day);
$check(($metrics['social_platform_visits']['facebook'] ?? 0) === 2
    && ($metrics['social_platform_visits']['x'] ?? 0) === 2
    && ($metrics['social_platform_entry_sections']['facebook']['events'] ?? 0) === 1
    && ($metrics['social_platform_entry_sections']['facebook']['news'] ?? 0) === 1
    && ($metrics['social_platform_entry_sections']['x']['events'] ?? 0) === 1
    && ($metrics['social_platform_entry_sections']['x']['places'] ?? 0) === 1,
    'Facebook and X campaign or referral entries should be tracked by platform.');
$visit('/events/nimo-live?utm_source=instagram&utm_medium=social', str_repeat('j', 40), 'https://www.google.com/search?q=nimo');
$metrics = app(\App\Services\Operations\GrowthMetricStore::class)->forDay($day);
$check(($metrics['social_platform_visits']['instagram'] ?? 0) === 2,
    'A search-referred visit carrying a social tag must not be credited to Instagram.');
$store = app(\App\Services\Operations\GrowthMetricStore::class);
$digest = hash_hmac('sha256', $browserOne, config('app.key'));
$check($store->recordInterest($day, 'events', $digest)
    && ! $store->recordInterest($day, 'events', $digest)
    && $store->recordInterest($day, 'news', $digest)
    && ! $store->recordInterest($day, 'arbitrary-query', $digest),
    'Navigation interest should be allowlisted and deduplicated per session and category.');
$metrics = $store->forDay($day);
$check(($metrics['interest_clicks']['events'] ?? 0) === 1
    && ($metrics['interest_clicks']['news'] ?? 0) === 1
    && ! str_contains(json_encode($metrics), $browserOne),
    'Navigation counts should be aggregate only, without session IDs or arbitrary text.');
$interestRequest = Request::create('/api/growth/interest', 'POST', ['interest' => 'tickets']);
$interestSession = new Store('growth-test', new ArraySessionHandler(120));
$interestSession->setId($browserTwo);
$interestRequest->setLaravelSession($interestSession);
$interestResponse = (new \App\Http\Controllers\Public\GrowthInterestController)->__invoke($interestRequest, $store);
$check($interestResponse->getStatusCode() === 204
    && ($store->forDay($day)['interest_clicks']['tickets'] ?? 0) === 1,
    'The tracking endpoint should accept an allowlisted category without storing visitor text.');

$beforeSeoLandings = $store->forDay($day);
foreach (['/today', '/this-weekend', '/locations/greater-accra'] as $index => $path) {
    $visit($path, str_repeat((string) ($index + 1), 40), 'https://www.google.com/search?q=events');
}
$afterSeoLandings = $store->forDay($day);
$check($afterSeoLandings['views'] === $beforeSeoLandings['views'] + 3
    && $afterSeoLandings['visits'] === $beforeSeoLandings['visits'] + 3
    && ($afterSeoLandings['pages']['events'] ?? 0) === ($beforeSeoLandings['pages']['events'] ?? 0) + 3
    && ($afterSeoLandings['visit_sources']['search'] ?? 0) === ($beforeSeoLandings['visit_sources']['search'] ?? 0) + 3
    && ($afterSeoLandings['search_first_visits']['events'] ?? 0) === ($beforeSeoLandings['search_first_visits']['events'] ?? 0) + 3,
    'Indexable event landing pages must count organic entry visits in event and search metrics.');

$prior = $store->forDay($day);
$unmeasuredSession = str_repeat('z', 40);
$visit('/user/login', $unmeasuredSession, 'https://www.google.com/search?q=9yttrybe');
$check($store->forDay($day)['visits'] === $prior['visits'],
    'An unmeasured sign-in page must not inflate public-page visits.');
$visit('/events/night', $unmeasuredSession, 'https://9yttrybe.com/user/login');
$afterFirstTouch = $store->forDay($day);
$check($afterFirstTouch['visits'] === $prior['visits'] + 1
    && ($afterFirstTouch['visit_sources']['search'] ?? 0) === ($prior['visit_sources']['search'] ?? 0) + 1
    && ($afterFirstTouch['sources']['internal'] ?? 0) === ($prior['sources']['internal'] ?? 0) + 1
    && ($afterFirstTouch['search_first_visits']['events'] ?? 0) === ($prior['search_first_visits']['events'] ?? 0) + 1
    && ($afterFirstTouch['first_touch_recovered'] ?? 0) === ($prior['first_touch_recovered'] ?? 0) + 1,
    'An external first touch through an unmeasured page was lost when the visitor opened an event.');
$check(! str_contains(json_encode($afterFirstTouch), '9yttrybe.com/user/login')
    && ! str_contains(json_encode($afterFirstTouch), 'search?q=9yttrybe')
    && ! str_contains(json_encode($sessions[$unmeasuredSession]->all()), 'google.com'),
    'First-touch tracking retained a raw referrer or URL.');

$jsonRequest = Request::create('https://9yttrybe.com/user/login', 'GET', [], [], [], [
    'HTTP_USER_AGENT' => 'Mozilla/5.0',
    'HTTP_REFERER' => 'https://www.google.com/search?q=private',
]);
$jsonSession = new Store('growth-test', new ArraySessionHandler(120));
$jsonSession->setId(str_repeat('w', 40));
$jsonRequest->setLaravelSession($jsonSession);
(new GrowthMetrics)->handle($jsonRequest, static fn () => new Response('{}', 200, ['Content-Type' => 'application/json']));
$check(! $jsonSession->has('growth:first-touch'),
    'A JSON response without an Accept header must not become a first-touch page.');

$oldSession = str_repeat('y', 40);
$visit('/user/login', $oldSession, 'https://www.google.com/search?q=old');
$sessions[$oldSession]->put('growth:first-touch', ['day' => '2000-01-01', 'source' => 'search', 'platform' => null]);
$visit('/events', $oldSession, 'https://9yttrybe.com/user/login');
$afterOld = $store->forDay($day);
$check(($afterOld['visit_sources']['internal'] ?? 0) === ($afterFirstTouch['visit_sources']['internal'] ?? 0) + 1,
    'A previous-day first-touch hint must not change a new day of attribution.');

$contentBaseline = $store->forDay($day);
$visit('/events/nimo-live?utm_source=instagram&private_search_text=never-save-this', $browserOne);
$visit('/events/nimo-live', $browserOne);
$visit('/events/strut-saturdays-wDriWcYw', $browserOne);
$visit('/news/accra-nights', $browserOne);
$visit('/places/north-legon', $browserOne);
$visit('/places/AU/sydney', $browserOne);
$visit('/events/calendar', $browserOne);
$visit('/user/login', $browserOne);
$visit('/events/no-bot-page', 'crawler-2', '', 'Googlebot/2.1');
$content = $store->forDay($day);
$pages = $content['public_content_views'] ?? [];
$check(($pages['events/nimo-live']['views'] ?? 0) === ($contentBaseline['public_content_views']['events/nimo-live']['views'] ?? 0) + 2
    && ($pages['news/accra-nights']['views'] ?? 0) === 1
    && ($pages['events/strut-saturdays-wDriWcYw']['views'] ?? 0) === 1
    && ($pages['places/north-legon']['views'] ?? 0) === 1
    && ($pages['places/AU/sydney']['views'] ?? 0) === 1
    && ! isset($pages['events/calendar']) && ! isset($pages['events/no-bot-page'])
    && $content['visits'] === $contentBaseline['visits'],
    'Only real public detail pages should increment content views without changing visit totals.');
$check(! str_contains(json_encode($pages), 'never-save-this')
    && ! str_contains(json_encode($pages), $browserOne)
    && ! str_contains(json_encode($pages), 'utm_source'),
    'Public content counters retained a query, session or campaign string.');
$ranked = \App\Services\Operations\GrowthMetricStore::topPublicPages($content, 'events');
$check(($ranked[0]['url'] ?? null) === '/events/nimo-live'
    && ($ranked[0]['views'] ?? 0) >= 2
    && \App\Services\Operations\GrowthMetricStore::topPublicPages($content, 'news')[0]['url'] === '/news/accra-nights',
    'The daily report cannot rank the most opened public content.');
$store->record($day, 'events', 'direct_or_unknown', 1, null, null, null, null, null,
    'events/not-public?search=private');
$check(! isset(($store->forDay($day)['public_content_views'] ?? [])['events/not-public?search=private']),
    'The store accepted an arbitrary or query-bearing page key.');
$visitsBeforeBound = $store->forDay($day)['visits'];
for ($index = 0; $index < 130; $index++) {
    $store->record($day, 'events', 'direct_or_unknown', 1, null, null, null, null, null,
        'events/one-off-'.str_pad((string) $index, 3, '0', STR_PAD_LEFT));
}
$bounded = $store->forDay($day);
$check(count($bounded['public_content_views'] ?? []) <= 128
    && $bounded['visits'] === $visitsBeforeBound
    && count(\App\Services\Operations\GrowthMetricStore::topPublicPages($bounded, 'events')) <= 10,
    'A large public calendar grew the daily content table without bound or inflated visits.');
$check(($bounded['public_content_views']['events/one-off-129']['error'] ?? 0) > 0,
    'A replacement count must expose its approximation instead of presenting it as exact.');

echo "Growth visit measurement passed.\n";
