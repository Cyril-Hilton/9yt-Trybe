<?php

namespace App\Mail;

use App\Models\EventAttendee;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Http;
use SimpleSoftwareIO\QrCode\Facades\QrCode;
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
            $qr = extension_loaded('imagick')
                ? QrCode::format('png')->size(220)->margin(1)->generate($attendee->ticket_code)
                : null;
            if (!$qr) {
                $response = Http::timeout(5)->get('https://api.qrserver.com/v1/create-qr-code/', [
                    'size' => '220x220', 'data' => $attendee->ticket_code,
                ]);
                if ($response->successful()) $qr = $response->body();
            }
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
