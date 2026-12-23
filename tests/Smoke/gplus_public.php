<?php

use App\Services\EventSources\AnnouncedEventNormalizer;
use App\Services\EventSources\ConfiguredEventSources;
use App\Services\EventSources\EventFeedParser;
use App\Services\EventSources\EventSourceFetcher;
use App\Services\EventSources\GplusPublicCalendar;
use App\Services\EventSources\PublicHostResolver;
use App\Services\EventSources\SourceProviderCooldown;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;

// Official public-projection fixture and fake HTTP tests; no live Firestore/customer reads.
require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
set_exception_handler(static function (Throwable $exception): void {
    fwrite(STDERR, 'FAIL '.get_class($exception).': '.$exception->getMessage()."\n");
    exit(1);
});
config(['cache.default' => 'array', 'event_sources.horizon_days' => 180]);
Carbon::setTestNow('2026-12-06 12:00:00 UTC');
CarbonImmutable::setTestNow('2026-12-06 12:00:00 UTC');
$checks = 0;
$assert = static function (bool $condition, string $message) use (&$checks): void {
    if (! $condition) {
        throw new RuntimeException($message);
    } $checks++;
};
$adapter = app(GplusPublicCalendar::class);
$definition = app(ConfiguredEventSources::class)->definition('gplus-accra-public');
$defaults = ['country_code' => 'GH', 'timezone' => 'Africa/Accra', 'city' => 'Accra'];
$fixture = file_get_contents(base_path('tests/Fixtures/gplus-public-feed.json'));
$rows = app(EventFeedParser::class)->parse($fixture, 'gplus-public', $definition['url'], $defaults);
$assert(count($rows) >= 11 && count($rows) <= 16, 'Actual public G+ feed did not yield its bounded announced programme.');
$normalizer = app(AnnouncedEventNormalizer::class);
$normalized = array_map(fn ($row) => $normalizer->normalize($row, $definition), $rows);
$ticketed = count(array_filter($normalized, fn ($row) => filled($row['external_ticket_url'])));
$assert($ticketed === 12, 'Published ticket-enabled status was not preserved: '.$ticketed);
$assert(count(array_filter($normalized, fn ($row) => $row['time_to_be_confirmed'] && $row['end_time_to_be_confirmed'])) === count($normalized), 'A date timestamp was misrepresented as an announced start/closing time.');
$assert(count(array_filter($rows, fn ($row) => ! filled($row['external_ticket_url']))) > 0 && count(array_filter($rows, fn ($row) => preg_match('/^coming[\s_-]*soon$/i', trim($row['title'])))) === 0, 'Public non-ticketed nights were removed or placeholder promotions were published.');
$assert(count(array_unique(array_column($rows, 'id'))) === count($rows) && count(array_filter($rows, fn ($row) => str_starts_with($row['source_url'], 'https://gplusnightclub.com/e/'))) === count($rows), 'Stable public IDs or official event provenance are missing.');

