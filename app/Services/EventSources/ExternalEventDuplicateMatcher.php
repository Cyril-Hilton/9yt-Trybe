<?php

namespace App\Services\EventSources;

use App\Models\Event;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

/** Finds corroborated announcements without modifying the listing that owns them. */
class ExternalEventDuplicateMatcher
{
    public function find(array $payload): ?Event
    {
        // Unknown location is not evidence that two similarly named nights share a venue.
        if (empty($payload['country_code']) || empty($payload['city'])) {
            return null;
        }

        $start = CarbonImmutable::parse($payload['start_date'])->utc();
        $candidates = Event::where('status', '!=', 'cancelled')
            ->where('country_code', $payload['country_code'])
            ->whereRaw('LOWER(TRIM(city)) = ?', [Str::lower(trim($payload['city']))])
            ->whereBetween('start_date', [$start->subHours(26), $start->addHours(26)])
            ->orderBy('id')->limit(200)->get();

        foreach ($candidates as $event) {
            $precise = ! ($payload['time_to_be_confirmed'] ?? false) && ! $event->time_to_be_confirmed;
            $sameTime = $precise
                ? $event->start_date->getTimestamp() === $start->getTimestamp()
                : $event->start_date->copy()->setTimezone($event->timezone ?: 'UTC')->format('Y-m-d')
                    === $start->setTimezone($payload['timezone'])->format('Y-m-d');
            if (! $sameTime) {
                continue;
            }
            $sameTitle = $this->words($event->title) === $this->words($payload['title']);
            $sameAnnouncedTitle = $this->announcedTitle($event->title) !== ''
                && $this->announcedTitle($event->title) === $this->announcedTitle($payload['title'])
                && $this->compatibleYears($event->title, $payload['title']);
            $sameVenue = ! empty($payload['venue_name']) && ! empty($event->venue_name)
                && $this->words($event->venue_name) === $this->words($payload['venue_name']);
            $booking = $this->eventBookingUrl($payload['external_ticket_url'] ?? null);
            $sameBooking = $booking !== null && $booking === $this->eventBookingUrl($event->external_ticket_url);

            // Date-only rows require the same specific event booking URL. A shared venue
            // homepage, tracking URL, title alone, or separate precise showtimes never merge.
            if ($sameVenue && (($precise && $sameTitle) || ($sameBooking && $sameAnnouncedTitle))) {
                return $event;
            }
        }

        return null;
    }

    private function words(?string $value): string
    {
        return trim(preg_replace('/[^\pL\pN]+/u', ' ', Str::lower($value ?? '')) ?? '');
    }

    private function announcedTitle(?string $value): string
    {
        // Publishers often append the year or "official tickets" to the same
        // announcement. No fuzzy artist, venue, date or edition matching.
        return trim(preg_replace('/\s+/', ' ', preg_replace('/\b(?:20\d{2}|official|tickets)\b/u', '', $this->words($value)) ?? '') ?? '');
    }

    private function compatibleYears(string $left, string $right): bool
    {
        preg_match_all('/\b20\d{2}\b/', $left, $leftYears);
        preg_match_all('/\b20\d{2}\b/', $right, $rightYears);

        return empty($leftYears[0]) || empty($rightYears[0]) || $leftYears[0] === $rightYears[0];
    }

    private function eventBookingUrl(?string $url): ?string
    {
        $parts = $url ? parse_url($url) : false;
        if (! is_array($parts) || ($parts['scheme'] ?? '') !== 'https' || empty($parts['host'])
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['port'])) {
            return null;
        }
        $path = rtrim($parts['path'] ?? '', '/');
        if (! preg_match('~/(?:events?|e|shows?|tickets?|buy|checkout)/[^/]+|^/\d+$~i', $path)) {
            return null;
        }
        parse_str($parts['query'] ?? '', $query);
        foreach (array_keys($query) as $key) {
            if (str_starts_with(strtolower($key), 'utm_') || in_array(strtolower($key), ['fbclid', 'gclid'], true)) {
                unset($query[$key]);
            }
        }
        ksort($query);

        return strtolower($parts['host']).$path.($query ? '?'.http_build_query($query) : '');
    }
}
