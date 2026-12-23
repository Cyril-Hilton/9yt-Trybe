<?php

namespace App\Console\Commands;

use App\Mail\UpdatedTransportTicketMail;
use App\Models\Event;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Mail;
use Throwable;

class ResendTransportTickets extends Command
{
    protected $signature = 'transport:resend {slug} {--limit=10} {--dry-run}';

    protected $description = 'Resend individual updated bus tickets with a private idempotency manifest.';

    public function handle(): int
    {
        $event = Event::where('slug', $this->argument('slug'))->firstOrFail();
        if ((int) $event->transport_seat_capacity !== 15) {
            $this->error('Event capacity is not 15; no mail sent.');
            return self::FAILURE;
        }
        if (config('mail.from.address') !== 'support@9yttrybe.com') {
            $this->error('Mail sender is not support@9yttrybe.com; no mail sent.');
            return self::FAILURE;
        }

        $attendees = $event->transportReservations()->with('order')->orderBy('id')->get()
            ->filter(fn ($a) => $a->status === 'valid'
                && ($a->order === null || $a->order->payment_status === 'completed'));
        $badges = [];
        $groups = [];
        foreach ($attendees as $attendee) {
            $badge = (int) $attendee->transport_badge_number;
            $seat = (int) $attendee->transport_seat_number;
            if ($badge < 1 || $seat < 1 || $seat > 15 || isset($badges[$badge][$seat])) {
                $this->error('Invalid or duplicate seat assignment; no mail sent.');
                return self::FAILURE;
            }
            $badges[$badge][$seat] = true;
            if ($attendee->event_order_id) $groups[$attendee->event_order_id][$badge] = true;
        }
        if (collect($groups)->contains(fn ($badges) => count($badges) > 1)) {
            $this->error('A booking group is split between buses; no mail sent.');
            return self::FAILURE;
        }

        $path = storage_path('app/private/transport-resend-'.$event->id.'.json');
        if (!is_dir(dirname($path))) mkdir(dirname($path), 0700, true);
        $lock = fopen($path.'.lock', 'c');
        if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
            $this->warn('Another resend is running.');
            return self::FAILURE;
        }
        try {
            $sent = is_file($path) ? (json_decode(file_get_contents($path), true) ?: []) : [];
            $pending = $attendees->reject(fn ($a) => isset($sent[$a->id]));
            if ($this->option('dry-run')) {
                $this->line(json_encode(['confirmed' => $attendees->count(), 'already_submitted' => count($sent), 'pending' => $pending->count(), 'badges' => array_map('count', $badges)]));
                return self::SUCCESS;
            }

            $limit = min(25, max(1, (int) $this->option('limit')));
            $submitted = 0;
            $failed = 0;
            foreach ($pending->take($limit) as $attendee) {
                if (!filter_var($attendee->attendee_email, FILTER_VALIDATE_EMAIL)) {
                    $failed++;
                    continue;
                }
                try {
                    Mail::to($attendee->attendee_email)->send(new UpdatedTransportTicketMail($attendee));
                    $sent[$attendee->id] = now()->toIso8601String();
                    if (file_put_contents($path, json_encode($sent), LOCK_EX) === false) {
                        throw new \RuntimeException('Could not persist send receipt.');
                    }
                    chmod($path, 0600);
                    $submitted++;
                } catch (Throwable $exception) {
                    report($exception);
                    $failed++;
                }
            }
            $this->line(json_encode(['confirmed' => $attendees->count(), 'submitted_this_run' => $submitted,
                'submitted_total' => count($sent), 'failed_this_run' => $failed,
                'remaining' => $attendees->count() - count($sent)]));
            return $failed === 0 ? self::SUCCESS : self::FAILURE;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }
}
