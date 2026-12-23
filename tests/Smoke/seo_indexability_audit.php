<?php

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
config(['app.url' => 'https://9yttrybe.com', 'database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:', 'cache.default' => 'array']);
DB::purge('sqlite'); DB::setDefaultConnection('sqlite'); Cache::flush();
Http::preventStrayRequests();

$check = static function (bool $ok, string $reason): void { if (! $ok) throw new RuntimeException($reason); };
$base = 'https://9yttrybe.com';
$paths = ['/', '/events', '/news', '/places', '/blog'];
$guide = '/news/new-entertainment-event-dates-in-accra';
$event = '/events/accra-live';
$sitemap = '<?xml version="1.0" encoding="UTF-8"?><urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"><url><loc>'.$base.'</loc></url><url><loc>'.$base.$guide.'</loc></url><url><loc>'.$base.$event.'</loc></url></urlset>';
$html = static fn (string $path, bool $noindex = false) => '<html><head><link rel="canonical" href="'.$base.($path === '/' ? '' : $path).'"><meta name="robots" content="'.($noindex ? 'noindex, follow' : 'index, follow').'"></head><body>Useful content</body></html>';
$responses = [$base.'/robots.txt' => Http::response("User-agent: *\nAllow: /\nSitemap: {$base}/sitemap.xml\n", 200), $base.'/sitemap.xml' => Http::response($sitemap, 200)];
foreach ([...$paths, $guide] as $path) $responses[$base.$path] = Http::response($html($path), 200);
$eventHtml = $html($event).'<script type="application/ld+json">'.json_encode([
    '@context' => 'https://schema.org', '@type' => 'Event', 'name' => 'Accra Live',
    'startDate' => '2027-01-01T20:00:00+00:00', 'location' => ['@type' => 'Place', 'name' => 'Accra Arena'],
]).'</script>';
$responses[$base.$event] = Http::response($eventHtml, 200);
Http::fake(static function ($request) use (&$responses) {
    return $responses[$request->url()] ?? Http::response('', 404);
});
$check(Artisan::call('seo:audit-indexability') === 0, 'healthy crawl signals failed the audit');
$result = Cache::get('seo:indexability:last-audit');
$check($result['status'] === 'healthy' && $result['checks']['original_guides_in_sitemap'] === 1
    && $result['checks']['event_pages_in_sitemap'] === 1 && $result['checks']['sample_event_schema'] === true
    && $result['checks']['news'] === true && $result['checks'][trim($guide, '/')] === true,
    'audit missed a valid original guide, canonical or sitemap');

$responses[$base.$event] = Http::response($html($event), 200);
$check(Artisan::call('seo:audit-indexability') === 1, 'an event missing structured data did not fail the audit');
$result = Cache::get('seo:indexability:last-audit');
$check(in_array('sample_event_schema', $result['failed_checks'], true), 'event schema failure was not recorded');
$responses[$base.$event] = Http::response($eventHtml, 200);

$responses[$base.'/news'] = Http::response($html('/news', true), 200);
$check(Artisan::call('seo:audit-indexability') === 1, 'a noindex news page did not fail the audit');
$result = Cache::get('seo:indexability:last-audit');
$check($result['status'] === 'failed' && in_array('news', $result['failed_checks'], true)
    && ! str_contains(json_encode($result), 'Useful content'),
    'audit did not retain a privacy-safe, actionable failure');

echo "PASS site-side SEO eligibility checks; fake HTTP, memory cache and SQLite only.\n";
