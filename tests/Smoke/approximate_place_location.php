<?php

use App\Http\Controllers\NearbyVenuesController;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

$root = getenv('TRYBE_APP_ROOT') ?: dirname(__DIR__, 2);
require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
set_exception_handler(static function (Throwable $exception): void {
    fwrite(STDERR, 'FAIL '.get_class($exception).': '.$exception->getMessage()."\n");
    exit(1);
});
config(['cache.default' => 'array']);
Cache::flush();
Http::swap(new Factory);
Http::preventStrayRequests();
Http::fake(['ipwho.is/*' => Http::response([
    'success' => true, 'city' => 'San Jose', 'country' => 'United States',
    'country_code' => 'US', 'latitude' => 37.3394, 'longitude' => -121.895,
])]);
$controller = app(NearbyVenuesController::class);
$request = Request::create('/api/get-location', 'GET', server: ['REMOTE_ADDR' => '8.8.8.8']);
foreach (range(1, 2) as $try) {
    $response = $controller->getLocationFromIP($request);
    $payload = $response->getData(true);
    if ($response->getStatusCode() !== 200 || $payload['city'] !== 'San Jose'
        || $payload['country_code'] !== 'US' || $payload['source'] !== 'ip_approximate') {
        throw new RuntimeException('Approximate city lookup or cache failed.');
    }
}
if (Http::recorded()->count() !== 1) throw new RuntimeException('Approximate city was not cached.');
$private = $controller->getLocationFromIP(Request::create('/api/get-location', 'GET', server: ['REMOTE_ADDR' => '192.168.1.5']));
if ($private->getStatusCode() !== 503) throw new RuntimeException('Private IP should not be sent to provider.');
if (Http::recorded()->count() !== 1) throw new RuntimeException('Private IP reached the provider.');

Cache::flush();
Http::swap(new Factory);
Http::preventStrayRequests();
Http::fake(['ipwho.is/*' => Http::response(['success' => false], 503)]);
$failed = $controller->getLocationFromIP(Request::create('/api/get-location', 'GET', server: ['REMOTE_ADDR' => '1.1.1.1']));
if ($failed->getStatusCode() !== 503 || isset($failed->getData(true)['latitude'])) {
    throw new RuntimeException('Failed geo-IP lookup invented a location.');
}
fwrite(STDOUT, "Approximate Places city, cache and failure checks passed.\n");
