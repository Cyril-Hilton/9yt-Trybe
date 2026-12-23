<?php

namespace App\Services\EventSources;

use Carbon\CarbonImmutable;
use DateTimeZone;
use InvalidArgumentException;
use RuntimeException;

/** The White Rock's first-party public whatson calendar, not a third-party listing. */
class WhiteRockPublicCalendar
{
    public const INDEX = 'https://whiterocktheatre.org.uk/wp-json/pgh-whatson/events';
    public const PORTSMOUTH_INDEX = 'https://portsmouthguildhall.org.uk/wp-json/pgh-whatson/events';

    private array $issues = [];

    public function endpoint(array $source): string
    {
        $profile = $this->profile($source['url'] ?? null);
        if (($source['default_timezone'] ?? null) !== 'Europe/London'
            || ($source['default_country_code'] ?? null) !== 'GB') {
            throw new InvalidArgumentException('Guildhall Trust calendar requires its reviewed official source.');
        }

        return $profile['index'].'/'.CarbonImmutable::now('Europe/London')->format('Ymd').'/none/none';
    }

    public function reviewIssues(): array
    {
        return $this->issues;
    }

    public function parse(string $body, string $sourceUrl, array $source): array
    {
        $profile = $this->profile($sourceUrl);
        if (($source['timezone'] ?? null) !== 'Europe/London'
            || ($source['country_code'] ?? null) !== 'GB') {
            throw new InvalidArgumentException('Guildhall Trust parse requires its reviewed official source context.');
        }
        $this->issues = [];
        $days = json_decode($body, true, 24, JSON_THROW_ON_ERROR);
        if (! is_array($days) || ! array_is_list($days) || count($days) > 1100) {
            throw new RuntimeException('White Rock returned an unsupported calendar.');
        }
        $rows = [];
        $seen = [];
        foreach ($days as $day) {
            $date = $day['date'] ?? null;
            if (! is_string($date) && ! is_int($date)) {
                $this->issues[] = 'Calendar day lacks a dated identity.';
                continue;
            }
            $date = (string) $date;
            $calendarDate = CarbonImmutable::createFromFormat('!Ymd', $date, 'Europe/London');
            if (! preg_match('/^\d{8}$/D', $date) || ! $calendarDate || $calendarDate->format('Ymd') !== $date) {
                $this->issues[] = 'Calendar day has an invalid date.';
                continue;
            }
            foreach (['top-tier', 'community'] as $section) {
                $events = $day[$section] ?? [];
                if (! is_array($events) || ! array_is_list($events) || count($events) > 100) {
                    $this->issues[] = 'Calendar day has an invalid event list.';
                    continue;
                }
                foreach ($events as $event) {
                    if (! is_array($event)) {
                        $this->issues[] = 'Calendar entry is not an event object.';
                        continue;
                    }
                    $row = $this->event($event, $date, $profile);
                    if ($row === null) {
                        $this->issues[] = 'Calendar entry lacks verified venue, date, time, title or official identity.';
                        continue;
                    }
                    if (isset($seen[$row['id']])) {
                        $this->issues[] = 'Duplicate occurrence identity was held.';
                        continue;
                    }
                    $seen[$row['id']] = true;
                    $rows[] = $row;
                }
            }
        }
        if ($rows === []) {
            throw new RuntimeException('White Rock has no verified dated event in its official feed.');
        }

        return $rows;
    }

    private function event(array $event, string $day, array $profile): ?array
    {
        $pid = $event['pid'] ?? null;
        $date = $event['event_date'] ?? null;
        $doors = $event['doors'] ?? null;
        $slug = $event['slug'] ?? null;
        $title = html_entity_decode(strip_tags((string) ($event['title'] ?? '')), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $title = trim(preg_replace('/\s+/u', ' ', $title) ?? '');
        $rooms = $event['event_venue'] ?? null;
        if (! is_int($pid) || $pid < 1 || (string) $date !== $day
            || ! is_string($doors) || ! preg_match('/^(?:[01]\d|2[0-3])[0-5]\d$/D', $doors)
            || ! is_string($slug) || ! preg_match('/^[a-z0-9](?:[a-z0-9-]{0,98}[a-z0-9])?$/D', $slug)
            || $title === '' || mb_strlen($title) > 191
            || ! is_array($rooms) || $rooms === [] || count($rooms) > 4) {
            return null;
        }
        foreach ($rooms as $room) {
            if (! is_array($room) || ! in_array($room['slug'] ?? null, $profile['rooms'], true)) {
                return null;
            }
        }
        $clock = $day.' '.substr($doors, 0, 2).':'.substr($doors, 2);
        $start = CarbonImmutable::createFromFormat('!Ymd H:i', $clock, new DateTimeZone('Europe/London'));
        if (! $start || $start->format('Ymd H:i') !== $clock) {
            return null;
        }
        $image = $event['main_image'] ?? null;
        $artwork = is_string($image) && preg_match('~^/wp-content/uploads/\d{4}/\d{2}/[a-zA-Z0-9._%/-]+\.(?:jpe?g|png|webp)$~D', $image)
            ? 'https://'.$profile['page_host'].$image : null;
        $ticket = $event['all_ticket_link'] ?? null;
        $ticket = is_string($ticket) && preg_match('~^https://[a-z0-9.-]+/webshop/webticket/shop\?event=\d+$~D', $ticket)
            && in_array(parse_url($ticket, PHP_URL_HOST), $profile['ticket_hosts'], true)
            ? $ticket : null;

        return [
            'id' => $profile['id_prefix'].'-'.$pid.'-'.$day,
            'source_url' => 'https://'.$profile['page_host'].'/whats-on/event/'.$slug.'/',
            'title' => $title,
            'start_date' => $start->toIso8601String(),
            'end_date' => $start->toDateString(),
            'end_time_to_be_confirmed' => true,
            'timezone' => 'Europe/London',
            'location_type' => 'venue',
            'venue_name' => $profile['venue'],
            'venue_address' => $profile['address'],
            'city' => $profile['city'],
            'country_code' => 'GB',
            'event_status' => ($event['cancelled_status'] ?? false) === true ? 'cancelled' : 'scheduled',
            'artwork_url' => $artwork,
            'external_ticket_url' => $ticket,
        ];
    }

    private function profile(mixed $index): array
    {
        return match ($index) {
            self::INDEX => [
                'index' => self::INDEX, 'page_host' => 'whiterocktheatre.org.uk',
                'id_prefix' => 'white-rock', 'venue' => 'White Rock Theatre',
                'address' => 'White Rock, Hastings TN34 1JX, United Kingdom', 'city' => 'Hastings',
                'rooms' => ['main-auditorium', 'studio'],
                'ticket_hosts' => ['store.whiterocktheatre.org.uk'],
            ],
            self::PORTSMOUTH_INDEX => [
                'index' => self::PORTSMOUTH_INDEX, 'page_host' => 'www.portsmouthguildhall.org.uk',
                'id_prefix' => 'portsmouth-guildhall', 'venue' => 'Portsmouth Guildhall',
                'address' => 'Guildhall Square, Portsmouth PO1 2AB, United Kingdom', 'city' => 'Portsmouth',
                'rooms' => ['main-auditorium', 'guildhall-studio', 'the-box'],
                'ticket_hosts' => ['tickets.portsmouthguildhall.org.uk', 'studio.portsmouthguildhall.org.uk'],
            ],
            default => throw new InvalidArgumentException('Unknown Guildhall Trust calendar origin.'),
        };
    }
}
