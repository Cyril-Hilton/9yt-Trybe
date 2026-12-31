<?php

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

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
Http::preventStrayRequests();
Http::fake(['www.wikidata.org/*' => Http::response(['error' => ['code' => 'cirrussearch-too-busy-error']], 200)]);

$exit = Artisan::call('outreach:discover', ['--limit' => 1, '--scan-limit' => 1, '--max-seconds' => 10]);
$report = Cache::get('growth:discovery-status');
if ($exit !== 0 || ($report['status'] ?? null) !== 'provider_backoff'
    || ($report['last_error'] ?? null) !== 'search:http_200:cirrussearch-too-busy-error'
    || strtotime((string) ($report['next_attempt_after'] ?? '')) <= time()
    || ($report['next_offset'] ?? -1) !== ($report['start_offset'] ?? -2)) {
    throw new RuntimeException('Wikidata busy response did not preserve the cursor and set a provider pause.');
}
$requestsBefore = Http::recorded()->count();
Artisan::call('outreach:discover', ['--limit' => 1, '--scan-limit' => 1, '--max-seconds' => 10]);
if (Http::recorded()->count() !== $requestsBefore) {
    throw new RuntimeException('The provider cooldown was ignored on the next run.');
}

echo "PASS Wikidata busy response pauses outreach discovery without losing its cursor\n";
