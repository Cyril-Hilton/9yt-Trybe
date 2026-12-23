<?php

namespace App\Mail;

use App\Models\EventOrder;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\Part\DataPart;

class TicketConfirmationMail extends Mailable
{
    use Queueable, SerializesModels;

    public EventOrder $order;

    public function __construct(EventOrder $order)
    {
        $this->order = $order;
    }

    /**
     * Build the message and embed QR codes as raw data, avoiding temporary file storage.
     *
     * @return $this
     */
    public function build()
    {
        // Stores attendee IDs mapped to the Content ID (CID) used for embedding.
        $embeddedCids = [];
        $inlineParts = [];

        foreach ($this->order->attendees as $attendee) {
            if ($attendee->ticket_code) {
                $qrCodeData = \App\Support\TicketQrCode::png($attendee->ticket_code);

                if ($qrCodeData) {
                    $contentId = 'qr-' . $attendee->id . '@conference-portal';
                    $embeddedCids[$attendee->id] = 'cid:' . $contentId;
                    $inlineParts[] = [
                        'content_id' => $contentId,
                        'name' => 'qr-' . $attendee->id . '.png',
                        'data' => $qrCodeData,
                    ];
                } else {
                    $embeddedCids[$attendee->id] = null;
                }
            }
        }

        $embeddedBannerCid = null;
        $bannerPath = $this->order->event?->flier_path;
        $hasRemoteBanner = $bannerPath && (str_starts_with($bannerPath, 'http://') || str_starts_with($bannerPath, 'https://'));
        if ($bannerPath && !$hasRemoteBanner && Storage::disk('public')->exists($bannerPath)) {
            $bannerData = Storage::disk('public')->get($bannerPath);
            $bannerMime = Storage::disk('public')->mimeType($bannerPath) ?: 'image/jpeg';
            $embeddedBannerCid = 'cid:event-banner@conference-portal';
            $inlineParts[] = [
                'content_id' => 'event-banner@conference-portal',
                'name' => basename($bannerPath),
                'data' => $bannerData,
                'mime' => $bannerMime,
            ];
        }

        if (!empty($inlineParts)) {
            $this->withSymfonyMessage(function (Email $message) use ($inlineParts) {
                foreach ($inlineParts as $part) {
                    $dataPart = new DataPart($part['data'], $part['name'], $part['mime'] ?? 'image/png');
                    $dataPart->asInline();
                    $dataPart->setContentId($part['content_id']);
                    $message->addPart($dataPart);
                }
            });
        }

        return $this->view('emails.ticket-confirmation')
            ->subject('Your Tickets for ' . $this->order->event->title)
            ->with([
                'order' => $this->order,
                // Pass the CIDs, NOT temporary file paths
                'embeddedCids' => $embeddedCids, 
                'embeddedBannerCid' => $embeddedBannerCid,
            ]);
    }
}
