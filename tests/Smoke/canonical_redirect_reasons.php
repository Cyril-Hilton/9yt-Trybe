<?php

// Classify rejected official-site redirects without fetching any real host.
$root = getenv('TRYBE_APP_ROOT') ?: dirname(__DIR__, 2);
require $root.'/vendor/autoload.php';
if ($staged = getenv('TRYBE_STAGED_VERIFIER')) {
    require $staged;
}
$app = require $root.'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Services\EventSources\PublicHostResolver;
use App\Services\EventSources\VenueCalendarVerifier;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;

config(['cache.default' => 'array']);
$app->instance(PublicHostResolver::class, new class extends PublicHostResolver {
    public function resolve(string $host): array { return ['8.8.8.8']; }
});
$venue = ['id' => 'Q123456', 'name' => 'Verified Club', 'aliases' => [],
    'website' => 'https://verified.example.com/', 'country_code' => 'US',
    'country_name' => 'United States', 'latitude' => 42.37, 'longitude' => -71.12];
$cases = [
    'http://verified.example.com/' => 'Canonical redirect would leave HTTPS.',
    'https://unrelated.example.com/' => 'Canonical redirect leaves the claimed official host.',
];
foreach ($cases as $location => $expected) {
    Http::swap(new Factory);
    Http::preventStrayRequests();
    Http::fake(fn () => Http::response('', 302, ['Location' => $location]));
    try {
        app(VenueCalendarVerifier::class)->verify($venue, microtime(true) + 5);
        throw new RuntimeException('Unsafe redirect was accepted: '.$location);
    } catch (RuntimeException $exception) {
        if ($exception->getMessage() !== $expected) {
            throw $exception;
        }
    }
}
echo "PASS: HTTPS downgrade and unrelated-host redirects classified without live requests or writes.\n";
