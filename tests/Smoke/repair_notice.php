<?php

// Isolated authenticated funding notice: fake transport, memory DB, no external requests.
use App\Http\Controllers\OperationsRepairNoticeController;
use App\Services\Operations\OperationsAgent;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\HttpKernel\Exception\HttpException;

require dirname(__DIR__, 2).'/vendor/autoload.php';
foreach (['APP_ENV' => 'testing', 'DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => ':memory:', 'CACHE_STORE' => 'array', 'MAIL_MAILER' => 'array', 'LOG_CHANNEL' => 'null'] as $key => $value) {
    putenv($key.'='.$value);
}
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
set_exception_handler(static function (Throwable $error) {
    fwrite(STDERR, 'FAIL '.$error->getMessage()."\n".$error->getTraceAsString()."\n");
    exit(1);
});
config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:', 'cache.default' => 'array', 'mail.default' => 'array', 'mail.from.address' => 'support@example.test', 'operations.incident_webhook' => null, 'operations.incident_webhook_secret' => null, 'operations.escalation_email' => 'owner@example.test']);
DB::purge('sqlite');
DB::setDefaultConnection('sqlite');
Http::preventStrayRequests();
$mailManager = Mail::getFacadeRoot();
Mail::fake();
Carbon::setTestNow('2026-12-06 20:00:00 UTC');
(require database_path('migrations/2026_12_06_130000_create_operations_agent_tables.php'))->up();
$checks = 0;
$assert = function (bool $condition, string $message) use (&$checks) {
    if (! $condition) {
        throw new RuntimeException($message);
    }$checks++;
};
$secret = str_repeat('isolated-funding-key-', 3);
$controller = app(OperationsRepairNoticeController::class);
$operations = app(OperationsAgent::class);
$request = function (string $body = '{"kind":"api_credits_unavailable","run_id":123}', ?string $timestamp = null, ?string $signature = null, string $method = 'POST', string $path = OperationsRepairNoticeController::PATH) use ($secret): Request {
    $timestamp ??= (string) now()->timestamp;
    $canonical = $timestamp."\nPOST\n".OperationsRepairNoticeController::PATH."\n".hash('sha256', $body);
    $request = Request::create($path, $method, [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'], $body);
    $request->headers->set('X-Trybe-Timestamp', $timestamp);
    $request->headers->set('X-Trybe-Signature', $signature ?? hash_hmac('sha256', $canonical, $secret));

    return $request;
};
$denied = function (Request $request, int $expected, string $message) use ($controller, $operations, $assert) {
    try {
        $controller($request, $operations);
        $actual = 200;
    } catch (HttpException$error) {
        $actual = $error->getStatusCode();
    }$assert($actual === $expected, $message.' ('.$actual.')');
};
config(['operations.incident_feed_key' => '']);
$denied($request(), 404, 'Missing key conceals the endpoint');
config(['operations.incident_feed_key' => 'short']);
$denied($request(), 404, 'Short key conceals the endpoint');
config(['operations.incident_feed_key' => $secret]);
$denied($request(signature: str_repeat('0', 64)), 403, 'Bad signature is refused');
$denied($request(timestamp: (string) now()->subSeconds(301)->timestamp), 403, 'Expired signatures are refused');
$denied($request(timestamp: (string) now()->addSeconds(301)->timestamp), 403, 'Excessive future skew is refused');
$denied($request(timestamp: '1e10'), 403, 'Scientific timestamps are refused');
$denied($request(method: 'GET'), 403, 'Method is signed and fixed');
$denied($request(path: OperationsRepairNoticeController::PATH.'?kind=other'), 403, 'Query parameters are forbidden');
$original = $request();
$tampered = $request(body: '{"kind":"api_credits_unavailable","run_id":124}', signature: $original->header('X-Trybe-Signature'));
$denied($tampered, 403, 'Changing body bytes invalidates the signature');
$feedSignature = hash_hmac('sha256', now()->timestamp."\nGET\n/api/operations/technical-incidents", $secret);
$denied($request(signature: $feedSignature), 403, 'Read-only feed HMAC cannot be replayed as a funding POST');
foreach (['{"kind":"provider_503","run_id":1}', '{"kind":"rate_limit","run_id":1}', '{"kind":"partnership","run_id":1}', '{"kind":"api_credits_unavailable","run_id":1,"error":"SECRET"}', '{"kind":"api_credits_unavailable"}', '{"kind":"api_credits_unavailable","run_id":"123"}', '{"kind":"api_credits_unavailable","run_id":0}', '{"kind":"api_credits_unavailable","run_id":1.5}', '{"kind":"api_credits_unavailable","run_id":9223372036854775808}', '{"kind":"api_credits_unavailable","run_id":1,"run_id":2}', '{"kind":"api_credits_unavailable","run_id":1,"\\u0072un_id":2}', '["api_credits_unavailable",1]', 'bad JSON'] as $body) {
    $denied($request(body: $body), 404, 'Unknown/missing/extra/duplicate fields and malformed types are concealed');
}
$denied($request(body: str_repeat('x', 257)), 413, 'Body size is capped at256bytes');
$assert(DB::table('operations_incidents')->count() === 0, 'Unauthenticated or unsupported events cannot create any financial incident');
DB::statement('PRAGMA busy_timeout=60000');
$response = $controller($original, $operations);
$payload = $response->getData(true);
$assert($response->getStatusCode() === 200 && $payload['status'] === 'queued_for_owner_decision' && $payload['incident_id'] > 0, 'Valid explicit funding classification queues a durable decision');
$assert(str_contains($response->headers->get('Cache-Control'), 'no-store') && $response->headers->get('X-Content-Type-Options') === 'nosniff', 'Notice response is private and noncacheable');
$row = DB::table('operations_incidents')->first();
$assert($row->category === 'owner-decision' && $row->summary === OperationsRepairNoticeController::SUMMARY && json_decode($row->context, true) === ['job' => 'cloud-repair:funding', 'path' => '/admin/operations'], 'Only fixed financial text, job and safe dashboard path are persisted');
$assert(! str_contains(json_encode($row), 'run_id') && ! str_contains(json_encode($row), 'SECRET') && (int) DB::scalar('PRAGMA busy_timeout') === 60000, 'No supplied run text or secrets persist and SQLite setting is restored');
$denied($original, 409, 'The exact valid timestamp/body/signature cannot be replayed');
$second = $controller($request(body: '{"kind":"api_credits_unavailable","run_id":125}'), $operations);
$assert(DB::table('operations_incidents')->count() === 1 && $second->getData(true)['incident_id'] === $payload['incident_id'], 'A new trusted run reuses the same durable owner decision');
for ($i = 126; $i <= 129; $i++) {
    $controller($request(body: '{"kind":"api_credits_unavailable","run_id":'.$i.'}'), $operations);
}
$denied($request(body: '{"kind":"api_credits_unavailable","run_id":130}'), 429, 'Authenticated notices have a bounded global per-minute rate');
$assert(DB::table('operations_incidents')->count() === 1, 'Rate limiting and repeated valid runs never duplicate the incident');
Mail::assertNothingSent();
Mail::assertNothingQueued();
$assert(true, 'Public notice creates only its queue item and never dispatches unrelated legacy emails');
// Verify the existing scheduled dispatcher sends once using a real in-memory
// array transport, never a live SMTP connection.
Mail::swap($mailManager);
$transport = Mail::mailer('array')->getSymfonyTransport();
$before = $transport->messages()->count();
$assert($operations->dispatchIncidents() === 1 && $transport->messages()->count() === $before + 1, 'Existing financial dispatcher accepts the fixed queued decision once');
$assert($operations->dispatchIncidents() === 0 && $transport->messages()->count() === $before + 1, 'last_notified and durable dispatch claim prevent duplicate owner email');
$message = $transport->messages()->last()->getOriginalMessage();
$assert($message->getTo()[0]->getAddress() === 'owner@example.test' && ! str_contains($message->getTextBody(),'run_id'),'Only the configured owner receives the fixed decision notification');
Http::assertNothingSent();
$assert(true,'No external HTTP or production service is contacted');
echo json_encode(['isolated_checks' => $checks, 'production_contacted' => false, 'live_mail_sent' => false],JSON_PRETTY_PRINT)."\n";
