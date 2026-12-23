<?php

namespace App\Observers;

use App\Models\Event;
use App\Services\SEO\EventSeoAutomation;
use App\Services\SEO\IndexNowService;
use Illuminate\Support\Facades\DB;

class EventObserver
{
    private const PUBLIC_FIELDS = [
        'status', 'slug', 'title', 'summary', 'overview', 'start_date', 'end_date',
        'venue_name', 'venue_address', 'venue_latitude', 'venue_longitude', 'region', 'city',
        'country_code', 'timezone', 'location_type', 'online_link', 'banner_image',
        'external_ticket_url', 'external_ussd_code', 'external_reservation_phone',
        'time_to_be_confirmed', 'end_time_to_be_confirmed', 'meta_title', 'meta_description',
    ];

    public function created(Event $event): void
    {
        $this->maintain($event, false);
    }

    public function updated(Event $event): void
    {
        if ($event->wasChanged(self::PUBLIC_FIELDS)) {
            $this->maintain($event, true);
        }
    }

    public function deleted(Event $event): void
    {
        if ($event->status === 'approved') {
            $this->queue($event->public_url);
        }
    }

    private function maintain(Event $event, bool $refreshGenerated): void
    {
        $wasPublic = $event->getRawOriginal('status') === 'approved';
        if ($event->status !== 'approved' && ! $wasPublic) {
            return;
        }
        $previousSlug = $event->getRawOriginal('slug');
        $slugChanged = $event->wasChanged('slug');
        if ($event->status === 'approved') {
            app(EventSeoAutomation::class)->prepare($event, $refreshGenerated);
        }
        $urls = [$event->public_url];
        if ($slugChanged && $previousSlug) {
            $urls[] = route('events.show', $previousSlug);
        }
        $this->queue(...$urls);
    }

    private function queue(string ...$urls): void
    {
        app(EventSeoAutomation::class)->invalidatePublicCache();
        DB::afterCommit(fn () => app(IndexNowService::class)->queueUrls($urls));
    }
}
