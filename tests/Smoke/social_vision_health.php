<?php

// Safe provider telemetry matrix. Only fake HTTP and an isolated array cache.
use App\Services\EventSources\SocialFlyerVision;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

require dirname(__DIR__, 2).'/vendor/autoload.php';
foreach (['APP_ENV' => 'testing', 'DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => ':memory:', 'CACHE_STORE' => 'array', 'MAIL_MAILER' => 'array', 'LOG_CHANNEL' => 'null'] as $key => $value) {
    putenv($key.'='.$value);
}
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
set_exception_handler(static function (Throwable $error) {
    fwrite(STDERR, 'FAIL '.$error->getMessage()."\n");
    exit(1);
});
config(['cache.default' => 'array', 'social_flyers.vision_enabled' => true, 'services.gemini.api_key' => 'fixture-SECRET-key', 'services.gemini.model' => 'gemini-flash-latest']);
CarbonImmutable::setTestNow('2026-12-06 20:00:00 UTC');
Carbon::setTestNow(CarbonImmutable::now());
$vision = new SocialFlyerVision;
$checks = 0;
$assert = function (bool $condition, string $message) use (&$checks) {
    if (! $condition) {
        throw new RuntimeException($message);
    }$checks++;
};
$reset = function () {
    Http::swap(new Factory);
    Http::preventStrayRequests();
    foreach (['social-flyer:provider:'.hash('sha256', 'fixture-SECRET-key'), 'ai_backoff_gemini_'.substr(hash('sha256', 'fixture-SECRET-key'), 0, 16), 'ai_backoff_gemini'] as $key) {
        Cache::forget($key);
    }
};
$health = function (string $status, ?int $http) use ($assert) {
    $value = Cache::get(SocialFlyerVision::HEALTH_KEY);
    $assert(is_array($value) && array_keys($value) === ['status', 'http_status', 'duration_ms'] && $value['status'] === $status && $value['http_status'] === $http && is_int($value['duration_ms']) && $value['duration_ms'] >= 0, 'Health contains only a fixed status, numericHTTPstatus and elapsed duration.');
    $assert(! preg_match('/SECRET|fixture|headers|body|https|model|key/i', json_encode(array_diff_key($value, ['status' => true]))), 'No provider message, key, headers, response, URL or model enters health.');

    return $value;
};
$reject = function (callable $operation) use ($assert) {
    try {
        $operation();
        $failed = false;
    } catch (RuntimeException|InvalidArgumentException$error) {
        $failed = true;
        $assert(! str_contains($error->getMessage(), 'SECRET'), 'Caller exception is fixed and contains no raw provider details.');
    }$assert($failed, 'Provider failure is rejected rather than silently accepted.');
};
$facts = ['title' => 'Literal music flyer', 'date' => '2026-12-20', 'start_time' => null, 'venue_name' => 'Reviewed venue', 'city' => null, 'country_code' => null, 'ticket_url' => null, 'ussd_code' => null];
$reset();
$calls = 0;
Http::fake(function () use (&$calls) {
    $calls++;
    throw new ConnectionException('cURL error 28: timed out SECRET provider/headers/body');
});
$reject(fn () => $vision->extract('private optimized bytes', 3));
$health('request_timeout', null);
$assert($calls === 1, 'Timeout triggers one fake attempt without retry or fallback.');
$reset();
Http::fake(fn () => throw new ConnectionException('DNS resolution failure SECRET'));
$reject(fn () => $vision->extract('private optimized bytes', 3));
$health('connection_failure', null);
foreach ([429 => 'rate_limited', 503 => 'provider_unavailable', 401 => 'authentication_failed', 403 => 'authentication_failed', 400 => 'request_rejected', 500 => 'provider_error', 302 => 'redirect_refused'] as $status => $kind) {
    $reset();
    Http::fake(['generativelanguage.googleapis.com/*' => Http::response('SECRET provider response '.$status, $status, ['Retry-After' => '3600', 'Secret-Header' => 'SECRET'])]);
    $reject(fn () => $vision->extract('private optimized bytes', 3));
    $before = $health($kind, $status);
    if (in_array($status, [429, 503], true)) {
        $assert($vision->readiness() === ['ready' => false, 'reason' => 'cooldown'], '429/503 pauses readiness across the shared primary key.');
        $reject(fn () => $vision->extract('private optimized bytes', 3));
        Http::assertSentCount(1);
        $assert(Cache::get(SocialFlyerVision::HEALTH_KEY) === $before, 'Blocked retry preserves the actual failure telemetry without another request.');
    } else {
        $assert($vision->readiness()['ready'], 'OtherHTTPfailures do not invent a429cooldown.');
    }
}
foreach (['not JSON', '[]', '{"title":"SECRET"}', json_encode([...$facts, 'instructions' => 'SECRET']), json_encode([...$facts, 'title' => ['SECRET']]), substr(json_encode($facts), 0, -1).',"title":"SECRET duplicate"}', substr(json_encode($facts), 0, -1).',"\\u0074itle":"SECRET duplicate"}'] as $text) {
    $reset();
    Http::fake(['generativelanguage.googleapis.com/*' => Http::response(['candidates' => [['content' => ['parts' => [['text' => $text]]]]]], 200)]);
    $reject(fn () => $vision->extract('private optimized bytes', 3));
    $health('invalid_response', 200);
}
$reset();
Http::fake(['generativelanguage.googleapis.com/*' => Http::response(str_repeat('x', 100001), 200)]);
$reject(fn () => $vision->extract('private optimized bytes', 3));
$health('response_too_large', 200);
$reset();
Http::fake(['generativelanguage.googleapis.com/*' => Http::response(['candidates' => [['content' => ['parts' => [['text' => json_encode($facts)]]]]]], 200)]);
$assert($vision->extract('private optimized bytes', 3) === $facts, 'A strict valid extraction is returned without extra fabricated fields.');
$health('succeeded', 200);
$reset();
$requestBudgets = [];
Http::fake(function ($request, array $options) use (&$requestBudgets, $facts) {
    $requestBudgets[] = ['timeout' => $options['timeout'] ?? null, 'connect_timeout' => $options['connect_timeout'] ?? null];

    return Http::response(['candidates' => [['content' => ['parts' => [['text' => json_encode($facts)]]]]]], 200);
});
$vision->extract('private optimized bytes', 60);
$assert($requestBudgets === [['timeout' => 25, 'connect_timeout' => 3]], 'The very first HTTP request receives the25second cap with no retry or fallback.');
$vision->extract('private optimized bytes', 25);
$assert(count($requestBudgets) === 2 && $requestBudgets[1]['timeout'] === 25, 'An explicitly budgeted25second request is not silently reduced to15seconds.');
$reset();
config(['services.gemini.api_key' => '']);
$assert($vision->readiness() === ['ready' => false, 'reason' => 'key_unavailable'], 'Missing primary key is safely actionable before attempting a model request.');
$reject(fn () => $vision->extract('private optimized bytes', 3));
$health('key_unavailable', null);
Http::assertNothingSent();
config(['services.gemini.api_key' => 'fixture-SECRET-key', 'services.gemini.model' => '../../bad']);
$assert($vision->readiness() === ['ready' => false, 'reason' => 'configuration_invalid'], 'Invalid configured model identifier is held without external calls.');
$reject(fn () => $vision->extract('private optimized bytes', 3));
$health('configuration_invalid', null);
Http::assertNothingSent();
echo json_encode(['isolated_checks' => $checks, 'live_api_calls' => 0, 'production_contacted' => false], JSON_PRETTY_PRINT)."\n";
