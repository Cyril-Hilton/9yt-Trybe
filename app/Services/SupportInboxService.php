<?php

namespace App\Services;

use App\Models\SupportInboxMessage;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

class SupportInboxService
{
    public function __construct(private SupportKnowledgeService $knowledge) {}

    public function process(bool $bootstrap = false): array
    {
        if (! $bootstrap && (! config('services.support_inbox.enabled', false) || ! config('services.support_agent.enabled', true))) {
            return $this->result('disabled');
        }
        if (! function_exists('imap_open')) {
            return $this->result('imap_unavailable');
        }
        return Cache::lock('support-inbox-processing', 3600)->get(fn () => $this->processMailbox($bootstrap))
            ?: $this->result('busy');
    }

    private function result(string $outcome): array
    {
        return ['outcome' => $outcome, 'processed' => 0, 'replied' => 0, 'escalated' => 0, 'baselined' => 0, 'failed' => 0];
    }

    private function processMailbox(bool $bootstrap): array
    {
        imap_timeout(IMAP_OPENTIMEOUT, 15);
        imap_timeout(IMAP_READTIMEOUT, 20);
        imap_timeout(IMAP_WRITETIMEOUT, 20);
        imap_timeout(IMAP_CLOSETIMEOUT, 10);

        $mailbox = sprintf('{%s:%d/imap/ssl}INBOX', config('services.support_inbox.host'), config('services.support_inbox.port'));
        $inbox = @imap_open($mailbox, config('services.support_inbox.username'), config('services.support_inbox.password'), OP_READONLY);
        if ($inbox === false) {
            Log::warning('Support inbox login failed.');

            return $this->result('connection_failed');
        }

        // A mail client can mark a message as read before the next scheduler pass.
        // Search the recent mailbox window and rely on message-ID deduplication instead.
        $result = $this->result('ok');
        try {
            imap_errors(); // Discard earlier requests' buffered errors before inspecting this search.
            $all = imap_search($inbox, 'ALL', SE_UID);
            if ($all === false && imap_errors()) {
                return $this->result('read_failed');
            }
            $uids = array_slice($all ?: [], -100);
            foreach ($uids as $uid) {
                $overview = imap_fetch_overview($inbox, (string) $uid, FT_UID)[0] ?? null;
                if (! $overview) {
                    $result['outcome'] = 'read_failed';
                    continue;
                }

                $from = $this->address($overview->from ?? '');
                $subject = Str::limit($this->decode((string) ($overview->subject ?? '')), 191, '');
                $case = app(\App\Services\Operations\HostingCase::class);
                if ($case->matchesSubject($subject)) {
                    // Vendor replies to this case must never enter customer autoresponse.
                    if (! $bootstrap) {
                        $case->receive($from['email'], $subject, (string) ($overview->message_id ?? ''),
                            (string) imap_fetchheader($inbox, $uid, FT_UID), fn () => $this->messageText($inbox, $uid));
                    }
                    continue;
                }
                if (! $this->isCustomerSender($from['email'])) {
                    continue;
                }
                $headers = imap_fetchheader($inbox, $uid, FT_UID);
                if ($headers === false) {
                    $result['outcome'] = 'read_failed';
                    continue;
                }
                if ($this->isAutomatedMessage($headers)) {
                    continue;
                }

                $messageId = trim((string) ($overview->message_id ?? 'imap-'.$uid.'-'.($overview->udate ?? time())));
                if (strlen($messageId) > 191 || preg_match('/[\r\n\x00-\x1F]/', $messageId)) {
                    $messageId = 'imap-'.hash('sha256', $messageId);
                }
                $message = SupportInboxMessage::where('message_id', $messageId)->first();
                if ($message && ! in_array($message->status, ['received', 'reply_failed'], true)) {
                    continue;
                }

                $body = $this->messageText($inbox, $uid);
                if ($body === null) {
                    $result['outcome'] = 'read_failed';
                    continue;
                }
                $message ??= SupportInboxMessage::create([
                    'message_id' => $messageId,
                    'from_email' => $from['email'],
                    'from_name' => Str::limit($from['name'] ?? '', 191, ''),
                    'subject' => $subject,
                    'body' => $body,
                    'classification' => 'general',
                    'status' => 'received',
                    'received_at' => isset($overview->udate) ? now()->setTimestamp((int) $overview->udate) : now(),
                ]);
                $result['processed']++;

                if ($bootstrap) {
                    $message->update(['status' => 'baselined']);
                    $result['baselined']++;

                    continue;
                }

                if ($this->replyTo($message)) {
                    $result['replied']++;
                    if ($message->status === 'needs_review') {
                        $result['escalated']++;
                    }
                } elseif ($message->status === 'reply_failed') {
                    $result['failed']++;
                    $result['outcome'] = 'reply_failure';
                }
            }
        } finally {
            imap_close($inbox);
        }

        return $result;
    }

