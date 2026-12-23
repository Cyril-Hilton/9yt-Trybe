<?php

use App\Services\EventSources\AnnouncedEventNormalizer;
use App\Services\EventSources\EventSourceFetcher;
use App\Services\EventSources\PublicHostResolver;
use App\Services\EventSources\SourceRedirect;
use App\Services\EventSources\VenueCalendarVerifier;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;

// Reuse the isolated SQLite/fake-HTTP setup, then check verifier-only canonical redirects.
require __DIR__.'/calendar_discovery.php';

$canonicalChecks = 0;
$checkCanonical = static function (bool $condition, string $message) use (&$canonicalChecks): void {
    if (! $condition) {
        throw new RuntimeException($message);
    } $canonicalChecks++;
};
$resetCanonicalHttp = static function (): void {
    Http::swap(new Factory);
    Http::preventStrayRequests();
};
$venue = ['id' => 'Q100', 'name' => 'Verified Club', 'aliases' => [], 'website' => 'https://official.example.com/', 'country_code' => 'US', 'country_name' => 'United States', 'latitude' => 42.37, 'longitude' => -71.12];
$verifyCanonical = static fn () => app(VenueCalendarVerifier::class)->verify($venue, microtime(true) + 5);
$resetCanonicalHttp();
Http::fake(function ($request) use ($page, $png) {
    $host = parse_url($request->url(), PHP_URL_HOST);
    if ($host === 'official.example.com') {
        return Http::response('', 301, ['Location' => 'https://www.official.example.com/']);
    }

    return Http::response($host === 'images.example.com' ? $png : $page);
});
$canonical = $verifyCanonical();
$checkCanonical($canonical['definition']['allowed_hosts'] === ['www.official.example.com'] && $canonical['evidence']['origin_host'] === 'www.official.example.com', 'Verified source trust did not bind the final canonical hostname.');
$bound = app(AnnouncedEventNormalizer::class)->normalize($canonical['rows'][0], $canonical['definition']);
$checkCanonical($bound['source_url'] === 'https://www.official.example.com/' && $bound['title'] === 'Official Venue Night', 'Canonical provenance or event content changed.');

foreach (['https://evil.example.net/', 'http://www.official.example.com/', 'https://www.official.example.com:443/', 'https://www.official.example.com:8443/', 'https://www.official.example.com@127.0.0.1/', 'https://127.0.0.1/', 'https://www.official.example.com.evil.net/', 'https://foo.official.example.com/'] as $target) {
    $resetCanonicalHttp();
    Http::fake(fn () => Http::response('', 301, ['Location' => $target]));
    try {
        $verifyCanonical();
        throw new RuntimeException('Unsafe redirect was accepted.');
    } catch (InvalidArgumentException|RuntimeException $exception) {
        $checkCanonical(count(Http::recorded()) === 1 && $exception->getMessage() !== 'Unsafe redirect was accepted.', 'Unsafe canonical redirect reached a second HTTP request.');
    }
}
$resetCanonicalHttp();
Http::fake(fn () => Http::response('', 301, ['Location' => 'https://official.example.com/']));
try {
    $verifyCanonical();
    throw new RuntimeException('Redirect loop was accepted.');
} catch (RuntimeException $exception) {
    $checkCanonical(count(Http::recorded()) === 3 && str_contains($exception->getMessage(), 'bounded'), 'Canonical redirect hop limit failed.');
}

$resetCanonicalHttp();
Http::fake(['official.example.com/*' => Http::response('', 301, ['Location' => 'https://www.official.example.com/'])]);
try {
    app(EventSourceFetcher::class)->fetch(['url' => $venue['website'], 'allowed_hosts' => ['official.example.com']]);
    throw new RuntimeException('Default fetcher followed a redirect.');
} catch (SourceRedirect $exception) {
    $checkCanonical(count(Http::recorded()) === 1 && str_contains($exception->getMessage(), 'not followed'), 'Default feed fetcher redirect policy changed.');
}

$app->instance(PublicHostResolver::class, new class extends PublicHostResolver
{
    public function resolve(string $host): array
    {
        if ($host === 'www.official.example.com') {
            throw new RuntimeException('Non-public canonical DNS.');
        }

return ['8.8.8.8'];
    }
});
$resetCanonicalHttp();
Http::fake(fn () => Http::response('', 301, ['Location' => 'https://www.official.example.com/']));
try {
    $verifyCanonical();
    throw new RuntimeException('Private canonical DNS was accepted.');
} catch (RuntimeException $exception) {
    $checkCanonical(count(Http::recorded()) === 1 && str_contains($exception->getMessage(), 'Non-public'), 'Redirect target bypassed public DNS validation.');
}
echo "PASS {$canonicalChecks} additional checks: canonical HTTPS www/apex redirects, final-host attestation, no downgrade/credentials/ports/IP/domain jump, two-hop limit, public target DNS and unchanged default no-follow policy.\n";
