<?php

use App\Services\EventSources\AnnouncedEventNormalizer;
use App\Services\EventSources\ConfiguredEventSources;
use App\Services\EventSources\EventFeedParser;
use App\Services\EventSources\EventSourceFetcher;
use App\Services\EventSources\PublicHostResolver;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

require dirname(__DIR__, 2).'/vendor/autoload.php';
putenv('APP_ENV=testing');
putenv('CACHE_STORE=array');
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
config(['cache.default' => 'array']);
Cache::flush();
$app->instance(PublicHostResolver::class, new class extends PublicHostResolver {
    public function resolve(string $host): array { return ['8.8.8.8']; }
});
$checks = 0;
$check = static function (bool $okay, string $message) use (&$checks): void {
    if (! $okay) throw new RuntimeException($message);
    $checks++;
};
$source = [
    'url' => 'https://theatre.example.com/api/repertoire', 'format' => 'teapp-public',
    'enabled' => true, 'fetch_enabled' => true, 'official' => true, 'auto_publish' => true,
    'verified_at' => '2026-12-16', 'allowed_hosts' => ['theatre.example.com'],
    'artwork_hosts' => ['images.example.com'], 'ticket_hosts' => ['theatre.example.com'],
    'default_timezone' => 'Europe/Warsaw', 'default_country_code' => 'PL',
    'default_city' => 'Bielsko-Biała', 'default_venue_address' => '1 Main Street, Bielsko-Biała',
    'verified_venue_identity' => [
        'names' => ['officialtheatre'], 'name' => 'Official Theatre', 'country_code' => 'PL',
        'country_names' => ['pl', 'poland'], 'city' => 'Bielsko-Biała',
        'latitude' => 49.82, 'longitude' => 19.04,
    ],
];
config(['event_sources.sources.teapp-test' => $source]);
$check(app(ConfiguredEventSources::class)->definition('teapp-test')['format'] === 'teapp-public',
    'A vetted repertoire source was rejected by source configuration.');
$event = static fn ($id, $title, $slug, $date, $other = false) => [
    'repertoireEventId' => $id, 'title' => $title, 'date' => $date,
    'hiddenFromRepertoire' => false, 'status' => 'open', 'duration' => 80,
    'showEvent' => ['slug' => $slug, 'title' => $title],
    'stage' => ['name' => 'Main Stage', 'isOtherPlace' => $other],
];
$feed = ['events' => [
    $event('11111111-1111-4111-8111-111111111111', 'First Live', 'first-live', '2027-01-20T19:00:00.000Z'),
    $event('22222222-2222-4222-8222-222222222222', 'Second Stage', 'second-stage', '2027-01-21T19:00:00.000Z'),
    $event('33333333-3333-4333-8333-333333333333', 'Other Place', 'other-place', '2027-01-22T19:00:00.000Z', true),
]];
$image = imagecreatetruecolor(200, 300);
ob_start(); imagepng($image); $raster = ob_get_clean(); imagedestroy($image);
$details = 0;
Http::swap(new Factory);
Http::preventStrayRequests();
Http::fake(function ($request) use ($feed, $raster, &$details) {
    $url = $request->url();
    if ($url === 'https://theatre.example.com/api/repertoire') {
        return Http::response($feed, 200);
    }
    if (str_starts_with($url, 'https://theatre.example.com/spektakl/')) {
        $details++;
        $slug = basename($url);
        $title = match ($slug) { 'first-live' => 'First Live', 'second-stage' => 'Second Stage', default => 'Other Place' };
        return Http::response('<meta property="og:title" content="'.$title.' | Official Theatre">'
            .'<meta property="og:image" content="https://images.example.com/'.$slug.'.png">', 200);
    }
    if (str_starts_with($url, 'https://images.example.com/')) {
        return Http::response($raster, 200, ['Content-Type' => 'image/png']);
    }
    return Http::response('', 404);
});
$fetcher = app(EventSourceFetcher::class);
$parser = app(EventFeedParser::class);
$body = $fetcher->fetch([...$source, '_timeout' => 12]);
$rows = $parser->parse($body, 'teapp-public', $source['url'], [
    'allowed_hosts' => $source['allowed_hosts'], 'artwork_hosts' => $source['artwork_hosts'],
    'verified_venue_identity' => $source['verified_venue_identity'],
    'country_code' => $source['default_country_code'], 'timezone' => $source['default_timezone'],
    'city' => $source['default_city'], 'default_venue_address' => $source['default_venue_address'],
]);
$check(count($rows) === 2 && $details === 2, 'The official repertoire did not yield two illustrated, on-site performances.');
$check($rows[0]['source_url'] === 'https://theatre.example.com/spektakl/first-live'
    && $rows[0]['artwork_url'] === 'https://images.example.com/first-live.png',
    'The exact show page and raster were not bound to its occurrence.');
$check(str_ends_with($rows[0]['start_date'], '+01:00') && str_ends_with($rows[0]['end_date'], '+01:00'),
    'The explicit UTC date and duration were not converted to the verified venue zone.');
$check(app(AnnouncedEventNormalizer::class)->normalize($rows[0], $source)['country_code'] === 'PL',
    'The imported show was not bound to its verified Polish venue.');
$check($parser->reviewIssues() !== [], 'An off-venue performance was not held for review.');
$fetcher->fetch([...$source, '_timeout' => 12]);
$check($details === 2, 'Already validated show artwork should be cached across refreshes.');

echo "PASS {$checks} verified public repertoire checks.\n";
