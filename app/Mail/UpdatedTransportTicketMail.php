<?php

namespace App\Mail;

use App\Models\EventAttendee;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\Part\DataPart;
use Throwable;

class UpdatedTransportTicketMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(public EventAttendee $attendee) {}

    public function build(): self
    {
        $attendee = $this->attendee->loadMissing('event');
        $qrCid = null;
        try {
            $qr = \App\Support\TicketQrCode::png($attendee->ticket_code, 220);
            if ($qr) {
                $contentId = 'transport-ticket-'.$attendee->id.'@9yttrybe';
                $qrCid = 'cid:'.$contentId;
                $this->withSymfonyMessage(function (Email $message) use ($qr, $contentId) {
                    $part = new DataPart($qr, 'ticket-qr.png', 'image/png');
                    $part->asInline();
                    $part->setContentId($contentId);
                    $message->addPart($part);
                });
            }
        } catch (Throwable $exception) {
            report($exception);
        }

        return $this->subject('Updated bus seat and ticket - '.$attendee->event->title)
            ->view('emails.updated-transport-ticket')
            ->with(['attendee' => $attendee, 'event' => $attendee->event, 'qrCid' => $qrCid]);
    }
}
