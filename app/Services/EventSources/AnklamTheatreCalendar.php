<?php

namespace App\Services\EventSources;

use DateTimeImmutable;
use DateTimeZone;
use RuntimeException;

/** Venue-bound events from the theatre publisher's first-party Next.js calendar. */
final class AnklamTheatreCalendar
{
    public const URL = 'https://vorpommersche-landesbuehne.de/theater-anklam';

    private array $issues = [];

    public function reviewIssues(): array
    {
        return $this->issues;
    }

    public function parse(string $body, string $url, array $defaults): array
    {
        $this->issues = [];
        if ($url !== self::URL || ($defaults['timezone'] ?? null) !== 'Europe/Berlin'
            || ($defaults['country_code'] ?? null) !== 'DE'
            || ($defaults['city'] ?? null) !== 'Anklam'
            || ($defaults['venue_name'] ?? null) !== 'Theater Anklam') {
            throw new RuntimeException('Anklam calendar requires its reviewed origin, venue and timezone.');
        }

        $calendar = null;
        $marker = 'self.__next_f.push(';
        $offset = 0;
        $chunkCount = 0;
        while (($at = strpos($body, $marker, $offset)) !== false) {
            if (++$chunkCount > 10) {
                throw new RuntimeException('The official Anklam page has too many data chunks.');
            }
            $at += strlen($marker);
            $end = strpos($body, ')</script>', $at);
            if ($end === false) {
                throw new RuntimeException('The official Anklam page has an incomplete data chunk.');
            }
            $raw = substr($body, $at, $end - $at);
            $offset = $end + 1;
            $payload = json_decode($raw, true);
            $chunk = is_array($payload) ? ($payload[1] ?? null) : null;
            if (! is_string($chunk)) {
                continue;
            }
            $dataMarker = '"termine":[';
            $at = strpos($chunk, $dataMarker);
            if ($at === false) {
                continue;
            }
            if ($calendar !== null) {
                throw new RuntimeException('The official Anklam page has ambiguous event arrays.');
            }
            $calendar = $this->jsonArrayAt($chunk, $at + strlen($dataMarker) - 1);
        }
        if (! is_array($calendar) || ! array_is_list($calendar) || count($calendar) < 1 || count($calendar) > 100) {
            throw new RuntimeException('The official Anklam page has no bounded programme.');
        }

        $zone = new DateTimeZone('Europe/Berlin');
        $today = new DateTimeImmutable('today', $zone);
        $artByProduction = [];
        foreach ($calendar as $item) {
            $production = is_array($item['produktion'] ?? null) ? $item['produktion'] : [];
            $productionId = (string) ($production['id'] ?? '');
            $image = $production['featured_image'] ?? null;
            $imageUrl = is_array($image) ? ($image['filename'] ?? null) : null;
            if ($productionId !== '' && is_string($imageUrl) && $this->validArtwork($imageUrl)) {
                $artByProduction[$productionId] = $imageUrl;
            }
        }

        $events = [];
        $seen = [];
        foreach ($calendar as $item) {
            if (! is_array($item)) {
                $this->issues[] = 'A calendar item is not structured data.';
                continue;
            }
            // This publisher lists several stages. Never assign another stage to Anklam.
            if (($item['veranstaltungsRaum'] ?? null) !== 'Theater Anklam'
                || ($item['veranstaltungsOrt'] ?? null) !== 'Anklam') {
                $this->issues[] = 'A publisher event belongs to another room or town.';
                continue;
            }
            if (($item['istAbsage'] ?? null) === true) {
                $this->issues[] = 'A Theater Anklam performance is explicitly cancelled.';
                continue;
            }
            $id = (string) ($item['id'] ?? '');
            $title = trim((string) ($item['titel'] ?? ''));
            $production = is_array($item['produktion'] ?? null) ? $item['produktion'] : [];
            $productionId = (string) ($production['id'] ?? '');
            $ticket = (string) ($item['ticketUrl'] ?? '');
            $start = $this->localDate($item['beginnLocal'] ?? null, $zone);
            $end = $this->localDate($item['endeLocal'] ?? null, $zone);
            $artwork = $artByProduction[$productionId] ?? null;
            if (! preg_match('/^[a-f0-9-]{36}$/iD', $id) || $title === '' || mb_strlen($title) > 191
                || VerifiedVenueIdentity::name($title) !== VerifiedVenueIdentity::name((string) ($production['titel'] ?? ''))
                || $productionId === '' || ! $start || ! $end || $end <= $start || $start < $today
                || ($item['istAbsage'] ?? null) !== false || ! $this->validTicket($ticket)
                || ! is_string($artwork) || isset($seen[$id])) {
                $this->issues[] = 'A Theater Anklam event lacks a complete date, identity, official ticket or event artwork.';
                continue;
            }
            $seen[$id] = true;
            $events[] = [
                'id' => 'anklam-'.$id,
                'source_url' => self::URL,
                'title' => $title,
                'start_date' => $start->format(DATE_ATOM),
                'end_date' => $end->format(DATE_ATOM),
                'timezone' => 'Europe/Berlin',
                'location_type' => 'venue',
                'venue_name' => 'Theater Anklam',
                'venue_address' => 'Leipziger Allee 34, 17389 Anklam',
                'city' => 'Anklam',
                'country_code' => 'DE',
                'event_status' => 'scheduled',
                'artwork_url' => $artwork,
                'external_ticket_url' => $ticket,
            ];
        }
        if ($events === []) {
            throw new RuntimeException('No complete, future Theater Anklam event survived the official calendar.');
        }

        return $events;
    }

    private function jsonArrayAt(string $text, int $at): ?array
    {
        if (($text[$at] ?? null) !== '[') {
            return null;
        }
        $depth = 0;
        $quoted = false;
        $escaped = false;
        for ($i = $at, $length = strlen($text); $i < $length; $i++) {
            $character = $text[$i];
            if ($quoted) {
                if ($escaped) {
                    $escaped = false;
                } elseif ($character === '\\') {
                    $escaped = true;
                } elseif ($character === '"') {
                    $quoted = false;
                }
                continue;
            }
            if ($character === '"') {
                $quoted = true;
            } elseif ($character === '[') {
                $depth++;
            } elseif ($character === ']' && --$depth === 0) {
                $array = json_decode(substr($text, $at, $i - $at + 1), true);

                return is_array($array) ? $array : null;
            }
        }

        return null;
    }

    private function localDate(mixed $value, DateTimeZone $zone): ?DateTimeImmutable
    {
        if (! is_string($value) || ! preg_match('/^20\d{2}-\d{2}-\d{2} [0-2]\d:[0-5]\d$/D', $value)) {
            return null;
        }
        $date = DateTimeImmutable::createFromFormat('!Y-m-d H:i', $value, $zone);

        return $date && $date->format('Y-m-d H:i') === $value ? $date : null;
    }

    private function validTicket(string $url): bool
    {
        return (bool) preg_match('~^https://shop\.vorpommersche-landesbuehne\.de/webshop/webticket/(?:selectseat|shop)\?(?:eventId|event)=[0-9]+(?:&el=true)?$~D', $url);
    }

    private function validArtwork(string $url): bool
    {
        return (bool) preg_match('~^https://a\.storyblok\.com/f/288080539997153/[0-9]+x[0-9]+/[a-f0-9]+/[a-zA-Z0-9_.%-]+\.(?:jpg|jpeg|png|webp)$~D', $url);
    }
}
