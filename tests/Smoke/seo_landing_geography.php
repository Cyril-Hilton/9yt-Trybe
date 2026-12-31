<?php

use App\Services\SEO\AiLandingService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Cache;

$root = getenv('TRYBE_APP_ROOT') ?: dirname(__DIR__, 2);
require $root.'/vendor/autoload.php';
putenv('APP_ENV=testing');
$app = require $root.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
set_exception_handler(static function (Throwable $error): void {
    fwrite(STDERR, 'FAIL '.get_class($error).': '.$error->getMessage()."\n");
    exit(1);
});
config(['cache.default' => 'array']);
Cache::flush();

$assert = static function (bool $condition, string $message): void {
    if (! $condition) throw new RuntimeException($message);
};

$service = app(AiLandingService::class);
$titles = ['Berlin Concert'];
$oldRegionKey = 'ai:landing:region:'.md5('Berlin|'.implode('|', $titles));
Cache::put($oldRegionKey, ['meta_description' => 'Find events in Berlin, Ghana.'], 60);
$region = $service->generateRegionLanding('Berlin', $titles);
$assert(str_contains($region['meta_description'], 'Berlin')
    && ! str_contains($region['meta_description'], 'Ghana'),
    'A worldwide region landing retained the false Ghana claim or an old cached description.');

$oldCategoryKey = 'ai:landing:category:'.md5('Jazz|'.implode('|', $titles));
Cache::put($oldCategoryKey, ['meta_description' => 'Discover upcoming Jazz events in Ghana.'], 60);
$category = $service->generateCategoryLanding('Jazz', $titles);
$assert(str_contains($category['meta_description'], 'Jazz')
    && ! str_contains($category['meta_description'], 'Ghana'),
    'A non-Ghana category landing retained the false Ghana claim or an old cached description.');

foreach (['Today', 'This Weekend'] as $label) {
    $oldTimeKey = 'ai:landing:time:'.md5($label.'|'.implode('|', $titles));
    Cache::put($oldTimeKey, [
        'intro' => "See what is happening {$label} across Ghana.",
        'meta_title' => "{$label} Events in Ghana | 9yt !Trybe",
        'meta_description' => "Find {$label} events in Ghana.",
    ], 60);
    $landing = $service->generateTimeLanding($label, $titles);
    $assert(str_contains($landing['meta_title'], 'Worldwide')
        && str_contains($landing['intro'], 'around the world')
        && str_contains($landing['meta_description'], 'around the world')
        && ! str_contains(implode(' ', $landing), 'Ghana'),
        "The {$label} landing retained a false Ghana claim or old cached metadata.");
}

echo "SEO landing geography passed.\n";
