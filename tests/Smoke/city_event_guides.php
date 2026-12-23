<?php

use App\Http\Controllers\Public\CityEventGuideController;
use App\Http\Controllers\Public\PlacesDirectoryController;
use App\Http\Controllers\SitemapController;
use App\Services\SEO\CityEventGuideCatalog;
use Illuminate\Contracts\Console\Kernel;

$root = getenv('TRYBE_APP_ROOT') ?: dirname(__DIR__, 2);
require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
view()->share('errors', new \Illuminate\Support\ViewErrorBag);
$catalog = app(CityEventGuideCatalog::class);
$entries = $catalog->entries();
if ($entries === [] || count($entries) > 1000 || $catalog->find('ZZ', 'unlisted-city') !== null) {
    throw new RuntimeException('City guide catalog is empty, unbounded, or admits an unknown country.');
}
foreach ($entries as $entry) {
    if ($entry['events'] < 3 || ! preg_match('/^[A-Z]{2}$/D', $entry['country_code'])
        || $catalog->find($entry['country_code'], $entry['slug']) !== $entry) {
        throw new RuntimeException('A thin or noncanonical city page entered the guide catalog.');
    }
}
$entry = $entries[0];
$route = route('places.city', [$entry['country_code'], $entry['slug']]);
$view = app(CityEventGuideController::class)->show($entry['country_code'], $entry['slug'], $catalog);
$html = $view->render();
if (! str_contains($html, $route) || ! str_contains($html, $entry['city'])
    || ! str_contains($html, 'application/ld+json') || ! str_contains($html, 'View event details')) {
    throw new RuntimeException('A live city guide lost its canonical URL, event listings, or structured data.');
}
$indexHtml = app(PlacesDirectoryController::class)->index(
    \Illuminate\Http\Request::create('/places', 'GET'))->render();
if (! str_contains($indexHtml, $route)) {
    throw new RuntimeException('The public places directory does not link to its worldwide city guides.');
}
$xml = app(SitemapController::class)->index()->getContent();
if (! is_string($xml) || ! str_contains($xml, htmlspecialchars($route, ENT_QUOTES | ENT_XML1, 'UTF-8'))) {
    throw new RuntimeException('The sitemap did not expose the verified city guide.');
}
echo 'PASS '.count($entries).' factual city event guides; first='.$entry['city'].'/'.$entry['country_code'].PHP_EOL;
