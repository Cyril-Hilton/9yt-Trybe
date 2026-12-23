<?php

/** Run: php tests/Smoke/improvement_digest.php. No network, live mail or application database. */

use App\Services\Operations\ImprovementDigest;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;

$root = getenv('TRYBE_APP_ROOT') ?: dirname(__DIR__, 2);
require $root.'/vendor/autoload.php';
foreach (['APP_ENV' => 'testing', 'DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => ':memory:', 'CACHE_STORE' => 'array', 'MAIL_MAILER' => 'array', 'LOG_CHANNEL' => 'null'] as $key => $value) {
    putenv($key.'='.$value);
}
$app = require $root.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
config([
    'database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:',
    'cache.default' => 'array', 'mail.default' => 'array', 'mail.from.address' => 'support@example.test',
    'logging.default' => 'null', 'operations.enabled' => true,
    'operations.recommendation_email' => 'recommendations@example.test',
    'operations.report_email' => 'operations@example.test',
]);
DB::purge();
Http::preventStrayRequests();
$fakeHttp = function (array $responses): void {
    Http::swap(new Factory);
    Http::preventStrayRequests();
    Http::fake($responses);
};
Carbon::setTestNow(Carbon::parse('2026-12-07 09:00:00', 'UTC'));
$checks = 0;
$check = function (bool $condition, string $label) use (&$checks): void {
    if (! $condition) {
        throw new RuntimeException('FAIL: '.$label);
    }
    $checks++;
};
$check(DB::connection()->getDatabaseName() === ':memory:', 'database must be isolated');
(require $root.'/database/migrations/2026_12_06_130000_create_operations_agent_tables.php')->up();
Schema::create('chat_messages', function (Blueprint $table) {
    $table->id();
    $table->string('status');
});
Schema::create('support_inbox_messages', function (Blueprint $table) {
    $table->id();
    $table->string('status');
    $table->timestamp('replied_at')->nullable();
});
Schema::create('event_source_records', function (Blueprint $table) {
    $table->id();
    $table->string('review_status');
});
DB::table('chat_messages')->insert(['status' => 'pending']);
DB::table('support_inbox_messages')->insert(['status' => 'reply_failed']);
DB::table('event_source_records')->insert(['review_status' => 'needs_review']);

$fakeHttp([
    ImprovementDigest::SOURCES['Laravel'] => Http::response([
        ['tag_name' => 'v13.1.0', 'published_at' => '2026-12-05T10:00:00Z', 'html_url' => 'https://github.com/laravel/framework/releases/tag/v13.1.0'],
        ['tag_name' => 'v12.99.0', 'published_at' => '2026-12-04T10:00:00Z', 'html_url' => 'https://github.com/laravel/framework/releases/tag/v12.99.0'],
        ['tag_name' => 'v12.100.0', 'published_at' => '2027-12-04T10:00:00Z', 'html_url' => 'https://github.com/laravel/framework/releases/tag/v12.100.0'],
        ['tag_name' => 'v12.99.1', 'published_at' => '2026-12-05T10:00:00Z', 'html_url' => 'https://attacker.example/release'],
        ['tag_name' => 'v12.99.2', 'published_at' => '2026-12-05T10:00:00Z', 'html_url' => 'https://github.com/laravel/framework/releases/tag/v12.99.2', 'prerelease' => true],
    ]),
    ImprovementDigest::SOURCES['PHP'] => Http::response(['8.3.99' => ['date' => '04 Dec 2026'], '8.6.0' => ['date' => '01 Dec 2026']]),
    ImprovementDigest::SOURCES['Browser'] => Http::response('<?xml version="1.0"?><rss><channel><item><title>CSS performance experiment</title><link>https://developer.chrome.com/blog/css-performance</link><pubDate>Fri, 04 Dec 2026 10:00:00 GMT</pubDate></item><item><title>Untrusted link</title><link>https://attacker.example/execute</link><pubDate>Fri, 04 Dec 2026 10:00:00 GMT</pubDate></item></channel></rss>'),
]);

$digest = app(ImprovementDigest::class);
$draft = $digest->build();
$check(str_contains($draft['body'], 'support needs review=1') && str_contains($draft['body'], 'chat needs review=1'), 'aggregate observations support prioritisation');
$check(str_contains($draft['body'], 'support handoff queue') && str_contains($draft['body'], 'event-source review workflow'), 'recommendations follow observed backlog');
$check(str_contains($draft['body'], 'Laravel lockfile: v12.') && str_contains($draft['body'], 'Vite 7.'), 'recommendations inspect actual lockfiles');
$check(str_contains($draft['body'], 'Laravel 12.99.0') && ! str_contains($draft['body'], 'Laravel 13.1.0'), 'same-major framework release is preferred');
$check(str_contains($draft['body'], 'PHP 8.3.99'), 'current runtime branch is preferred');
$check(str_contains($draft['body'], 'CSS performance experiment') && str_contains($draft['body'], 'published 2026-12-04'), 'browser source title and source date are preserved');
$check(! str_contains($draft['body'], 'attacker.example') && ! str_contains($draft['body'], '12.100.0') && ! str_contains($draft['body'], '12.99.2'), 'untrusted URLs, future dates and prereleases are excluded');
$check(str_contains($draft['body'], 'compatibility') && str_contains($draft['body'], 'staging'), 'upgrade advice requires compatibility checks and staging');
$check(DB::table('operations_runs')->count() === 0, 'preview does not claim a delivery');
$check(count(Http::recorded()) === 3, 'only three fixed official sources are fetched');
$dateMethod = new ReflectionMethod($digest, 'date');
$check($dateMethod->invoke($digest, 'yesterday') === null && $dateMethod->invoke($digest, '2026-02-30') === null, 'source dates must be absolute and valid');
$check(isset($app->make(Kernel::class)->all()['operations:recommendations']), 'recommendations command is registered');
$digest->build();
$check(count(Http::recorded()) === 3, 'source checks are cached');
$check($digest->weekly()['status'] === 'sent', 'weekly digest is accepted by array mail');
$transport = Mail::mailer()->getSymfonyTransport();
$check(count($transport->messages()) === 1, 'one digest email is composed');
$message = $transport->messages()->first()->getOriginalMessage();
$check($message->getTo()[0]->getAddress() === 'recommendations@example.test', 'recommendations use separate recipient');
$check(DB::table('operations_runs')->where('job', 'weekly-recommendations')->value('status') === 'completed', 'successful weekly claim is durable');
$check($digest->weekly()['status'] === 'already-recorded' && count($transport->messages()) === 1, 'weekly digest cannot be duplicated');
$check(str_contains($digest->build()['body'], 'already included in a prior digest'), 'last successful source state is retained');

Cache::forget('operations:recommendations:last-state');
$check(str_contains($digest->build()['body'], 'already included in a prior digest'), 'durable previous state survives cache loss');
$lock = Cache::lock('operations:weekly-recommendations', 180);
$lock->get();
$check($digest->weekly()['status'] === 'busy', 'concurrent run is rejected');
$lock->release();

Carbon::setTestNow(Carbon::parse('2026-12-14 09:00:00', 'UTC'));
Cache::flush();
$fakeHttp(array_fill_keys(array_values(ImprovementDigest::SOURCES), Http::response('Unavailable', 503)));
$unavailable = $digest->build()['body'];
$check(substr_count($unavailable, '; unavailable.') === 3 && ! str_contains($unavailable, 'Laravel 12.99.0'), 'failed sources are reported unavailable without invented or stale news');
$realMail = Mail::getFacadeRoot();
Mail::swap(new class
{
    public function raw(...$arguments): void
    {
        throw new RuntimeException('Transport result uncertain');
    }
});
$check($digest->weekly()['status'] === 'review-required', 'uncertain SMTP result needs review');
Mail::swap($realMail);
$check($digest->weekly()['status'] === 'already-recorded' && count($transport->messages()) === 1, 'uncertain SMTP delivery is never automatically resent');
$check(DB::table('operations_runs')->where('period', '2026-51')->value('status') === 'review_required', 'review state is durable');

Cache::flush();
$fakeHttp([
    ImprovementDigest::SOURCES['Laravel'] => Http::response([], 200),
    ImprovementDigest::SOURCES['PHP'] => Http::response([], 200),
    ImprovementDigest::SOURCES['Browser'] => Http::response('<?xml version="1.0"?><!DOCTYPE rss [<!ENTITY xxe SYSTEM "file:///etc/passwd">]><rss><channel><item><title>&xxe;</title></item></channel></rss>'),
]);
$check(substr_count($digest->build()['body'], '; unavailable.') === 3, 'empty feeds and XML entities cannot produce recommendations');
$agent = app(\App\Services\Operations\OperationsAgent::class);
Cache::put('events:organizer-ics:health', ['attempted' => 2, 'verified' => 0,
    'events_imported' => 0, 'held' => 2, 'hold_reasons' => ['no_official_ics_link' => 2],
    'held_sites' => [['host' => 'private-host.example.com', 'reason' => 'no_official_ics_link']]]);
$previousMetrics = ['upcoming' => 3, 'countries' => 1, 'with_flyers' => 2, 'repeatable_calendars' => 1, 'source_failures' => 0,
    'search_referrals_7d' => 2, 'ready_prospects' => 0, 'replies' => 0, 'conversions' => 0];
DB::table('operations_runs')->insert(['job' => 'daily-progress', 'period' => '2026-12-13', 'status' => 'completed',
    'result' => json_encode(['metrics' => $previousMetrics]), 'started_at' => now()->subDay(), 'finished_at' => now()->subDay(),
    'created_at' => now()->subDay(), 'updated_at' => now()->subDay()]);
$check($agent->sendDailyProgress() === 'sent', 'daily outcome report is sent once');
$check($agent->sendDailyProgress() === 'already-recorded', 'daily outcome report is not duplicated');
$dailyMessage = $transport->messages()->last()->getOriginalMessage();
$check($dailyMessage->getTo()[0]->getAddress() === 'recommendations@example.test'
    && str_contains($dailyMessage->getTextBody(), 'Search referrers can include owner tests')
    && str_contains($dailyMessage->getTextBody(), 'Next operational priority')
    && str_contains($dailyMessage->getTextBody(), 'Latest official iCalendar discovery: 2 sites checked; 0 verified; 2 held.')
    && ! str_contains($dailyMessage->getTextBody(), 'private-host.example.com'),
    'daily progress reaches the configured recipient with measurable outcomes and honest limits');
$check(str_contains($dailyMessage->getTextBody(), 'Upcoming events: -3 (0 now).')
    && str_contains($dailyMessage->getTextBody(), 'Countries with upcoming events: -1 (0 now).'),
    'daily report compares actual results and shows declines');
$saved = json_decode(DB::table('operations_runs')->where('job', 'daily-progress')->where('period', '2026-12-14')->value('result'), true);
$check(($saved['metrics']['upcoming'] ?? null) === 0 && ($saved['metrics']['repeatable_calendars'] ?? null) === 0,
    'completed daily reports retain aggregate comparison data');
config(['operations.enabled' => false]);
$check($digest->weekly()['status'] === 'paused', 'operations pause switch is respected');
config(['operations.enabled' => true, 'operations.recommendation_email' => 'invalid']);
$check($digest->weekly()['status'] === 'unavailable', 'invalid recipient prevents delivery');

echo "PASS {$checks} improvement digest checks. Memory database, array mail and fake HTTP only.\n";
Carbon::setTestNow();
