<?php

$root = getenv('TRYBE_APP_ROOT') ?: dirname(__DIR__, 2);
require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();

set_exception_handler(static function (Throwable $error): void {
    fwrite(STDERR, 'FAIL '.get_class($error).': '.$error->getMessage()."\n");
    exit(1);
});
use App\Services\EventSources\AnnouncedEventImporter;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Http\Request;

Cache::put('seo:sitemap:xml:v3', '<old-sitemap/>', now()->addMinutes(10));
Cache::forever('public:events:revision', 'old-revision');
DB::transaction(fn () => app(AnnouncedEventImporter::class)->invalidatePublicCache());
if (Cache::get('seo:sitemap:xml:v3') !== null
    || Cache::get('public:events:revision') === 'old-revision') {
    throw new RuntimeException('A published event left the sitemap or public route cache stale.');
}

$xml = '<?xml version="1.0"?><urlset><url><loc>https://9yttrybe.com/</loc></url></urlset>';
Cache::put('seo:sitemap:xml:v3', $xml, now()->addMinutes(10));
$controller = app(\App\Http\Controllers\SitemapController::class);
$app->instance('request', Request::create('https://9yttrybe.com/sitemap.xml', 'GET', [], [], [],
    ['HTTP_ACCEPT_ENCODING' => 'gzip, br']));
$compressed = $controller->index();
if ($compressed->headers->get('Content-Encoding') !== 'gzip'
    || gzdecode($compressed->getContent()) !== $xml
    || ! str_contains((string) $compressed->headers->get('Cache-Control'), 'public')) {
    throw new RuntimeException('Public sitemap gzip delivery failed.');
}
$app->instance('request', Request::create('https://9yttrybe.com/sitemap.xml', 'GET', [], [], [],
    ['HTTP_ACCEPT_ENCODING' => 'gzip;q=0, br']));
$plain = $controller->index();
if ($plain->headers->has('Content-Encoding') || $plain->getContent() !== $xml
    || $plain->headers->get('Vary') !== 'Accept-Encoding') {
    throw new RuntimeException('Non-gzip sitemap delivery failed.');
}

echo "PASS event publication invalidates the sitemap and public page cache\n";
