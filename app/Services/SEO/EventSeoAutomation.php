<?php

namespace App\Services\SEO;

use App\Models\Event;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class EventSeoAutomation
{
    /** Fill gaps without paid services; refresh only text matching our prior deterministic output. */
    public function prepare(Event $event, bool $refreshGenerated = false): bool
    {
        if ($event->status !== 'approved') {
            return false;
        }
        $generated = $this->metadata($event);
        $previous = null;
        if ($refreshGenerated && $event->exists) {
            $previousEvent = new Event;
            $previousEvent->setRawAttributes($event->getRawOriginal(), true);
            $previousEvent->setRelation('categories', $event->categories);
            $previous = $this->metadata($previousEvent);
        }
        $updates = [];
        foreach ($generated as $field => $value) {
            $current = $event->getAttribute($field);
            if ((blank($current) || ($previous !== null && $current === $previous[$field])) && $current !== $value) {
                $updates[$field] = $value;
            }
        }
        if ($updates === []) {
            return false;
        }
        // Metadata repair is not a new event announcement or a reason to fake sitemap lastmod.
        Event::withoutTimestamps(fn () => $event->forceFill($updates)->saveQuietly());
        $this->invalidatePublicCache();

        return true;
    }

    public function invalidatePublicCache(): void
    {
        DB::afterCommit(fn () => Cache::forever('public:events:revision', (string) Str::uuid()));
    }

    private function metadata(Event $event): array
    {
        $title = $this->text($event->title);
        $city = $this->text($event->city);
        $region = $this->text($event->region);
        $country = $this->text($event->country_code);
        $place = $city ?: $region ?: $country;
        $date = $event->start_date?->copy()->setTimezone($event->timezone ?: 'UTC')->format('F j, Y');
        $venue = $this->text($event->venue_name);
        $locationAnswer = $event->location_type === 'online' ? "{$title} is an online event."
            : ($venue ? "{$title} will take place at {$venue}."
                : ($place ? "{$title} is listed in {$place}. The venue is to be confirmed." : 'The venue is to be confirmed.'));
        $summary = $this->text($event->summary ?: $event->overview);
        $fallback = "Discover {$title}".($place ? " in {$place}" : '').($date ? " on {$date}" : '')
            .'. View event details and booking information on 9yt !Trybe.';
        $titleTags = collect(preg_split('/[^\pL\pN]+/u', Str::lower($title)))
            ->filter(fn ($word) => mb_strlen($word) >= 3)->take(8);
        $tags = $titleTags->merge($event->categories->pluck('name'))
            ->merge([$city, $region, $country, $event->event_type, $place ? "events in {$place}" : 'events', 'event tickets'])
            ->filter()->map(fn ($tag) => $this->text($tag))->filter()
            ->unique(fn ($tag) => Str::lower($tag))->values()->take(15)->all();
        $faqs = array_values(array_filter([
            $date ? [
                'question' => "When is {$title}?",
                'answer' => "{$title} is scheduled for {$date}."
                    .($event->time_to_be_confirmed ? ' The event time is to be confirmed.' : '')
                    .' Check the event page for organizer updates.',
            ] : null,
            [
                'question' => "Where is {$title} happening?",
                'answer' => $locationAnswer.' Check the official event announcement for location details.',
            ],
            [
                'question' => "How can I get tickets for {$title}?",
                'answer' => $event->is_external
                    ? 'Check the official booking links, reservation details or USSD information shown on the event page. Availability is confirmed by the organizer.'
                    : 'Check the ticket options on the event page for availability and booking information.',
            ],
        ]));

        return [
            'meta_title' => Str::limit($title.($place ? " in {$place}" : '').' | Event Details', 60, ''),
            'meta_description' => Str::limit($summary ?: $fallback, 155, ''),
            'ai_tags' => $tags,
            'ai_faqs' => $faqs,
        ];
    }

    private function text(mixed $value): string
    {
        return trim(preg_replace('/\s+/u', ' ', strip_tags(html_entity_decode((string) $value, ENT_QUOTES | ENT_HTML5, 'UTF-8'))) ?? '');
    }
}
