<?php

namespace App\Http\Controllers;

use App\Services\Operations\OperationsAgent;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use Throwable;

/** Fixed funding decision only. Generation failures and free-form errors are not accepted. */
class OperationsRepairNoticeController extends Controller
{
    public const PATH = '/api/operations/repair-notice';

    public const SUMMARY = 'Automatic repair requires a funding decision.';

    public const JOB = 'cloud-repair:funding';

    public function __invoke(Request $request, OperationsAgent $operations)
    {
        $key = (string) config('operations.incident_feed_key', '');
        abort_if(strlen($key) < 32, 404);
        abort_unless($request->getRealMethod() === 'POST' && $request->getPathInfo() === self::PATH && $request->query->count() === 0, 403);
        $body = $request->getContent();
        abort_if(strlen($body) > 256, 413);
        $timestamp = $request->header('X-Trybe-Timestamp', '');
        $signature = $request->header('X-Trybe-Signature', '');
        abort_unless(preg_match('/^[1-9][0-9]{9}$/D', $timestamp) && abs(now('UTC')->timestamp - (int) $timestamp) <= 300
            && preg_match('/^[a-f0-9]{64}$/D', $signature), 403);
        $canonical = $timestamp."\nPOST\n".self::PATH."\n".hash('sha256', $body);
        abort_unless(hash_equals(hash_hmac('sha256', $canonical, $key), $signature), 403);
        try {
            $input = json_decode($body, true, 4, JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            abort(404);
        }
        abort_unless(is_array($input) && count($input) === 2 && array_key_exists('kind', $input) && array_key_exists('run_id', $input)
            && $input['kind'] === 'api_credits_unavailable' && is_int($input['run_id']) && $input['run_id'] > 0, 404);
        // Refuse duplicate keys, including JSON-escaped spellings of the same key.
        preg_match_all('/"((?:[^"\\\\]|\\\\.)*)"\s*:/s', $body, $matches);
        $keys = [];
        foreach ($matches[1] as $raw) {
            $decoded = json_decode('"'.$raw.'"', true);
            abort_unless(is_string($decoded) && ! isset($keys[$decoded]), 404);
            $keys[$decoded] = true;
        }
        abort_unless(count($keys) === 2, 404);
        $replayKey = 'operations:repair-notice:used:'.hash('sha256', $canonical.'|'.$signature);
        abort_unless(Cache::add($replayKey, true, now()->addSeconds(601)), 409);
        $rateKey = 'operations:repair-notice:rate:'.hash('sha256', $key);
        abort_if(RateLimiter::tooManyAttempts($rateKey, 6), 429);
        RateLimiter::hit($rateKey, 60);
        abort_unless(Schema::hasTable('operations_incidents'), 503);
        $fingerprint = hash('sha256', 'owner-decision|'.self::SUMMARY.'|/admin/operations');
        $pdo = DB::connection()->getDriverName() === 'sqlite' ? DB::connection()->getPdo() : null;
        $timeout = $pdo ? (int) $pdo->query('PRAGMA busy_timeout')->fetchColumn() : null;
        try {
            if ($timeout > 250) {
                $pdo->exec('PRAGMA busy_timeout=250');
            }
            $existing = DB::table('operations_incidents')->where('fingerprint', $fingerprint)->first(['id', 'status']);
            if (! $existing || $existing->status !== 'open') {
                $operations->incident('owner-decision', self::SUMMARY, ['job' => self::JOB, 'path' => '/admin/operations']);
            }
            $id = DB::table('operations_incidents')->where('fingerprint', $fingerprint)->value('id');
        } finally {
            if ($timeout > 250) {
                $pdo->exec('PRAGMA busy_timeout='.$timeout);
            }
        }

        // The normal operations dispatcher sends this fixed financial decision.
        // Never dispatch unrelated legacy incidents from a public request.
        return response()->json(['status' => 'queued_for_owner_decision', 'incident_id' => (int) $id])->withHeaders([
            'Cache-Control' => 'private, no-store, max-age=0', 'Pragma' => 'no-cache', 'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
