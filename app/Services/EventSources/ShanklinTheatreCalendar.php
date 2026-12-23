<?php

namespace App\Services\EventSources;

use DateTimeImmutable;
use DateTimeZone;
use DOMDocument;
use DOMElement;
use DOMXPath;
use RuntimeException;

/** First-party performance cards for the independently corroborated Shanklin Theatre. */
final class ShanklinTheatreCalendar
{
    private array $issues = [];

    public function reviewIssues(): array
    {
        return $this->issues;
    }

    public function parse(string $body, string $url, array $defaults, ?DateTimeImmutable $reference = null): array
    {
        $this->issues = [];
        if ($url !== 'https://shanklintheatre.com/whats-on/'
            || ($defaults['timezone'] ?? null) !== 'Europe/London'
            || ($defaults['country_code'] ?? null) !== 'GB'
            || ($defaults['city'] ?? null) !== 'Shanklin'
            || ($defaults['venue_name'] ?? null) !== 'Shanklin Theatre') {
            throw new RuntimeException('Shanklin calendar needs its reviewed origin, venue and timezone.');
        }
        $previous = libxml_use_internal_errors(true);
        try {
            $dom = new DOMDocument;
            if (! $dom->loadHTML('<?xml encoding="UTF-8"?>'.$body, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
                throw new RuntimeException('The official Shanklin calendar is invalid HTML.');
            }
            $xpath = new DOMXPath($dom);
            $footer = $xpath->query('//footer//*[contains(concat(" ", normalize-space(@class), " "), " ftaddress ")]')?->item(0);
            $footerText = $footer ? preg_replace('/\s+/u', ' ', trim($footer->textContent)) : '';
            if (! is_string($footerText) || ! preg_match('/Shanklin Theatre.{0,350}Prospect Rd.{0,80}Shanklin.{0,80}PO37 6AJ/su', $footerText)) {
                throw new RuntimeException('The official calendar no longer prints the reviewed theatre address.');
            }
            $cards = $xpath->query('//div[contains(concat(" ", normalize-space(@class), " "), " whatson_show ")]');
            if ($cards === false || $cards->length < 2 || $cards->length > 200) {
                throw new RuntimeException('The Shanklin calendar has no bounded repeatable performance cards.');
            }
            $zone = new DateTimeZone('Europe/London');
            $now = ($reference ?? new DateTimeImmutable('now', $zone))->setTimezone($zone);
            $horizon = $now->modify('+'.AnnouncedEventHorizon::days().' days')->setTime(23, 59, 59);
            $events = [];
            foreach ($cards as $card) {
                if (! $card instanceof DOMElement) {
                    continue;
                }
                $row = $this->card($xpath, $card, $zone, $now, $horizon);
                if ($row === null) {
                    $this->issues[] = 'A Shanklin card lacks the exact venue, current performance, official ticket or specific artwork.';
                    continue;
                }
                $events[$row['id']] = $row;
            }
            if ($events === []) {
                throw new RuntimeException('No complete future Shanklin performance survived the official calendar.');
            }

            return array_values($events);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    private function card(DOMXPath $xpath, DOMElement $card, DateTimeZone $zone,
        DateTimeImmutable $now, DateTimeImmutable $horizon): ?array
    {
        $showId = $card->getAttribute('data-showid');
        if ($card->getAttribute('data-venue') !== '89'
            || $card->getAttribute('data-venue-name') !== 'Shanklin Theatre'
            || ! preg_match('/^[0-9]{1,10}$/D', $showId)
            || ! preg_match('/^'.preg_quote($showId, '/').'-[0-9]{1,12}$/D', $card->getAttribute('id'))) {
            return null;
        }
        $titleNode = $xpath->query('.//h3[contains(concat(" ", normalize-space(@class), " "), " card__title ")]', $card)?->item(0);
        $summaryNode = $xpath->query('.//*[contains(concat(" ", normalize-space(@class), " "), " sg-post-excerpt ")]', $card)?->item(0);
        $imageNode = $xpath->query('.//div[contains(concat(" ", normalize-space(@class), " "), " card__img ")]', $card)?->item(0);
        $detailNode = $xpath->query('.//a[contains(concat(" ", normalize-space(@class), " "), " card__read_more_btn ")][@href]', $card)?->item(0);
        $bookNodes = $xpath->query('.//a[@data-alldates and @onclick="bookingModalGenerate(this)"]', $card);
        $title = $titleNode ? trim(preg_replace('/\s+/u', ' ', html_entity_decode($titleNode->textContent, ENT_QUOTES | ENT_HTML5, 'UTF-8')) ?? '') : '';
        $summary = $summaryNode ? trim(preg_replace('/\s+/u', ' ', html_entity_decode($summaryNode->textContent, ENT_QUOTES | ENT_HTML5, 'UTF-8')) ?? '') : '';
        $style = $imageNode instanceof DOMElement ? $imageNode->getAttribute('style') : '';
        $detail = $detailNode instanceof DOMElement ? html_entity_decode($detailNode->getAttribute('href'), ENT_QUOTES | ENT_HTML5, 'UTF-8') : '';
        if ($title === '' || mb_strlen($title) > 191 || mb_strlen($summary) < 20
            || ! preg_match('~^https://shanklintheatre\.com/events/[a-z0-9-]+/?$~D', $detail)
            || ! preg_match('~background:\s*url\((https://shanklintheatre\.com/wp-content/uploads/[0-9]{4}/[0-9]{2}/[a-zA-Z0-9_.%-]+\.(?:jpg|jpeg|png|webp))\)~i', $style, $image)
            || $bookNodes === false || $bookNodes->length !== 1) {
            return null;
        }
        $dates = json_decode(html_entity_decode($bookNodes->item(0)->getAttribute('data-alldates'), ENT_QUOTES | ENT_HTML5, 'UTF-8'), true);
        if (! is_array($dates) || count($dates) !== 1 || ! is_array($dates[0] ?? null)
            || count($dates[0]) !== 1) {
            return null;
        }
        $dateKey = array_key_first($dates[0]);
        $occurrences = $dates[0][$dateKey];
        if (! is_string($dateKey) || ! preg_match('/^20[0-9]{2}-[01][0-9]-[0-3][0-9]$/D', $dateKey)
            || ! is_array($occurrences) || count($occurrences) !== 1 || ! is_array($occurrences[0])) {
            return null;
        }
        $item = $occurrences[0];
        $wall = $item['event_date'] ?? null;
        $ticket = $item['book'] ?? null;
        if (! is_string($wall) || ! preg_match('/^20[0-9]{2}-[01][0-9]-[0-3][0-9] [0-2][0-9]:[0-5][0-9]:[0-5][0-9]$/D', $wall)
            || substr($wall, 0, 10) !== $dateKey || (string) ($item['post_id'] ?? '') !== $showId
            || ! is_string($ticket)
            || ! preg_match('~^https://shanklintheatre\.ticketsolve\.com/shows/[0-9]{1,15}/events/([0-9]{1,15})(?:/seats)?$~D', $ticket, $ticketId)) {
            return null;
        }
        $start = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $wall, $zone);
        if (! $start || $start->format('Y-m-d H:i:s') !== $wall
            || $card->getAttribute('data-dateline') !== $start->format('D jS M Y, g:ia')
            || $start <= $now || $start > $horizon) {
            return null;
        }

        return [
            'id' => 'shanklin-'.$showId.'-'.$ticketId[1],
            'source_url' => $detail,
            'title' => $title,
            'summary' => $summary,
            'start_date' => $start->format(DATE_ATOM),
            'end_date' => $start->format('Y-m-d'),
            'end_time_to_be_confirmed' => true,
            'timezone' => 'Europe/London',
            'location_type' => 'venue',
            'venue_name' => 'Shanklin Theatre',
            'venue_address' => 'Prospect Road, Shanklin, Isle of Wight PO37 6AJ, United Kingdom',
            'city' => 'Shanklin', 'region' => 'Isle of Wight', 'country_code' => 'GB',
            'event_status' => 'scheduled',
            'artwork_url' => $image[1],
            'external_ticket_url' => $ticket,
        ];
    }
}
