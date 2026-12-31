<?php

use App\Services\EventSources\EventSourceFetcher;
use App\Services\EventSources\PublicHostResolver;
use App\Services\EventSources\SourceProviderCooldown;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
set_exception_handler(static function (Throwable $exception): void {
    fwrite(STDERR, 'FAIL '.get_class($exception).': '.$exception->getMessage()."\n");
    exit(1);
});
config(['cache.default' => 'array']);
Carbon::setTestNow('2026-12-31 12:00:00 UTC');
$app->instance(PublicHostResolver::class, new class extends PublicHostResolver {
    public function resolve(string $host): array { return ['8.8.8.8']; }
});

foreach ([
    [200, '<html><head><title>Attention Required! | Cloudflare</title></head></html>', []],
    [403, '<html><title>Just a moment...</title></html>', ['CF-Mitigated' => 'challenge']],
] as $index => [$status, $body, $headers]) {
    $host = 'challenge'.$index.'.example.com';
    $source = ['url' => 'https://'.$host.'/events.ics', 'allowed_hosts' => [$host]];
    Http::swap(new Factory);
    Http::preventStrayRequests();
    Http::fake([$host.'/*' => Http::response($body, $status, $headers)]);
    try {
        app(EventSourceFetcher::class)->fetch($source);
        throw new RuntimeException('Publisher challenge was accepted as a calendar.');
    } catch (RuntimeException $exception) {
        if (! str_contains($exception->getMessage(), 'access challenge')) throw $exception;
    }

    Http::swap(new Factory);
    Http::preventStrayRequests();
    try {
        app(EventSourceFetcher::class)->fetch($source);
        throw new RuntimeException('Publisher challenge cooldown was ignored.');
    } catch (SourceProviderCooldown $exception) {
        if ($exception->retryAt !== now()->addHours(6)->getTimestamp()) {
            throw new RuntimeException('Publisher challenge retry time was not retained.');
        }
    }
    Http::assertNothingSent();
}

$emptyHost = 'empty.example.com';
$emptySource = ['url' => 'https://'.$emptyHost.'/events.ics', 'allowed_hosts' => [$emptyHost]];
Http::swap(new Factory);
Http::preventStrayRequests();
Http::fake([$emptyHost.'/*' => Http::response('', 200)]);
try {
    app(EventSourceFetcher::class)->fetch($emptySource);
    throw new RuntimeException('Empty success response was accepted as a calendar.');
} catch (RuntimeException $exception) {
    if (! str_contains($exception->getMessage(), 'empty response')) throw $exception;
}
Http::swap(new Factory);
Http::preventStrayRequests();
try {
    app(EventSourceFetcher::class)->fetch($emptySource);
    throw new RuntimeException('Empty response cooldown was ignored.');
} catch (SourceProviderCooldown $exception) {
    if ($exception->retryAt !== now()->addMinutes(30)->getTimestamp()) {
        throw new RuntimeException('Empty response retry time was not retained.');
    }
}
Http::assertNothingSent();

Http::swap(new Factory);
Http::preventStrayRequests();
Http::fake(['ordinary.example.com/*' => Http::response('<html><title>Events</title><footer>Cloudflare</footer></html>')]);
if (! str_contains(app(EventSourceFetcher::class)->fetch([
    'url' => 'https://ordinary.example.com/events', 'allowed_hosts' => ['ordinary.example.com'],
]), '<title>Events</title>')) {
    throw new RuntimeException('An ordinary official page was blocked by the challenge check.');
}

echo "Source challenge backoff smoke passed.\n";
