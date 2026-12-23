<?php

/** Isolated SQLite, array mail, and no external requests. Run: php tests/Smoke/technical_incidents.php */

use App\Http\Controllers\TechnicalIncidentController;
use App\Models\ChatMessage;
use App\Services\Operations\OperationsAgent;
use App\Services\Operations\TechnicalIncidentFeed;
use App\Services\Operations\VerifiedSupportResolution;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpKernel\Exception\HttpException;

$root = dirname(__DIR__, 2);
require $root.'/vendor/autoload.php';
foreach (['APP_ENV' => 'testing', 'DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => ':memory:', 'CACHE_STORE' => 'array', 'MAIL_MAILER' => 'array', 'SESSION_DRIVER' => 'array', 'LOG_CHANNEL' => 'null'] as $key => $value) {
    putenv($key.'='.$value);
}
$app = require $root.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
set_exception_handler(static function (Throwable $error): void {
    fwrite(STDERR, 'FAIL '.$error->getMessage()."\n");
    exit(1);
});
config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:', 'cache.default' => 'array', 'mail.default' => 'array', 'mail.from.address' => 'support@example.test', 'logging.default' => 'null', 'operations.enabled' => true, 'operations.incident_webhook' => null, 'operations.incident_webhook_secret' => null, 'operations.escalation_email' => 'owner@example.test']);
DB::purge();
Http::preventStrayRequests();
Carbon::setTestNow(Carbon::parse('2026-12-06T18:00:00+00:00'));
$checks = 0;
$check = function (bool $condition, string $label) use (&$checks): void {
    if (! $condition) {
        throw new RuntimeException('FAIL: '.$label);
    }
    $checks++;
};
$check(DB::connection()->getDatabaseName() === ':memory:', 'only the isolated database is used');
foreach (['users', 'companies'] as $name) {
    Schema::create($name, function (Blueprint $table) {
        $table->id();
        $table->string('name');
        $table->string('email');
    });
}
foreach (['2025_12_11_101057_create_chat_messages_table.php', '2026_12_06_160000_add_private_screenshots_to_chat_messages.php', '2026_12_06_130000_create_operations_agent_tables.php', '2026_09_16_170000_create_support_inbox_messages_table.php'] as $file) {
    (require $root.'/database/migrations/'.$file)->up();
}
$feed = app(TechnicalIncidentFeed::class);
$operations = app(OperationsAgent::class);
$resolution = app(VerifiedSupportResolution::class);
$secret = str_repeat('isolated-test-key-', 3);
$request = function (?string $timestamp = null, string $method = 'GET', ?string $signature = null, string $uri = TechnicalIncidentFeed::PATH) use ($secret): Request {
    $timestamp ??= (string) now('UTC')->timestamp;
    $request = Request::create($uri, $method);
    $request->headers->set('X-Trybe-Timestamp', $timestamp);
    $request->headers->set('X-Trybe-Signature', $signature ?? hash_hmac('sha256', $timestamp."\nGET\n".TechnicalIncidentFeed::PATH, $secret));

    return $request;
};
$denied = function (Request $request, int $status, string $label) use ($feed, $check): void {
    try {
        $feed->authenticate($request);
        $check(false, $label);
    } catch (HttpException $error) {
        $check($error->getStatusCode() === $status, $label);
    }
};
config(['operations.incident_feed_key' => '']);
$denied($request(), 404, 'missing key conceals the endpoint');
config(['operations.incident_feed_key' => 'too-short']);
$denied($request(), 404, 'short key conceals the endpoint');
config(['operations.incident_feed_key' => $secret]);
$denied($request(signature: str_repeat('0', 64)), 403, 'incorrect signature is denied');
$denied($request((string) now()->subSeconds(301)->timestamp), 403, 'expired signed timestamp is denied');
$denied($request((string) now()->addSeconds(301)->timestamp), 403, 'future timestamp beyond skew is denied');
$denied($request('1e10000000'), 403, 'timestamp is strictly formatted');
$denied($request(method: 'POST'), 403, 'method cannot be changed');
$denied($request(uri: TechnicalIncidentFeed::PATH.'?email=private@example.test'), 403, 'query parameters are rejected');
$denied($request(uri: TechnicalIncidentFeed::PATH.'/extra'), 403, 'path is exact');
$feed->authenticate($request());
$check(true, 'valid HMAC request is accepted');
$denied($request(), 409, 'valid signed request cannot be replayed');
Carbon::setTestNow(now()->addSecond());
$response = app(TechnicalIncidentController::class)($request(), $feed);
$check($response->getStatusCode() === 200 && str_contains($response->headers->get('Cache-Control'), 'no-store') && $response->headers->get('X-Content-Type-Options') === 'nosniff', 'feed response is private and noncacheable');

$operations->incident('support-case', 'SECRET_CUSTOMER_BODY private@example.test', ['path' => '/admin/chat?case=42&token=SECRET_TOKEN', 'job' => 'support-case']);
$operations->incident('source-refresh', 'SECRET_RAW_SOURCE', ['path' => 'https://private.example.test/events/private-customer-slug?token=SECRET_TOKEN', 'job' => 'events:refresh-sources --secret=SECRET_TOKEN']);
$operations->incident('scheduled-job', 'safe job failure', ['path' => '/private/customer@example.test', 'job' => 'SECRET_UNSAFE_JOB']);
$operations->incident('support-mail-review', 'mail review', ['job' => 'support-email:17', 'path' => '/admin/operations']);
$operations->incident('owner-decision', 'SECRET_OWNER_FINANCIAL', ['path' => '/admin/chat']);
$operations->incident('security', 'SECRET_SECURITY_DETAIL');
$operations->incident('public-health', 'resolved recently', ['path' => '/events']);
$operations->resolve('public-health', '/events');
$operations->incident('scheduler', 'old resolved');
$operations->resolve('scheduler');
DB::table('operations_incidents')->where('category', 'scheduler')->update(['resolved_at' => now()->subDays(8)]);
$payload = $feed->payload();
$check(array_keys($payload) === ['version', 'generated_at', 'incidents'] && $payload['version'] === 1, 'payload has the agreed versioned schema');
$check(count($payload['incidents']) === 5, 'only technical and recent resolved incidents are exported');
$encoded = json_encode($payload);
$check(! str_contains($encoded, 'SECRET') && ! str_contains($encoded, '@') && ! str_contains($encoded, 'private-customer') && ! str_contains($encoded, 'private.example') && ! str_contains($encoded, 'summary') && ! str_contains($encoded, 'context'), 'customer text, URLs, tokens, summaries and context cannot leak');
$case = collect($payload['incidents'])->firstWhere('category', 'support-case');
$check($case['job'] === 'support-case:42' && $case['path'] === '/admin/chat', 'case is reduced to numeric reference and fixed path');
$source = collect($payload['incidents'])->firstWhere('category', 'source-refresh');
$check($source['job'] === 'events:refresh-sources' && $source['path'] === '/events/{event}', 'command arguments and event slugs are removed');
$job = collect($payload['incidents'])->firstWhere('category', 'scheduled-job');
$check(! isset($job['job'], $job['path']), 'unrecognized command and private path are omitted');
$check(collect($payload['incidents'])->firstWhere('category', 'public-health')['status'] === 'resolved', 'recent resolved incident can close its cloud issue');
foreach ($payload['incidents'] as $item) {
    $check(count(array_diff(array_keys($item), ['id', 'category', 'status', 'occurrences', 'last_seen_at', 'job', 'path'])) === 0, 'incident contains only fixed fields');
}
for ($i = 0; $i < 110; $i++) {
    $operations->incident('source-import', 'bounded '.$i, ['job' => 'events:refresh-sources']);
}
$check(count($feed->payload()['incidents']) === 101, 'open incident response is bounded to 100 plus recent resolved rows');
DB::table('operations_incidents')->delete();

$operations->incident('scheduled-job', 'An event preview job needs technical review.', ['job' => 'news:publish-event-previews --limit=3 --max-seconds=20']);
$previewIncident = $feed->payload()['incidents'][0];
$check($previewIncident['job'] === 'news:publish-event-previews', 'automatic preview failures reach the engineering queue with only the reviewed command name');
DB::table('operations_incidents')->delete();
foreach (['operations:manage --max-seconds=30', 'events:process-social-flyers --limit=2 --max-seconds=25'] as $command) {
    $operations->incident('scheduled-job', 'A bounded worker needs technical review.', ['job' => $command]);
    $workerIncident = $feed->payload()['incidents'][0];
    $check($workerIncident['job'] === explode(' ', $command, 2)[0], 'manager and flyer worker failures reach engineering without command arguments');
    DB::table('operations_incidents')->delete();
}

$mailTransport = Mail::mailer()->getSymfonyTransport();
$mailCount = fn () => $mailTransport->messages()->count();
$email = function (int $id, string $classification, string $status, string $body) {
    DB::table('support_inbox_messages')->insert(['id' => $id, 'message_id' => 'isolated-'.$id, 'from_email' => 'private-customer@example.test', 'subject' => 'Support request', 'body' => $body, 'classification' => $classification, 'status' => $status]);
};
$email(1, 'general', 'needs_review', 'How do I find events? SECRET_BODY');
$email(2, 'technical', 'needs_review', 'Search is broken SECRET_BODY');
$email(3, 'general', 'reply_sending', 'Unknown SMTP acceptance SECRET_BODY');
$email(4, 'financial', 'needs_review', 'Please review this transaction SECRET_BODY');
$email(5, 'general', 'needs_review', 'I need a refund SECRET_BODY');
$email(6, 'partnership', 'needs_review', 'Please review a venue collaboration SECRET_BODY');
$email(7, 'legal', 'needs_review', 'Please explain the privacy notice SECRET_BODY');
$email(8, 'security', 'needs_review', 'A technical access issue needs investigation SECRET_BODY');
$operations->incident('owner-decision', 'SECRET_LEGACY_CUSTOMER_BODY', ['job' => 'email:1']);
$legacyId = DB::table('operations_incidents')->value('id');
$operations->scanOwnerDecisions();
$check(DB::table('operations_incidents')->where('category', 'support-mail-review')->count() === 2, 'technical and uncertain SMTP emails become technical incidents');
$check(DB::table('operations_incidents')->where('category', 'owner-decision')->count() === 4, 'only financial or partnership classification and commercial decision keywords create new owner incidents');
$check(! str_contains(json_encode(DB::table('operations_incidents')->get()), 'SECRET_BODY'), 'scanner never copies customer content to incidents');
$check(! DB::table('operations_incidents')->where('category', 'owner-decision')->whereIn('context', [json_encode(['job' => 'email:7']), json_encode(['job' => 'email:8'])])->exists(), 'legal and security classification alone never create an owner financial decision');
$operations->incident('owner-decision', 'Legacy legal classification awaiting technical review.', ['job' => 'email:7']);
$legacyLegalId = DB::table('operations_incidents')->orderByDesc('id')->value('id');
$operations->incident('public-health', 'Technical availability case', ['path' => '/events']);
$operations->incident('compliance', 'SECRET_LEGACY_COMPLIANCE_BODY');
$operations->incident('security', 'A security decision is required.');
$before = $mailCount();
$check($operations->dispatchIncidents() === 3 && $mailCount() === $before + 1, 'fallback sends only the two financial decisions and one partnership decision');
$ownerMail = $mailTransport->messages()->last()->getOriginalMessage();
$check($ownerMail->getTo()[0]->getAddress() === 'owner@example.test' && ! str_contains($ownerMail->getTextBody(), 'Technical availability') && ! str_contains($ownerMail->getTextBody(), 'technical case') && ! str_contains($ownerMail->getTextBody(), 'SECRET'), 'owner email omits routine technical incidents and legacy free text');
$legacy = DB::table('operations_incidents')->where('id', $legacyId)->first();
$check($legacy->status === 'open' && $legacy->last_notified_at === null, 'legacy generic owner incident is retained open without noisy email');
$check(DB::table('operations_incidents')->where('id', $legacyLegalId)->value('last_notified_at') === null && DB::table('operations_incidents')->whereIn('category', ['compliance', 'security'])->whereNotNull('last_notified_at')->count() === 0, 'legacy legal, compliance and security incidents are retained without owner mail');
$check($operations->dispatchIncidents() === 0 && $mailCount() === $before + 1, 'decision alert is idempotent');
DB::table('operations_incidents')->delete();
DB::table('operations_runs')->delete();

$sha = str_repeat('a', 40);
config(['operations.deployed_release_sha' => $sha]);
$healthy = fn () => ['checked_at' => now('UTC')->toIso8601String(), 'failures' => 0, 'pages' => array_map(fn ($path) => ['path' => $path, 'ok' => true, 'status' => 200], ['/', '/events', '/user/login'])];
$chat = function (string $message = 'The search is broken SECRET_CUSTOMER_BODY', array $values = []): int {
    return DB::table('chat_messages')->insertGetId($values + ['name' => 'Private customer', 'email' => 'customer@example.test', 'session_id' => 'SECRET_SESSION', 'message' => $message, 'status' => 'pending', 'diagnostic_status' => 'needs_review', 'diagnostic_summary' => 'Technical issue reported.', 'admin_reply' => 'Thanks for letting us know.', 'is_read' => false, 'created_at' => now(), 'updated_at' => now()]);
};
$id = $chat();
$reject = function (int $id, string $release, string $attestation, string $label) use ($resolution, $check): void {
    $before = DB::table('operations_runs')->count();
    try {
        $resolution->notify($id, $release, $attestation);
        $check(false, $label);
    } catch (InvalidArgumentException) {
        $check(DB::table('operations_runs')->count() === $before, $label);
    }
};
$attestation = VerifiedSupportResolution::ATTESTATION;
$reject($id, 'bad', $attestation, 'short release cannot notify');
$reject($id, $sha, 'http-200', 'mere HTTP response is not a regression attestation');
$reject($id, str_repeat('b', 40), $attestation, 'release must match trusted deployment evidence');
Cache::forget('operations:public-health');
$reject($id, $sha, $attestation, 'missing recent health evidence blocks notification');
Cache::put('operations:public-health', $healthy() + ['extra' => 'safe']);
$health = $healthy();
$health['checked_at'] = now()->subMinutes(16)->toIso8601String();
Cache::put('operations:public-health', $health);
$reject($id, $sha, $attestation, 'stale health evidence blocks notification');
$health = $healthy();
$health['checked_at'] = now()->addSecond()->toIso8601String();
Cache::put('operations:public-health', $health);
$reject($id, $sha, $attestation, 'future health evidence blocks notification');
$health = $healthy();
$health['failures'] = 1;
Cache::put('operations:public-health', $health);
$reject($id, $sha, $attestation, 'a failing health check blocks notification');
$health = $healthy();
array_pop($health['pages']);
Cache::put('operations:public-health', $health);
$reject($id, $sha, $attestation, 'all core health paths must be present');
Cache::put('operations:public-health', $healthy());
$reject($chat('How do I buy a ticket?'), $sha, $attestation, 'general question is not a technical case');
$reject($chat(values: ['status' => 'closed']), $sha, $attestation, 'closed case cannot be reopened automatically');
$operations->incident('support-case', 'A technical report needs review.', ['job' => 'support-case', 'path' => '/admin/chat?case='.$id]);
$other = $chat();
$operations->incident('support-case', 'A technical report needs review.', ['job' => 'support-case', 'path' => '/admin/chat?case='.$other]);
$before = $mailCount();
$check($resolution->notify($id, $sha, $attestation)['status'] === 'awaiting-customer' && $mailCount() === $before + 1, 'verified release sends one owned customer notice');
$message = ChatMessage::findOrFail($id);
$check($message->status === 'replied' && $message->diagnostic_status === 'fix_deployed' && ! $message->is_read && str_starts_with($message->admin_reply, 'Thanks for letting us know.'), 'case remains open and original response is preserved');
$check(str_contains($message->admin_reply, 'Please try the affected step again') && ! str_contains($message->admin_reply, 'minutes') && ! str_contains($message->admin_reply, 'resolved'), 'customer update asks for confirmation without asserting resolution');
$customerMail = $mailTransport->messages()->last()->getOriginalMessage();
$check($customerMail->getTo()[0]->getAddress() === 'customer@example.test' && ! str_contains($customerMail->getTextBody(), 'SECRET'), 'notice goes only to the case owner with fixed safe wording');
$check(DB::table('operations_incidents')->where('status', 'resolved')->count() === 1 && DB::table('operations_incidents')->where('status', 'open')->count() === 1, 'only the exact technical case incident is resolved');
$check($resolution->notify($id, $sha, $attestation)['status'] === 'already-recorded' && $mailCount() === $before + 1, 'repeat release notification is suppressed');
DB::table('operations_runs')->where('job', 'support-case-notification')->delete();
$check($resolution->notify($id, $sha, $attestation)['status'] === 'already-recorded' && $mailCount() === $before + 1, 'permanent case marker prevents resend after run retention cleanup');
$sha2 = str_repeat('b', 40);
config(['operations.deployed_release_sha' => $sha2]);
$check($resolution->notify($id, $sha2, $attestation)['status'] === 'awaiting-customer' && $mailCount() === $before + 2, 'a separately verified release can have a new notice');
$withoutEmail = $chat(values: ['email' => null]);
$check($resolution->notify($withoutEmail, $sha2, $attestation)['status'] === 'awaiting-customer-in-app' && $mailCount() === $before + 2, 'case with no verified address receives only the in-app update');
DB::table('users')->insert(['id' => 1, 'name' => 'Member', 'email' => 'member-owner@example.test']);
$member = $chat(values: ['user_id' => 1, 'email' => 'untrusted-override@example.test']);
$resolution->notify($member, $sha2, $attestation);
$check($mailTransport->messages()->last()->getOriginalMessage()->getTo()[0]->getAddress() === 'member-owner@example.test', 'member case email comes from the owned account relation');
$mailRoot = Mail::getFacadeRoot();
Mail::swap(new class
{
    public int $attempts = 0;

    public function raw(...$arguments): void
    {
        $this->attempts++;
        throw new RuntimeException('SECRET_SMTP_TOKEN uncertain transport result');
    }
});
$uncertain = $chat();
$check($resolution->notify($uncertain, $sha2, $attestation)['status'] === 'delivery-review-required', 'uncertain SMTP acceptance is held for review');
$check($resolution->notify($uncertain, $sha2, $attestation)['status'] === 'already-recorded' && Mail::getFacadeRoot()->attempts === 1, 'uncertain SMTP is never retried automatically');
$check(DB::table('operations_runs')->where('period', 'case-'.$uncertain.':'.$sha2)->value('status') === 'review_required', 'uncertain send has a durable review state');
Mail::swap($mailRoot);
$metadata = json_encode(DB::table('operations_runs')->get()).json_encode($feed->payload());
$check(! str_contains($metadata, 'SECRET') && ! str_contains($metadata, '@') && ! str_contains($metadata, 'Private customer'), 'run metadata and feed contain no customer data or transport secrets');
$check(Artisan::call('support:resolve-case', ['id' => 'invalid', '--release' => $sha2, '--verification' => $attestation]) === 1, 'CLI command rejects invalid case ID');
$check(Artisan::call('support:resolve-case', ['id' => $id, '--release' => $sha2, '--verification' => 'http-200']) === 1, 'CLI command enforces the explicit regression attestation');
$check(Artisan::call('support:resolve-case', ['id' => $id, '--release' => $sha2, '--verification' => $attestation]) === 0, 'CLI command recognizes already-recorded verified notice');
$check(Artisan::call('support:resolve-case', ['id' => 999999, '--release' => $sha2, '--verification' => $attestation]) === 1, 'CLI command safely reports an unknown case');
$lock = Cache::lock('support:verified-case:'.$other, 120);
$lock->get();
$check($resolution->notify($other, $sha2, $attestation)['status'] === 'busy', 'parallel case update is locked before changes or mail');
$lock->release();
DB::table('operations_runs')->insert(['job' => 'support-case-notification', 'period' => 'case-'.$other.':'.$sha2, 'status' => 'sending', 'started_at' => now()]);
$check($resolution->notify($other, $sha2, $attestation)['status'] === 'already-recorded' && ChatMessage::findOrFail($other)->status === 'pending', 'existing uncertain claim prevents resend even without a case marker');
config(['operations.enabled' => false]);
$check($resolution->notify($other, $sha2, $attestation)['status'] === 'paused', 'operations pause prevents customer notifications');
Http::assertNothingSent();
$check(true, 'no external HTTP or real SMTP was used');

config(['operations.enabled' => true, 'operations.incident_webhook' => 'https://trusted-bridge.example.test/incidents', 'operations.incident_webhook_secret' => 'isolated-webhook-secret']);
Http::fake(['https://trusted-bridge.example.test/incidents' => Http::response('', 202)]);
$operations->incident('public-health', 'SECRET_WEBHOOK_CUSTOMER_BODY', ['path' => '/events/private-email@example.test?token=SECRET_TOKEN', 'job' => 'health:check-public --token=SECRET_TOKEN']);
$operations->incident('owner-decision', 'SECRET_FINANCIAL_BODY');
$pushed = $operations->dispatchIncidents();
$check($pushed > 0, 'configured legacy push can send a sanitized technical projection');
Http::assertSent(function ($request) use ($check) {
    $raw = $request->body();
    $data = json_decode($raw, true);
    $check($request->url() === 'https://trusted-bridge.example.test/incidents' && in_array($data['category'] ?? null, TechnicalIncidentFeed::CATEGORIES, true), 'push destination is configured and categories are technical only');
    $check(! str_contains($raw, 'SECRET') && ! str_contains($raw, '@') && ! isset($data['summary'], $data['context']), 'legacy push cannot expose stored text, customer data or raw context');
    $check(hash_equals(hash_hmac('sha256', $raw, 'isolated-webhook-secret'), $request->header('X-Trybe-Signature')[0]), 'legacy sanitized push retains signed payload');

    return true;
});
Carbon::setTestNow();
echo 'PASS '.$checks." technical incident and verified support notification checks\n";
