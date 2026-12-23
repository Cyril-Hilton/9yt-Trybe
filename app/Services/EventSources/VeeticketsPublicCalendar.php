<?php

namespace App\Services\EventSources;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use RuntimeException;

/** Read the public server-rendered programme; never execute JavaScript or fetch an embedded URL. */
final class VeeticketsPublicCalendar
{
    private array $reviewIssues = [];

    public function reviewIssues(): array
    {
        return $this->reviewIssues;
    }

    public function parse(string $body, array $defaults): array
    {
        $this->reviewIssues = [];
        if (strlen($body) > EventSourceFetcher::MAX_BYTES) {
            throw new RuntimeException('The public programme exceeds the source size limit.');
        }
        if (($defaults['timezone'] ?? null) !== 'Africa/Accra' || ($defaults['country_code'] ?? null) !== 'GH' || ($defaults['city'] ?? null) !== 'Accra') {
            throw new RuntimeException('This reviewed programme requires its explicit Accra, Ghana timezone and location defaults.');
        }
        preg_match_all('~<script\b[^>]*>(.*?)</script\s*>~is', $body, $scripts);
        if (count($scripts[1]) > 200) {
            throw new RuntimeException('The public programme contains too many script fragments.');
        }
        $announcements = [];
        foreach ($scripts[1] as $script) {
            if (! preg_match('~^\s*self\.__next_f\.push\((\[.*\])\)\s*;?\s*$~sD', $script, $match)) {
                continue;
            }
            try {
                $chunk = json_decode($match[1], true, 32, JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                continue;
            }
            if (! is_array($chunk) || count($chunk) !== 2 || $chunk[0] !== 1 || ! is_string($chunk[1])) {
                continue;
            }
            foreach (explode("\n", $chunk[1]) as $line) {
                if (! preg_match('/^[a-z0-9]+:(.*)$/sD', $line, $frame)) {
                    continue;
                }
                try {
                    $document = json_decode($frame[1], true, 32, JSON_THROW_ON_ERROR);
                } catch (\JsonException) {
                    continue;
                }
                $this->collect($document, $announcements);
            }
        }
        if ($announcements === []) {
            throw new RuntimeException('No public structured Veetickets programme was found.');
        }
        $events = [];
        foreach ($announcements as $id => $announcement) {
            if ($announcement === null) {
                continue;
            }
            try {
                $event = $this->announcement($announcement);
                if ($event !== null) {
                    $events[] = $event;
                }
            } catch (InvalidArgumentException $error) {
                $this->reviewIssues[] = 'Veetickets announcement '.$id.' excluded: '.$error->getMessage();
            }
        }

        return $events;
    }

    private function collect(mixed $node, array &$announcements): void
    {
        if (! is_array($node)) {
            return;
        }
        if (isset($node['_id'], $node['name'], $node['startDate'])) {
            $id = $node['_id'];
            if (! is_string($id) || ! preg_match('/^[a-f0-9]{24}$/D', $id)) {
                $this->reviewIssues[] = 'Veetickets announcement with an invalid stable identity was excluded.';

                return;
            }
            // Do not retain RSVP contacts, ticket customers, analytics or unrelated fields.
            $public = array_intersect_key($node, array_flip(['_id', 'name', 'location', 'venueName', 'city', 'description', 'startDate', 'endDate', 'startTime', 'endTime', 'photos', 'suffix', 'isActive', 'showOnWeb', 'country', 'countryCode']));
            // React text references are rendering instructions, not event copy.
            if (is_string($public['description'] ?? null) && preg_match('/^\$[a-z0-9]+$/iD', $public['description'])) {
                unset($public['description']);
            }
            if (array_key_exists($id, $announcements) && $announcements[$id] !== $public) {
                $announcements[$id] = null;
                $this->reviewIssues[] = 'Veetickets announcement '.$id.' has conflicting repeated public data; review is required.';
            } elseif (! array_key_exists($id, $announcements)) {
                $announcements[$id] = $public;
            }
            if (count($announcements) > min(200, max(1, (int) config('event_sources.max_events_per_source', 200)))) {
                throw new RuntimeException('The public programme exceeds the bounded announcement limit.');
            }

            return;
        }
        foreach ($node as $child) {
            $this->collect($child, $announcements);
        }
    }

    private function announcement(array $event): ?array
    {
        if (($event['isActive'] ?? false) !== true || ($event['showOnWeb'] ?? true) !== true) {
            return null;
        }
        $address = is_array($event['location'] ?? null) ? ($event['location']['address'] ?? '') : '';
        $city = $event['city'] ?? '';
        if (! is_string($address) || ! is_string($city)) {
            throw new InvalidArgumentException('The published location is not plain text.');
        }
        if (strcasecmp(trim($city), 'Accra') !== 0 && ! preg_match('/\bAccra\b/iu', $address)) {
            return null; // A multi-country platform must not relabel other cities as Accra.
        }
        foreach (['country', 'countryCode'] as $field) {
            if (isset($event[$field]) && (! is_string($event[$field]) || ! in_array(strtoupper(trim($event[$field])), ['GH', 'GHANA'], true))) {
                throw new InvalidArgumentException('The explicit country conflicts with the reviewed Ghana programme.');
            }
        }
        $title = $this->plain($event['name']);
        if (preg_match('/\b(?:test event|demo event|probe fund|coming soon)\b/iu', $title)) {
            throw new InvalidArgumentException('A test or unannounced placeholder is not a public event.');
        }
        $suffix = $event['suffix'] ?? null;
        if (! is_string($suffix) || ! preg_match('/^[a-z0-9][a-z0-9-]{0,149}$/D', $suffix)) {
            throw new InvalidArgumentException('The announced booking slug is invalid.');
        }
        $startDay = $this->calendarDay($event['startDate']);
        $start = $this->timestamp($startDay, $event['startTime'] ?? null);
        $endDay = isset($event['endDate']) ? $this->calendarDay($event['endDate']) : $startDay;
        $endUnknown = ! isset($event['endTime']) || $event['endTime'] === '';
        $end = $endUnknown ? $endDay : $this->timestamp($endDay, $event['endTime']);
        if ((! $endUnknown && new DateTimeImmutable($end) <= new DateTimeImmutable($start)) || ($endUnknown && $endDay < $startDay)) {
            throw new InvalidArgumentException('The published finish is not after the start; no date was advanced.');
        }
        $image = null;
        foreach (is_array($event['photos'] ?? null) ? $event['photos'] : [] as $photo) {
            $candidate = is_array($photo) ? ($photo['url'] ?? null) : null;
            if (is_string($candidate) && EventArtwork::isSpecific($candidate)) {
                $image = $candidate;
                break;
            }
        }
        if ($image === null) {
            throw new InvalidArgumentException('No specific published event artwork is available.');
        }
        $url = 'https://www.veetickets.com/events/'.$suffix;

        return [
            'id' => $event['_id'], 'source_url' => $url, 'title' => $title,
            'summary' => mb_substr($this->plain($event['description'] ?? ''), 0, 500) ?: null,
            'start_date' => $start, 'end_date' => $end, 'timezone' => 'Africa/Accra',
            'time_to_be_confirmed' => false, 'end_time_to_be_confirmed' => $endUnknown,
            'location_type' => 'venue', 'venue_name' => $event['venueName'] ?? $address, 'venue_address' => $address,
            // The platform also publishes zero/default city coordinates; no precise venue pin is inferred.
            'country_code' => 'GH', 'city' => 'Accra', 'region' => 'Greater Accra',
            'external_ticket_url' => $url, 'artwork_url' => $image, 'event_status' => 'scheduled',
        ];
    }

    private function calendarDay(mixed $value): string
    {
        if (! is_string($value) || ! preg_match('/^(\d{4}-\d{2}-\d{2})T00:00:00(?:\.000)?Z$/D', $value, $match)) {
            throw new InvalidArgumentException('An explicit published calendar date is required.');
        }
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $match[1]);
        if (! $date || $date->format('Y-m-d') !== $match[1]) {
            throw new InvalidArgumentException('The published calendar date is invalid.');
        }

        return $match[1];
    }

    private function timestamp(string $day, mixed $time): string
    {
        if (! is_string($time) || ! preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/D', $time)) {
            throw new InvalidArgumentException('An exact published local clock time is required.');
        }

        return (new DateTimeImmutable($day.' '.$time, new DateTimeZone('Africa/Accra')))->format('Y-m-d\TH:i:sP');
    }

    private function plain(mixed $value): string
    {
        if (! is_string($value)) {
            throw new InvalidArgumentException('Public announcement text must be a string.');
        }

        return trim(preg_replace('/\s+/u', ' ', strip_tags(html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8'))) ?? '');
    }
}
