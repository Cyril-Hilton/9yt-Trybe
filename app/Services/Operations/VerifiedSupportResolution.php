<?php

namespace App\Services\Operations;

use App\Models\ChatMessage;
use App\Services\SupportKnowledgeService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;

final class VerifiedSupportResolution
{
    public const ATTESTATION = 'regression-tested-on-live-release';

    public function __construct(private OperationsAgent $operations, private SupportKnowledgeService $knowledge) {}

    public function notify(int $id, string $release, string $verification): array
    {
        if (! config('operations.enabled', true)) {
            return ['status' => 'paused'];
        }
        if (! preg_match('/^[a-f0-9]{40}$/D', $release) || $verification !== self::ATTESTATION) {
            throw new InvalidArgumentException('A full release SHA and case-specific live regression attestation are required.');
        }
        $deployed = (string) config('operations.deployed_release_sha', '');
        if (! preg_match('/^[a-f0-9]{40}$/D', $deployed) || ! hash_equals($deployed, $release)) {
            throw new InvalidArgumentException('The release does not match the deployment evidence on this server.');
        }
        if (! Schema::hasTable('operations_runs') || ! Schema::hasColumn('chat_messages', 'diagnostic_status')) {
            throw new InvalidArgumentException('Support case tracking is not available.');
        }
        $this->requireRecentHealth();
        $lock = Cache::lock('support:verified-case:'.$id, 120);
        if (! $lock->get()) {
            return ['status' => 'busy'];
        }
        $key = ['job' => 'support-case-notification', 'period' => 'case-'.$id.':'.$release];
        try {
            $message = DB::transaction(function () use ($id, $release, $verification, $key) {
                $message = ChatMessage::whereKey($id)->lockForUpdate()->firstOrFail();
                if ($message->status === 'closed' || ! in_array($message->diagnostic_status, ['needs_review', 'technical_reviewed', 'fix_deployed', 'awaiting_customer'], true)
                    || (! $this->knowledge->isTechnicalIssue($message->message) && $message->diagnostic_status !== 'technical_reviewed')) {
                    throw new InvalidArgumentException('Only an open, technically classified support case can receive this update.');
                }
                $marker = 'release-notice:'.$release;
                if (str_contains((string) $message->diagnostic_summary, $marker)) {
                    return null;
                }
                if (! DB::table('operations_runs')->insertOrIgnore($key + ['status' => 'sending', 'started_at' => now(), 'created_at' => now(), 'updated_at' => now(),
                    'result' => json_encode(['case_id' => $id, 'release' => $release, 'verification' => $verification])])) {
                    return null;
                }
                $update = $this->customerMessage($id);
                $message->update([
                    'admin_reply' => trim((string) $message->admin_reply)."\n\n".$update,
                    'replied_by' => null, 'replied_at' => now(), 'status' => 'replied', 'is_read' => false,
                    'diagnostic_status' => 'fix_deployed',
                    // A durable marker also prevents repeat notices after old run rows are pruned.
                    'diagnostic_summary' => trim((string) $message->diagnostic_summary)."\n".$marker.'; '.$verification.'; '.now('UTC')->toIso8601String().'; awaiting customer confirmation.',
                ]);

                return $message;
            });
            if ($message === null) {
                return ['status' => 'already-recorded'];
            }
            $this->operations->resolve('support-case', '/admin/chat?case='.$id, 'support-case');
            $email = $message->sender_email;
            if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
                DB::table('operations_runs')->where($key)->update(['status' => 'completed_in_app', 'finished_at' => now(), 'updated_at' => now()]);

                return ['status' => 'awaiting-customer-in-app'];
            }
            try {
                Mail::raw($this->customerMessage($id), fn ($mail) => $mail->to($email)->subject('An update for your 9YT !TRYBE support case #'.$id));
            } catch (\Throwable $exception) {
                DB::table('operations_runs')->where($key)->update(['status' => 'review_required', 'finished_at' => now(), 'updated_at' => now(), 'result' => json_encode(['case_id' => $id, 'release' => $release, 'error_type' => class_basename($exception)])]);
                $this->operations->incident('support-mail-review', 'A verified support update delivery needs technical review.', ['job' => 'support-case:'.$id, 'path' => '/admin/chat?case='.$id]);

                return ['status' => 'delivery-review-required'];
            }
            DB::table('operations_runs')->where($key)->update(['status' => 'completed', 'finished_at' => now(), 'updated_at' => now()]);

            return ['status' => 'awaiting-customer'];
        } finally {
            $lock->release();
        }
    }

    private function requireRecentHealth(): void
    {
        $health = Cache::get('operations:public-health', []);
        $stamp = $health['checked_at'] ?? '';
        if (! is_string($stamp) || ! preg_match('/^\d{4}-\d{2}-\d{2}T/', $stamp)) {
            throw new InvalidArgumentException('Recent public health evidence is required in addition to the regression attestation.');
        }
        try {
            $date = Carbon::parse($stamp);
        } catch (\Throwable) {
            throw new InvalidArgumentException('Public health evidence has an invalid timestamp.');
        }
        if ($date->isFuture() || $date->lessThan(now()->subMinutes(15)) || ($health['failures'] ?? null) !== 0) {
            throw new InvalidArgumentException('Public health evidence must be recent and have no failures.');
        }
        foreach (['/', '/events', '/user/login'] as $path) {
            $page = collect($health['pages'] ?? [])->firstWhere('path', $path);
            if (! $page || ($page['ok'] ?? null) !== true || ($page['status'] ?? 0) < 200 || $page['status'] >= 400) {
                throw new InvalidArgumentException('Core public page checks must pass before a customer update.');
            }
        }
    }

    private function customerMessage(int $id): string
    {
        return 'An update is live for support case #'.$id.'. Please try the affected step again and let us know whether it works for you. We are keeping your case open for your feedback.';
    }
}