    public function replyTo(SupportInboxMessage $message): bool
    {
        if (! config('services.support_agent.enabled', true) || ! $this->isCustomerSender($message->from_email)) {
            return false;
        }

        $answer = $this->knowledge->respond($message->subject."\n".$message->body);
        $reply = $this->replyFor($answer['reply'], $message->from_name);
        $claimed = SupportInboxMessage::whereKey($message->id)
            ->whereIn('status', ['received', 'reply_failed'])
            ->update(['classification' => $answer['classification'], 'status' => 'reply_sending', 'reply_body' => $reply]);
        if (! $claimed) {
            return false;
        }

        try {
            Mail::raw($reply, function ($mail) use ($message) {
                $mail->to($message->from_email)->subject($this->replySubject($message->subject ?? ''));
                $headers = $mail->getSymfonyMessage()->getHeaders();
                $headers->addTextHeader('Auto-Submitted', 'auto-replied');
                $headers->addTextHeader('X-Auto-Response-Suppress', 'All');
                if (preg_match('/^<[^<>\s]+@[^<>\s]+>$/D', $message->message_id)) {
                    $headers->addTextHeader('In-Reply-To', $message->message_id);
                    $headers->addTextHeader('References', $message->message_id);
                }
            });
        } catch (\Throwable $exception) {
            Log::warning('Support inbox reply failed.', ['inbox_id' => $message->id, 'error_type' => class_basename($exception)]);
            $message->update(['status' => 'reply_failed']);

            return false;
        }

        // A crash after SMTP acceptance leaves reply_sending for manual review;
        // do not automatically repeat a message whose delivery is uncertain.
        $message->update(['status' => $answer['escalate'] ? 'needs_review' : 'replied', 'replied_at' => now()]);
        $message->refresh();

        return true;
    }

    private function replyFor(string $reply, ?string $name): string
    {
        $name = Str::limit(trim(preg_replace('/[\r\n\x00-\x1F]+/', ' ', strip_tags($name ?? ''))), 100, '');
        $greeting = 'Hello'.($name ? ' '.trim($name) : '').',';

        return "$greeting\n\n$reply\n\nKind regards,\n9YT !TRYBE automated support assistant\n".rtrim((string) config('app.url'), '/');
    }

    private function messageText($inbox, int $uid): ?string
    {
        $structure = imap_fetchstructure($inbox, (string) $uid, FT_UID);
        if ($structure === false) {
            return null;
        }
        $part = $this->findTextPart($structure);
        $section = $part['section'] ?? '';
        $body = $section === ''
            ? imap_body($inbox, (string) $uid, FT_UID)
            : imap_fetchbody($inbox, (string) $uid, $section, FT_UID);
        if ($body === false) {
            return null;
        }
        $encoding = $part['encoding'] ?? ($structure->encoding ?? 0);
        $body = match ($encoding) {
            3 => base64_decode($body, true) ?: '',
            4 => quoted_printable_decode($body),
            default => $body,
        };
        $body = html_entity_decode(strip_tags($body), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $body = preg_split('/\n\s*(On .+ wrote:|From:|>)/i', $body, 2)[0] ?? $body;

        return Str::limit(trim($body), 6000, '');
    }

    private function findTextPart(object|false $structure, string $prefix = ''): array
    {
        if (($structure->type ?? null) === 0 && strtolower($structure->subtype ?? 'plain') === 'plain') {
            return ['section' => $prefix, 'encoding' => $structure->encoding ?? 0];
        }
        foreach ($structure->parts ?? [] as $index => $part) {
            $section = $prefix === '' ? (string) ($index + 1) : $prefix.'.'.($index + 1);
            $found = $this->findTextPart($part, $section);
            if ($found) {
                return $found;
            }
        }

        return [];
    }

    private function replySubject(string $subject): string
    {
        $subject = Str::limit(trim(preg_replace('/[\r\n\x00-\x1F]+/', ' ', $subject)), 240, '');

        return Str::startsWith(Str::lower($subject), 're:') ? $subject : 'Re: '.$subject;
    }

    private function isAutomatedMessage(string $headers): bool
    {
        $headers = preg_replace('/\r?\n[\t ]+/', ' ', $headers);

        return (bool) preg_match('/^(?:Auto-Submitted:\s*(?!no\s*$)\S+|Precedence:\s*(?:bulk|list|junk)\b|List-Id:|X-Auto-Response-Suppress:\s*(?:all|autoreply)\b|Return-Path:\s*<>)/im', $headers);
    }

    private function decode(string $value): string
    {
        $decoded = imap_mime_header_decode($value);

        return collect($decoded)->pluck('text')->implode('');
    }

    private function isCustomerSender(string $email): bool
    {
        $email = Str::lower(trim($email));
        if (strlen($email) > 191 || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return false;
        }
        if (strcasecmp($email, (string) config('mail.from.address')) === 0) {
            return false;
        }
        if (strcasecmp($email, (string) config('services.support_inbox.username')) === 0) {
            return false;
        }
        if (Str::endsWith($email, '@9yttrybe.com')) {
            return false;
        }

        return ! preg_match('/^(?:mailer-daemon|postmaster|cpanel|no[._-]?reply|do[._-]?not[._-]?reply)(?:[+._-]|$)/i', Str::before($email, '@'));
    }

    private function address(string $value): array
    {
        $item = imap_rfc822_parse_adrlist($value, '');
        $first = $item[0] ?? null;
        $email = $first ? (($first->mailbox ?? '').'@'.($first->host ?? '')) : '';

        return ['email' => filter_var($email, FILTER_VALIDATE_EMAIL) ? $email : '', 'name' => $first?->personal ?? null];
    }
}
