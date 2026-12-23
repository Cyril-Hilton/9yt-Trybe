<?php

namespace App\Services;

use App\Mail\ChatReplyNotification;
use App\Models\ChatMessage;
use App\Services\Operations\OperationsAgent;
use DateTimeZone;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use function Illuminate\Support\defer;

class SupportChatService
{
    public function __construct(private SupportKnowledgeService $knowledge, private SupportConversationService $conversation) {}

    public function reply(ChatMessage $message, string $audience = 'guest', ?string $timezone = null): void
    {
        if ($message->admin_reply !== null) {
            return;
        }
        $needsDiagnostics = (bool) $message->screenshot_path || $this->knowledge->isTechnicalIssue($message->message);
        if ($needsDiagnostics) {
            $message->update(['diagnostic_status' => 'needs_review', 'diagnostic_summary' => $message->screenshot_path
                ? 'Private screenshot saved for support review. Automated image analysis has not been performed.'
                : 'Reported application issue saved for diagnostic review. No fix has been verified.']);
            try {
                app(OperationsAgent::class)->incident('support-case', 'A support case needs diagnostic review.', ['path' => '/admin/chat?case='.$message->id, 'job' => 'support-case']);
            } catch (\Throwable $exception) {
                Log::warning('Support case diagnostic tracking unavailable.', ['chat_id' => $message->id, 'error_type' => class_basename($exception)]);
            }
        }
        if (! config('services.support_agent.enabled', true)) {
            return;
        }
        $clock = $needsDiagnostics ? null : $this->timeReply($message->message, $timezone);
        $answer = $clock !== null
            ? ['classification' => 'time', 'reply' => $clock, 'escalate' => false]
            : $this->knowledge->respond($message->message, $audience);
        if ($needsDiagnostics) {
            $answer = ['escalate' => true, 'reply' => 'Thanks for flagging this. I have saved your message'.($message->screenshot_path ? ' and private screenshot' : '').' as support case #'.$message->id.' for review. '.($message->screenshot_path
                ? 'A support reviewer can open the screenshot securely. Please tell us what you were trying to do and what happened; the image has not been analysed automatically.'
                : 'Please share the page, what you clicked and what happened. You can attach a screenshot too.').' Please keep passwords, payment details and one-time codes out of your message.'];
        }
        elseif (in_array($answer['classification'], ['unknown', 'greeting', 'about', 'discovery'], true)) {
            try {
                $conversational = $this->conversation->answer($message, $audience, $answer['reply']);
            } catch (\Throwable $exception) {
                Log::warning('Conversational support fallback used.', ['error_type' => class_basename($exception)]);
                $conversational = null;
            }
            if ($conversational !== null) {
                $answer = ['escalate' => false, 'reply' => $conversational];
            }
        }
        $updated = ChatMessage::whereKey($message->id)
            ->whereNull('admin_reply')
            ->where('status', 'pending')
            ->update([
                'admin_reply' => $answer['reply'],
                'replied_by' => null,
                'replied_at' => now(),
                // An acknowledgement must not take a human-review request out of the inbox.
                'status' => $answer['escalate'] ? 'pending' : 'replied',
                'is_read' => false,
            ]);

        if (! $updated) {
            return;
        }

        $message->refresh();

        if ($message->sender_email) {
            defer(function () use ($message) {
                try {
                    Mail::to($message->sender_email)->send(new ChatReplyNotification($message));
                } catch (\Throwable $exception) {
                    // The in-app answer remains available if the mail provider is down.
                    Log::warning('Automated chat reply email failed.', [
                        'chat_id' => $message->id,
                        'error_type' => class_basename($exception),
                    ]);
                }
            });
        }
    }

    /** Answer simple time questions from the server clock, without spending an AI or web-search request. */
    public function timeReply(string $question, ?string $timezone = null): ?string
    {
        $text = mb_strtolower(trim($question));
        if (preg_match('/\b(event|show|concert|ticket|start|end|begin)\b/u', $text)
            || ! preg_match("/\\b(?:what(?: is|'s|s)? (?:the )?time(?: is it)?|what says the time|time (?:right )?now|current time|tell me (?:the )?time)\\b/iu", $text)) {
            return null;
        }

        $zone = is_string($timezone) && in_array($timezone, DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC), true)
            ? $timezone : 'Africa/Accra';
        $clock = now($zone);
        return "It's ".$clock->format('g:i A')." on ".$clock->format('l, j F').($zone === 'Africa/Accra'
            ? ' in Ghana (GMT).' : ' in your device time zone ('.$zone.').');
    }
}