$document = json_decode($fixture, true)[0];
foreach ([['visibility' => ['stringValue' => 'Private']], ['hidden' => ['booleanValue' => true]], ['cancelled' => ['booleanValue' => true]], ['isSecurityCanary' => ['booleanValue' => true]], ['status' => ['stringValue' => 'draft']], ['date' => ['timestampValue' => '2026-02-30T21:00:00Z']], ['date' => ['stringValue' => '']], ['title' => ['stringValue' => 'COMINGSOON']]] as $change) {
    $modified = $document;
    $modified['document']['fields'] = [...$modified['document']['fields'], ...$change];
    $assert($adapter->parse(json_encode([$modified]), $defaults) === [], 'A private/hidden/cancelled/canary/invalid-date/placeholder record escaped the public gate.');
}
$app->instance(PublicHostResolver::class, new class extends PublicHostResolver
{
    public function resolve(string $host): array
    {
        return ['8.8.8.8'];
    }
});
Http::preventStrayRequests();
Http::fake(['firestore.googleapis.com/*' => Http::response($fixture)]);
$body = app(EventSourceFetcher::class)->fetch($definition);
$assert($body === $fixture, 'Fixed official public feed fetch did not return its projection.');
Http::assertSent(function ($request) use ($assert) {
    $query = $request['structuredQuery'];
    $assert($request->method() === 'POST' && $request->url() === GplusPublicCalendar::ENDPOINT, 'G+ adapter requested an arbitrary URL or method.');
    $assert($query['from'] === [['collectionId' => 'events']] && $query['limit'] === 25 && $query['where']['compositeFilter']['filters'][0]['fieldFilter']['value']['stringValue'] === 'Public', 'Firestore query escaped its bounded public-only events scope.');
    $fields = array_column($query['select']['fields'], 'fieldPath');
    $assert(! in_array('customers', $fields, true) && ! in_array('email', $fields, true) && ! $request->hasHeader('Authorization'), 'G+ projection requested customer data or credentials.');

    return true;
});
Http::assertSentCount(1);
$checks++;
try {
    app(EventSourceFetcher::class)->fetch([...$definition, 'url' => 'https://evil.example.com/']);
    throw new RuntimeException('Arbitrary G+ origin accepted.');
} catch (RuntimeException $exception) {
    $assert($exception->getMessage() !== 'Arbitrary G+ origin accepted.', 'Arbitrary G+ origin was accepted.');
}
Http::assertSentCount(1);
$checks++;
Http::swap(new Factory);
Http::preventStrayRequests();
Http::fake(['firestore.googleapis.com/*' => Http::response([], 429, ['Retry-After' => '3600'])]);
try {
    app(EventSourceFetcher::class)->fetch($definition);
    throw new RuntimeException('Provider rate limit ignored.');
} catch (RuntimeException $exception) {
    $assert(str_contains($exception->getMessage(), '429'), 'Initial provider failure was hidden.');
}
Http::swap(new Factory);
Http::preventStrayRequests();
try {
    app(EventSourceFetcher::class)->fetch($definition);
    throw new RuntimeException('Cooldown was bypassed.');
} catch (SourceProviderCooldown $exception) {
    $assert($exception->retryAt === now()->addHour()->getTimestamp(), 'Retry-After deadline was not retained.');
}
Http::assertNothingSent();
$checks++;
Http::fake(['calendar.example.com/*' => Http::response('independent-host')]);
$assert(app(EventSourceFetcher::class)->fetch(['url' => 'https://calendar.example.com/feed', 'allowed_hosts' => ['calendar.example.com']]) === 'independent-host', 'One endpoint cooldown blocked another host.');
Http::assertSentCount(1);
$checks++;
$retryCases = [
    [429, null, 3600], [503, now()->addHours(2)->format(DateTimeInterface::RFC7231), 7200],
    [503, '0', 60], [429, '9999999', 86400], [503, 'not-a-date', 300],
];
foreach ($retryCases as $index => [$statusCode, $header, $expectedDelay]) {
    Http::swap(new Factory);
    Http::preventStrayRequests();
    Http::fake(fn () => Http::response('', $statusCode, $header === null ? [] : ['Retry-After' => $header]));
    $host = 'cooldown'.$index.'.example.com';
    $source = ['url' => 'https://'.$host.'/feed', 'allowed_hosts' => [$host]];
    try {
        app(EventSourceFetcher::class)->fetch($source);
    } catch (RuntimeException) {
    }
    try {
        app(EventSourceFetcher::class)->fetch($source);
        throw new RuntimeException('Expected source cooldown.');
    } catch (SourceProviderCooldown $exception) {
        $assert($exception->retryAt === now()->getTimestamp() + $expectedDelay, 'Numeric/date/default cooldown bounds were not respected.');
    }
    Http::assertSentCount(1);
    $checks++;
}
config(['event_sources.horizon_days' => 1095]);
$advanceRows = $adapter->parse($fixture, $defaults);
$assert(count($advanceRows) === count($rows) + 1 && collect($advanceRows)->contains(fn ($row) => str_starts_with($row['start_date'], '2028-')),
    'An explicitly dated2028 announcement was filtered before public-page verification under the three-year policy.');
echo "PASS {$checks} checks: ".count($rows)." actual public G+ announcements ({$ticketed} ticket-enabled), truthful unknown times, public/cancel/canary gates, stable IDs, official URLs, fixed anonymous projection, origin rejection and provider cooldown. Fixture/fake HTTP only.\n";
