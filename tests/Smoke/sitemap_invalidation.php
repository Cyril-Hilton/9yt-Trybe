<?php

$root = getenv('TRYBE_APP_ROOT') ?: dirname(__DIR__, 2);
require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Services\EventSources\AnnouncedEventImporter;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

Cache::put('seo:sitemap:xml:v3', '<old-sitemap/>', now()->addMinutes(10));
Cache::forever('public:events:revision', 'old-revision');
DB::transaction(fn () => app(AnnouncedEventImporter::class)->invalidatePublicCache());
if (Cache::get('seo:sitemap:xml:v3') !== null
    || Cache::get('public:events:revision') === 'old-revision') {
    throw new RuntimeException('A published event left the sitemap or public route cache stale.');
}

echo "PASS event publication invalidates the sitemap and public page cache\n";
