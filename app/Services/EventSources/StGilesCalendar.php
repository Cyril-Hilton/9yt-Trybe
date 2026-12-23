<?php

namespace App\Services\EventSources;

use DateTimeImmutable;
use DateTimeZone;
use DOMDocument;
use DOMElement;
use DOMXPath;
use RuntimeException;

/** Concerts from the cathedral's own dated Squarespace venue calendar. */
final class StGilesCalendar
{
    public const URL = 'https://www.stgilescathedral.org.uk/events/';

    private const ART_PREFIX = 'https://images.squarespace-cdn.com/content/v1/627bb98b7503e23c3b14b190/';

    private array $issues = [];

    public function reviewIssues(): array { return $this->issues; }

    public function parse(string $body, string $url, array $defaults): array
    {
        if ($url !== self::URL || ($defaults['allowed_hosts'] ?? null) !== ['www.stgilescathedral.org.uk']
            || ($defaults['timezone'] ?? $defaults['default_timezone'] ?? null) !== 'Europe/London'
            || ($defaults['country_code'] ?? $defaults['default_country_code'] ?? null) !== 'GB'
            || ($defaults['verified_venue_identity']['name'] ?? null) !== 'St Giles Cathedral') {
            throw new RuntimeException('The vetted St Giles calendar identity changed.');
        }
        $this->issues = [];
        $previous = libxml_use_internal_errors(true);
        try {
            $dom = new DOMDocument;
            if (! $dom->loadHTML('<?xml encoding="UTF-8">'.$body, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
                throw new RuntimeException('The official calendar HTML is unreadable.');
            }
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
        $xpath = new DOMXPath($dom);
        $heading = trim((string) $xpath->evaluate('string(//h2[contains(translate(normalize-space(.), "ABCDEFGHIJKLMNOPQRSTUVWXYZ", "abcdefghijklmnopqrstuvwxyz"), "events in st giles")][1])'));
        if (! preg_match('/events in st giles.? cathedral/iu', $heading)
            || ! str_contains($body, 'EH1 1RE')) {
            throw new RuntimeException('The publisher no longer identifies this venue calendar and address.');
        }
        $articles = $xpath->query('//article[contains(concat(" ", normalize-space(@class), " "), " eventlist-event ")]');
        if (! $articles || $articles->length < 2 || $articles->length > 500) {
            throw new RuntimeException('The official calendar event list changed shape.');
        }
        $zone = new DateTimeZone('Europe/London');
        $rows = [];
        foreach ($articles as $article) {
            if (! $article instanceof DOMElement || ! str_contains(' '.$article->getAttribute('class').' ', ' eventlist-event--upcoming ')) continue;
            $titleNode = $xpath->query('.//h1[contains(concat(" ", normalize-space(@class), " "), " eventlist-title ")]/a[1]', $article)->item(0);
            $title = trim(preg_replace('/\s+/u', ' ', $titleNode?->textContent ?? ''));
            if (! preg_match('/concert|recital|candlelight|carols|chamber music|piano series|orchestra|symphony|opera|jazz/iu', $title)
                || preg_match('/service|worship|prayer|decoration|meeting|tour/iu', $title)) continue;
            $path = $titleNode instanceof DOMElement ? $titleNode->getAttribute('href') : '';
            $dateNode = $xpath->query('.//time[contains(concat(" ", normalize-space(@class), " "), " event-date ")][1]', $article)->item(0);
            $startNode = $xpath->query('.//time[contains(concat(" ", normalize-space(@class), " "), " event-time-localized-start ")][1]', $article)->item(0);
            $endNode = $xpath->query('.//time[contains(concat(" ", normalize-space(@class), " "), " event-time-localized-end ")][1]', $article)->item(0);
            $date = $dateNode instanceof DOMElement ? $dateNode->getAttribute('datetime') : '';
            $startTime = trim($startNode?->textContent ?? '');
            $endTime = trim($endNode?->textContent ?? '');
            $artNode = $xpath->query('.//a[contains(concat(" ", normalize-space(@class), " "), " eventlist-column-thumbnail ")]/img[1]', $article)->item(0);
            $art = $artNode instanceof DOMElement ? $artNode->getAttribute('data-src') : '';
            if ($art === '' && $artNode instanceof DOMElement) $art = $artNode->getAttribute('src');
            if ($title === '' || mb_strlen($title) > 190
                || ! preg_match('~^/events/[a-z0-9-]+/?$~D', $path)
                || ! preg_match('/^20\d\d-[01]\d-[0-3]\d$/D', $date)
                || ! preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/D', $startTime)
                || ($endTime !== '' && ! preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/D', $endTime))
                || ! str_starts_with($art, self::ART_PREFIX) || ! EventArtwork::isSpecific($art)
                || preg_match('/[\s<>"\']/', $art)) {
                $this->issue('A concert card needs its date, time, official detail link or specific artwork reviewed.');
                continue;
            }
            $start = DateTimeImmutable::createFromFormat('!Y-m-d H:i', $date.' '.$startTime, $zone);
            $end = $endTime === '' ? null : DateTimeImmutable::createFromFormat('!Y-m-d H:i', $date.' '.$endTime, $zone);
            if (! $start || $start->format('Y-m-d H:i') !== $date.' '.$startTime
                || ($end !== null && ($end->format('Y-m-d H:i') !== $date.' '.$endTime || $end <= $start))) {
                $this->issue('A concert card has an invalid venue-local time.');
                continue;
            }
            if ($start->getTimestamp() <= time() || $start->getTimestamp() > time() + 1095 * 86400) continue;
            $id = 'stgiles-'.hash('sha256', $path.'|'.$start->format(DATE_ATOM));
            if (isset($rows[$id])) {
                $this->issue('The venue calendar repeats a dated concert identity.');
                continue;
            }
            $rows[$id] = [
                'id' => $id, 'source_url' => 'https://www.stgilescathedral.org.uk'.$path,
                'title' => $title, 'start_date' => $start->format(DATE_ATOM),
                'end_date' => $date, 'end_time_to_be_confirmed' => true,
                'timezone' => 'Europe/London', 'location_type' => 'venue',
                'venue_name' => 'St Giles Cathedral',
                'venue_address' => 'High Street, Edinburgh EH1 1RE, United Kingdom',
                'city' => 'Edinburgh', 'country_code' => 'GB',
                'external_ticket_url' => null, 'artwork_url' => $art,
            ];
        }
        if ($rows === []) throw new RuntimeException('No complete upcoming concerts remain on the official St Giles calendar.');

        return array_values($rows);
    }

    private function issue(string $reason): void
    {
        if (count($this->issues) < 20) $this->issues[] = $reason;
    }
}
