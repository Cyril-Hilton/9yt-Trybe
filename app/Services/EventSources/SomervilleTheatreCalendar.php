<?php

namespace App\Services\EventSources;

use DateTimeImmutable;
use DateTimeZone;
use DOMDocument;
use DOMXPath;
use RuntimeException;

/** Exact, dated cards on the official Somerville Theatre repertoire calendar. */
final class SomervilleTheatreCalendar
{
    public const URL = 'https://www.somervilletheatre.com/calendar/';

    private array $issues = [];

    public function reviewIssues(): array { return $this->issues; }

    public function parse(string $body, string $url, array $defaults): array
    {
        $this->issues = [];
        if ($url !== self::URL || ($defaults['allowed_hosts'] ?? null) !== ['www.somervilletheatre.com']
            || ($defaults['timezone'] ?? null) !== 'America/New_York'
            || ($defaults['country_code'] ?? null) !== 'US'
            || strlen($body) > EventSourceFetcher::MAX_BYTES) {
            throw new RuntimeException('The official Somerville calendar scope changed.');
        }
        $previous = libxml_use_internal_errors(true);
        try {
            $dom = new DOMDocument;
            if (! $dom->loadHTML('<?xml encoding="UTF-8">'.$body, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
                throw new RuntimeException('The official Somerville calendar is unreadable.');
            }
            $xpath = new DOMXPath($dom);
            $cards = $xpath->query('//*[contains(concat(" ", normalize-space(@class), " "), " wp_theatre_event ")]');
            if ($cards->length === 0 || $cards->length > 120) {
                throw new RuntimeException('The official Somerville calendar card count changed.');
            }
            $rows = [];
            foreach ($cards as $card) {
                try {
                    $production = trim((string) $xpath->query('.//figure/a/@href', $card)->item(0)?->nodeValue);
                    if (! preg_match('~^https://www\.somervilletheatre\.com/production/[a-z0-9][a-z0-9-]{0,150}/$~D', $production)) {
                        throw new RuntimeException('The show detail is not on the official venue site.');
                    }
                    $title = self::text($xpath->query('.//*[contains(concat(" ", normalize-space(@class), " "), " wp_theatre_event_title ")]', $card)->item(0)?->textContent);
                    $date = self::text($xpath->query('.//*[contains(concat(" ", normalize-space(@class), " "), " wp_theatre_event_startdate ")]', $card)->item(0)?->textContent);
                    $time = self::text($xpath->query('.//*[contains(concat(" ", normalize-space(@class), " "), " wp_theatre_event_starttime ")]', $card)->item(0)?->textContent);
                    $room = self::text($xpath->query('.//*[contains(concat(" ", normalize-space(@class), " "), " wp_theatre_event_venue ")]', $card)->item(0)?->textContent);
                    if ($title === '' || mb_strlen($title) > 191 || $date === '' || $time === ''
                        || ($room !== '' && VerifiedVenueIdentity::name($room) !== 'somervilletheatre')) {
                        throw new RuntimeException('A show card has incomplete or offsite venue facts.');
                    }
                    $start = $this->time($date, $time);
                    if ($start->getTimestamp() <= time() || $start->getTimestamp() > time() + 1095 * 86400) {
                        continue;
                    }
                    $art = trim((string) $xpath->query('.//figure/a/img/@data-src', $card)->item(0)?->nodeValue);
                    if (! preg_match('~^https://www\.somervilletheatre\.com/wp-content/uploads/[12][0-9]{3}/[01][0-9]/[^?#]{1,240}\.(?:jpe?g|png|webp)$~iD', $art)
                        || ! EventArtwork::isSpecific($art)) {
                        throw new RuntimeException('A show card has no specific official poster.');
                    }
                    $id = 'somerville-'.hash('sha256', $production.'|'.$start->format('Y-m-d H:i:sP'));
                    $rows[$id] = [
                        'id' => $id, 'source_url' => $production, 'title' => $title,
                        'start_date' => $start->format('Y-m-d\TH:i:sP'),
                        'end_date' => $start->format('Y-m-d'), 'end_time_to_be_confirmed' => true,
                        'timezone' => 'America/New_York', 'location_type' => 'venue',
                        'venue_name' => 'Somerville Theatre', 'venue_address' => '55 Davis Square, Somerville, MA 02144',
                        'venue_latitude' => 42.39676286, 'venue_longitude' => -71.12287903,
                        'city' => 'Somerville', 'region' => 'Massachusetts', 'country_code' => 'US',
                        'external_ticket_url' => $production, 'artwork_url' => $art,
                    ];
                } catch (RuntimeException $exception) {
                    if (count($this->issues) < 20) {
                        $this->issues[] = $exception->getMessage();
                    }
                }
            }
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
        if ($rows === []) {
            throw new RuntimeException('No complete, current Somerville show survived review.');
        }

        return array_values($rows);
    }

    private function time(string $date, string $time): DateTimeImmutable
    {
        if (! preg_match('/^[A-Z][a-z]+ [1-9][0-9]?, [12][0-9]{3}$/D', $date)
            || ! preg_match('/^(?:[1-9]|1[0-2]):[0-5][0-9] (?:am|pm)$/iD', $time)) {
            throw new RuntimeException('The official show date or time is incomplete.');
        }
        $zone = new DateTimeZone('America/New_York');
        $parsed = DateTimeImmutable::createFromFormat('!F j, Y g:i a', $date.' '.strtolower($time), $zone);
        if (! $parsed || $parsed->format('F j, Y g:i a') !== $date.' '.strtolower($time)) {
            throw new RuntimeException('The official show date or time is invalid.');
        }
        $wall = $parsed->format('Y-m-d H:i:s');
        $nominal = (new DateTimeImmutable($wall, new DateTimeZone('UTC')))->getTimestamp();
        $possible = [];
        foreach (array_unique(array_column($zone->getTransitions($nominal - 172800, $nominal + 172800), 'offset')) as $offset) {
            $candidate = (new DateTimeImmutable('@'.($nominal - $offset)))->setTimezone($zone);
            if ($candidate->format('Y-m-d H:i:s') === $wall) {
                $possible[$candidate->getTimestamp()] = true;
            }
        }
        if (count($possible) !== 1) {
            throw new RuntimeException('The show time is ambiguous at a daylight-saving transition.');
        }

        return $parsed;
    }

    private static function text(?string $value): string
    {
        return trim(preg_replace('/\s+/u', ' ', html_entity_decode((string) $value, ENT_QUOTES | ENT_HTML5, 'UTF-8')) ?? '');
    }
}
