<?php

namespace App\Mail;

use App\Models\EventAttendee;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\Part\DataPart;

class ComplementaryTicketMail extends Mailable
{
    use Queueable, SerializesModels;

    public EventAttendee $attendee;

    public function __construct(EventAttendee $attendee)
    {
        $this->attendee = $attendee;
    }

    public function build()
    {
        $attendee = $this->attendee->load(['event', 'ticket']);
        $event = $attendee->event;
        $embeddedCid = null;
        $qrCodeUrl = null;

        if ($attendee->ticket_code) {
            $qrCodeData = \App\Support\TicketQrCode::png($attendee->ticket_code);

            if ($qrCodeData) {
                $contentId = 'qr-' . $attendee->id . '@conference-portal';
                $embeddedCid = 'cid:' . $contentId;

                $this->withSymfonyMessage(function (Email $message) use ($qrCodeData, $contentId, $attendee) {
                    $part = new DataPart($qrCodeData, 'qr-' . $attendee->id . '.png', 'image/png');
                    $part->asInline();
                    $part->setContentId($contentId);
                    $message->addPart($part);
                });
            }
        }

        $embeddedBannerCid = null;
        $bannerPath = $event->flier_path;
        $hasRemoteBanner = $bannerPath && (str_starts_with($bannerPath, 'http://') || str_starts_with($bannerPath, 'https://'));
        if ($bannerPath && !$hasRemoteBanner && Storage::disk('public')->exists($bannerPath)) {
            $bannerData = Storage::disk('public')->get($bannerPath);
            $bannerMime = Storage::disk('public')->mimeType($bannerPath) ?: 'image/jpeg';
            $bannerContentId = 'event-banner-' . $attendee->id . '@conference-portal';
            $embeddedBannerCid = 'cid:' . $bannerContentId;
            $this->withSymfonyMessage(function (Email $message) use ($bannerData, $bannerMime, $bannerContentId, $bannerPath) {
                $part = new DataPart($bannerData, basename($bannerPath), $bannerMime);
                $part->asInline();
                $part->setContentId($bannerContentId);
                $message->addPart($part);
            });
        }

        return $this->subject('Complementary Ticket for ' . $attendee->event->title)
            ->view('emails.complementary-ticket')
            ->with([
                'attendee' => $attendee,
                'event' => $attendee->event,
                'embeddedCid' => $embeddedCid,
                'embeddedBannerCid' => $embeddedBannerCid,
                'qrCodeUrl' => $qrCodeUrl,
            ]);
    }
}
