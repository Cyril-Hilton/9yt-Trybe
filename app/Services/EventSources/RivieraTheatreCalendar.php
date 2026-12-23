<?php

namespace App\Services\EventSources;

use DateTimeImmutable;
use DateTimeZone;
use DOMDocument;
use DOMElement;
use DOMXPath;
use RuntimeException;

/** Reviewed first-party Webflow calendar for the Riviera Theatre in North Tonawanda. */
final class RivieraTheatreCalendar
{
    public const URL = 'https://www.rivieratheatre.org/events';

    private array $issues = [];

    public function reviewIssues(): array
    {
        return $this->issues;
    }

    public function parse(string $body, string $url, array $defaults): array
    {
        $this->issues = [];
        if ($url !== self::URL || ($defaults['timezone'] ?? null) !== 'America/New_York'
            || ($defaults['country_code'] ?? null) !== 'US'
            || ($defaults['city'] ?? null) !== 'North Tonawanda'
            || ($defaults['venue_name'] ?? null) !== 'Riviera Theatre') {
            throw new RuntimeException('Riviera calendar requires its reviewed origin, venue and timezone.');
        }
        $previous = libxml_use_internal_errors(true);
        try {
            $dom = new DOMDocument;
            if (! $dom->loadHTML('<?xml encoding="UTF-8">'.$body, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
                throw new RuntimeException('The official Riviera calendar is invalid HTML.');
            }
            $xpath = new DOMXPath($dom);
            $cards = $xpath->query('//div[@data-event-date and contains(concat(" ", normalize-space(@class), " "), " w-dyn-item ")]');
            if ($cards === false || $cards->length < 1 || $cards->length > 100) {
                throw new RuntimeException('The official Riviera calendar has no bounded event cards.');
            }
            $rows = [];
            $seen = [];
            foreach ($cards as $card) {
                if (! $card instanceof DOMElement) {
                    continue;
                }
                $row = $this->card($xpath, $card);
                if ($row === null) {
                    $this->issues[] = 'A Riviera card lacks a valid date, show time, first-party detail link or event-specific artwork.';
                    continue;
                }
                if (isset($seen[$row['id']])) {
                    continue;
                }
                $seen[$row['id']] = true;
                $rows[] = $row;
            }
            if ($rows === []) {
                throw new RuntimeException('No complete, future Riviera event survived the official calendar.');
            }

            return $rows;
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    private function card(DOMXPath $xpath, DOMElement $card): ?array
    {
        $date = trim($card->getAttribute('data-event-date'));
        if (! preg_match('/^[A-Z][a-z]+ (?:[1-9]|[12]\d|3[01]), 20\d{2}$/D', $date)) {
            return null;
        }
        $title = $this->oneText($xpath, './/h3[contains(concat(" ", normalize-space(@class), " "), " heading-style-h3 ")]', $card);
        if ($title === null || mb_strlen($title) > 191 || preg_match('/^(?:cancelled|canceled|postponed)\b/i', $title)) {
            return null;
        }
        $show = null;
        foreach ($xpath->query('.//p[normalize-space(.)="Show:"]', $card) ?: [] as $label) {
            $next = $xpath->query('following-sibling::p[1]', $label);
            if ($next && $next->length === 1 && str_contains(' '.$next->item(0)->getAttribute('class').' ', ' is-time ')) {
                $show = trim(preg_replace('/\s+/u', ' ', $next->item(0)->textContent) ?? '');
                break;
            }
        }
        if ($show === null || ! preg_match('/^(?:[1-9]|1[0-2]):[0-5]\d\s*(?:am|pm)$/iD', $show)) {
            return null;
        }
        $clock = $date.' '.mb_strtolower(preg_replace('/\s+/u', ' ', $show) ?? '');
        $start = DateTimeImmutable::createFromFormat('!F j, Y g:i a', $clock, new DateTimeZone('America/New_York'));
        if (! $start || $start->format('F j, Y g:i a') !== $clock || $start < new DateTimeImmutable('today', new DateTimeZone('America/New_York'))) {
            return null;
        }
        $links = $xpath->query('.//a[@href]', $card);
        $detail = $ticket = null;
        foreach ($links ?: [] as $link) {
            $href = html_entity_decode(trim($link->getAttribute('href')), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            if ($detail === null && preg_match('~^/event/[a-z0-9-]+/?$~D', $href)) {
                $detail = 'https://www.rivieratheatre.org'.$href;
            }
            if ($ticket === null && preg_match('~^https://ci\.ovationtix\.com/35813/production/[0-9]+(?:\?[a-zA-Z0-9=&_-]+)?$~D', $href)) {
                $ticket = $href;
            }
        }
        if ($detail === null) {
            return null;
        }
        $images = $xpath->query('.//img[@src and @alt]', $card);
        $artwork = null;
        foreach ($images ?: [] as $image) {
            $src = trim($image->getAttribute('src'));
            $alt = VerifiedVenueIdentity::name($image->getAttribute('alt'));
            $eventName = VerifiedVenueIdentity::name($title);
            if (preg_match('~^https://cdn\.prod\.website-files\.com/6ace260867720d8933eeb3a1/[a-zA-Z0-9_%-]+\.(?:webp|jpg|jpeg|png)$~D', $src)
                && mb_strlen($eventName) >= 6 && str_contains($alt, $eventName)) {
                $artwork = $src;
                break;
            }
        }
        if ($artwork === null) {
            return null;
        }

        return [
            'id' => 'riviera-'.substr(hash('sha256', $detail.'|'.$start->format('Y-m-d H:i')), 0, 32),
            'source_url' => $detail,
            'title' => $title,
            'start_date' => $start->format(DATE_ATOM),
            'end_date' => $start->format('Y-m-d'),
            'end_time_to_be_confirmed' => true,
            'timezone' => 'America/New_York',
            'location_type' => 'venue',
            'venue_name' => 'Riviera Theatre',
            'venue_address' => '67 Webster Street, North Tonawanda, NY 14120',
            'city' => 'North Tonawanda',
            'country_code' => 'US',
            'event_status' => 'scheduled',
            'artwork_url' => $artwork,
            'external_ticket_url' => $ticket,
        ];
    }

    private function oneText(DOMXPath $xpath, string $query, DOMElement $card): ?string
    {
        $nodes = $xpath->query($query, $card);
        if ($nodes === false || $nodes->length !== 1) {
            return null;
        }

        return trim(preg_replace('/\s+/u', ' ', html_entity_decode($nodes->item(0)->textContent, ENT_QUOTES | ENT_HTML5, 'UTF-8')) ?? '');
    }
}
