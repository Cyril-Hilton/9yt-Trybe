<?php

/** Memory-only homepage count, scope, progressive cards and weekend parity checks. */
use App\Http\Controllers\Public\EventController;
use App\Models\Event;
use App\Services\News\NewsService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;

$root = dirname(__DIR__, 2);
require $root.'/vendor/autoload.php';
foreach (['APP_ENV' => 'testing', 'DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => ':memory:', 'CACHE_STORE' => 'array', 'SESSION_DRIVER' => 'array', 'LOG_CHANNEL' => 'null'] as $key => $value) {
    putenv($key.'='.$value);
}
$app = require $root.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:', 'cache.default' => 'array', 'session.driver' => 'array', 'logging.default' => 'null']);
DB::purge();
Http::preventStrayRequests();
Carbon::setTestNow('2026-12-06 12:00:00 UTC');
$checks = 0;
$check = function (bool $condition, string $label) use (&$checks): void {
    if (! $condition) {
        throw new RuntimeException('FAIL: '.$label);
    } $checks++;
};
$check(DB::connection()->getDatabaseName() === ':memory:', 'database isolation');
Schema::create('companies', function (Blueprint $table) {
    $table->id();
    $table->string('name');
});
Schema::create('platform_settings', function (Blueprint $table) {
    $table->id();
    $table->string('key');
    $table->text('value');
    $table->string('type');
});
Schema::create('events', function (Blueprint $table) {
    $table->id();
    $table->unsignedBigInteger('company_id')->nullable();
    $table->string('title');
    $table->string('slug');
    $table->string('status');
    $table->dateTime('start_date');
    $table->dateTime('end_date');
    $table->string('timezone');
    $table->string('country_code');
    $table->string('city');
    $table->string('region')->nullable();
    $table->string('venue_name')->nullable();
    $table->string('venue_address')->nullable();
    $table->decimal('venue_latitude', 10, 6)->nullable();
    $table->decimal('venue_longitude', 10, 6)->nullable();
    $table->string('banner_image')->nullable();
    $table->boolean('time_to_be_confirmed')->default(false);
    $table->softDeletes();
});
Schema::create('event_tickets', function (Blueprint $table) {
    $table->id();
    $table->unsignedBigInteger('event_id');
    $table->integer('order')->default(0);
});
Schema::create('categories', function (Blueprint $table) {
    $table->id();
    $table->string('name');
});
Schema::create('event_category', function (Blueprint $table) {
    $table->unsignedBigInteger('event_id');
    $table->unsignedBigInteger('category_id');
    $table->timestamps();
});
$base = ['company_id' => null, 'status' => 'approved', 'start_date' => '2026-12-06 14:00:00', 'end_date' => '2026-12-07 01:00:00', 'timezone' => 'Africa/Accra', 'country_code' => 'GH', 'city' => 'Accra', 'region' => 'Greater Accra', 'venue_name' => 'Fixture Venue', 'venue_address' => 'Fixture Address', 'banner_image' => 'https://venue.example.org/show-poster.jpg'];
for ($i = 1; $i <= 40; $i++) {
    DB::table('events')->insert([...$base, 'title' => sprintf('Fixture event %02d', $i), 'slug' => 'fixture-'.$i, 'start_date' => '2026-12-06 14:'.sprintf('%02d', $i).':00']);
}
DB::table('events')->insert([...$base, 'title' => 'Other city', 'slug' => 'kumasi', 'city' => 'Kumasi']);
DB::table('events')->insert([...$base, 'title' => 'Paris fixture', 'slug' => 'paris', 'country_code' => 'FR', 'city' => 'Paris', 'region' => 'Île-de-France', 'timezone' => 'Europe/Paris']);
DB::table('events')->insert([...$base, 'title' => 'Next weekend fixture', 'slug' => 'next-weekend', 'start_date' => '2026-12-12 14:00:00', 'end_date' => '2026-12-12 23:00:00']);
$news = new class extends NewsService
{
    public function getLandingArticles(string $scope = 'for-you', string $location = 'Ghana'): array
    {
        return [];
    }
};
$controller = app(EventController::class);
$home = function (string $query) use ($app, $controller, $news) {
    $request = Request::create('https://9yttrybe.com/?'.$query);
    $app->instance('request', $request);

    return $controller->home($request, $news);
};
$view = $home('country=GH&city=Accra&filter=today');
$data = $view->getData();
$check($data['eventTotal'] === 40 && $data['events']->count() === 24, 'selected total is independent of the 24-card bound');
$html = $view->render();
preg_match('~<template data-event-more-template>(.*?)</template>~s', $html, $template);
$visible = str_replace($template[0], '', $html);
$check(substr_count($visible, 'data-event-card') === 12 && substr_count($template[1], 'data-event-card') === 12, '12 initial cards and exactly 12 deferred cards');
$check(substr_count($template[1], 'data-event-image-src=') === 12 && ! preg_match('/\ssrc=/', $template[1]), 'deferred images have no network-loading src');
$check(! str_contains($html, 'Fixture event 25') && str_contains($html, 'Browse all 40 events'), 'nothing beyond 24 renders and full-count CTA is visible');
$check(str_contains($html, 'Show 12 more events') && str_contains($html, 'Showing 12 of 40'), 'native expansion action describes the actual list');
parse_str(parse_url($data['eventsBrowseUrl'], PHP_URL_QUERY), $browse);
$check($browse['country'] === 'GH' && $browse['city'] === 'Accra' && $browse['filter'] === 'today', 'browse link retains location and date selection');
$check(str_contains($html, '<strong>40</strong>'), 'hero displays true total rather than limited card count');
preg_match('~<script id="event-discovery-context" type="application/json">(.*?)</script>~s', $html, $context);
$context = json_decode($context[1], true);
$check($context['country'] === 'GH' && $context['city'] === 'Accra' && ! isset($context['cache_key']) && count($context) === 9, 'only the requested safe discovery fields reach client context');
$check(! str_contains($html, 'id="explore-city"') && str_contains($html, 'id="place-radius"'), 'Ghana-only places picker is removed while radius selection remains');
preg_match('~<video\b[^>]*>.*?</video>~s', $html, $video);
$check(! str_contains($video[0], ' autoplay') && str_contains($video[0], 'preload="none"') && ! preg_match('/<source[^>]*\ssrc=/', $video[0]), 'hero video does not preload clips on slow connections');
$world = $home('scope=world&filter=today')->getData();
$check($world['eventTotal'] === 42 && str_contains($world['eventsBrowseUrl'], 'scope=world'), 'world scope has its own correct total and browse URL');
$paris = $home('country=FR&city=Paris')->getData();
$check($paris['eventTotal'] === 1 && $paris['events'][0]->city === 'Paris', 'selected city never falls back globally');
$weekend = $home('country=GH&city=Accra&filter=this_weekend')->getData();
$check($weekend['eventTotal'] === 40, 'Sunday this-weekend includes current weekend rather than jumping ahead');
$method = new ReflectionMethod($controller, 'applyDiscoveryDateFilter');
$request = Request::create('/events?filter=this_weekend');
$query = Event::approved()->upcoming()->where('country_code', 'GH')->where('city', 'Accra');
$method->invoke($controller, $query, $request);
$check($query->count() === 40, 'shared listing filter matches homepage Sunday selection');
Carbon::setTestNow('2026-12-07 12:00:00 UTC');
$query = Event::approved()->upcoming()->where('country_code', 'GH')->where('city', 'Accra');
$method->invoke($controller, $query, $request);
$check($query->count() === 1, 'weekday this-weekend selects the upcoming weekend');
DB::table('events')->insert([...$base, 'title' => 'Long running fixture', 'slug' => 'long-running',
    'start_date' => '2026-12-02 18:00:00', 'end_date' => '2026-12-20 22:00:00']);
DB::table('events')->insert([...$base, 'title' => 'Tonight fixture', 'slug' => 'tonight-fixture',
    'start_date' => '2026-12-07 18:00:00', 'end_date' => '2026-12-08 02:00:00']);
$current = $home('country=GH&city=Accra')->getData();
$check($current['events']->first()->slug === 'tonight-fixture' && $current['events']->last()->slug === 'long-running',
    'An old start date leads the current event feed ahead of tonight and tomorrow.');
$check(str_contains($home('country=GH&city=Accra')->render(), 'HAPPENING NOW'),
    'A still-running event is shown with its old start date instead of an ongoing label.');
$check(count(Http::recorded()) === 0, 'homepage remains independent of external providers');
Carbon::setTestNow();
echo "PASS {$checks} homepage progressive-list checks. Memory database, no mail or external requests.\n";
