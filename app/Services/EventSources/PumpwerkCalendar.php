<?php

namespace App\Services\EventSources;

use DateTimeImmutable;
use DateTimeZone;
use DOMDocument;
use DOMElement;
use DOMXPath;
use RuntimeException;

/** Official destination.one show cards bound to Kulturzentrum Pumpwerk. */
final class PumpwerkCalendar
{
    public const HOST = 'www.pumpwerk.de';

    private array $issues = [];

    public function reviewIssues(): array
    {
        return $this->issues;
    }

    public function parse(string $body, string $url, array $defaults): array
    {
        $this->issues = [];
        if (! in_array($url, ['https://www.pumpwerk.de/', 'https://www.pumpwerk.de/programm/soziokultur', 'https://www.pumpwerk.de/programm/kleinkunst'], true)
            || ($defaults['timezone'] ?? null) !== 'Europe/Berlin'
            || ($defaults['country_code'] ?? null) !== 'DE'
            || ($defaults['city'] ?? null) !== 'Wilhelmshaven'
            || ($defaults['venue_name'] ?? null) !== 'Kulturzentrum Pumpwerk') {
            throw new RuntimeException('Pumpwerk calendar requires its reviewed origin, venue and timezone.');
        }
        $previous = libxml_use_internal_errors(true);
        try {
            $dom = new DOMDocument;
            if (! $dom->loadHTML('<?xml encoding="UTF-8"?>'.$body, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
                throw new RuntimeException('The official Pumpwerk calendar is invalid HTML.');
            }
            $xpath = new DOMXPath($dom);
            $cards = $xpath->query('//div[@data-type="Event" and starts-with(@data-globalid, "e_") and contains(concat(" ", normalize-space(@class), " "), " teaser-card ")]');
            if ($cards === false || $cards->length < 1 || $cards->length > 100) {
                throw new RuntimeException('The official Pumpwerk page has no bounded event cards.');
            }
            $events = [];
            $seen = [];
            foreach ($cards as $card) {
                if (! $card instanceof DOMElement) {
                    continue;
                }
                $row = $this->card($xpath, $card);
                if ($row === null) {
                    $this->issues[] = 'A Pumpwerk card lacks a future date, venue match, official detail or specific artwork.';
                    continue;
                }
                if (isset($seen[$row['id']])) {
                    continue;
                }
                $seen[$row['id']] = true;
                $events[] = $row;
            }
            if ($events === []) {
                throw new RuntimeException('No complete, future Pumpwerk event survived the official page.');
            }

            return $events;
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    private function card(DOMXPath $xpath, DOMElement $card): ?array
    {
        $globalId = $card->getAttribute('data-globalid');
        if (! preg_match('/^e_[0-9]{1,15}$/D', $globalId)) {
            return null;
        }
        $title = $this->oneText($xpath, './/*[contains(concat(" ", normalize-space(@class), " "), " teaser-card__header ")]', $card);
        $dateText = $this->oneText($xpath, './/*[contains(concat(" ", normalize-space(@class), " "), " teaser-card__subheader ")]', $card);
        $location = $this->oneText($xpath, './/*[@data-name="location"]//*[contains(concat(" ", normalize-space(@class), " "), " teaser-line__text ")]', $card);
        $clock = $this->oneText($xpath, './/*[contains(concat(" ", normalize-space(@class), " "), " teaser-line__item ")][.//*[contains(concat(" ", normalize-space(@class), " "), " visually-hidden ") and contains(normalize-space(.), "Uhrzeit")]]//*[contains(concat(" ", normalize-space(@class), " "), " teaser-line__text ")]', $card);
        if (! is_string($title) || $title === '' || mb_strlen($title) > 191
            || ! is_string($dateText) || ! preg_match('/^([0-3][0-9])\.([01][0-9])\.(20[0-9]{2})(?:\s*-\s*[0-3][0-9]\.[01][0-9]\.20[0-9]{2})?$/D', $dateText, $date)
            || $location !== 'Kulturzentrum Pumpwerk, Banter Deich 1a, 26382 Wilhelmshaven'
            || ! is_string($clock) || ! preg_match('/^(?:[01][0-9]|2[0-3]):[0-5][0-9]$/D', $clock)) {
            return null;
        }
        $zone = new DateTimeZone('Europe/Berlin');
        $wall = $date[3].'-'.$date[2].'-'.$date[1].' '.$clock;
        $start = DateTimeImmutable::createFromFormat('!Y-m-d H:i', $wall, $zone);
        if (! $start || $start->format('Y-m-d H:i') !== $wall
            || $start < new DateTimeImmutable('today', $zone)) {
            return null;
        }
        $link = $xpath->query('.//a[contains(concat(" ", normalize-space(@class), " "), " teaser-card__link ")][@href]', $card)?->item(0);
        $detail = $link instanceof DOMElement ? html_entity_decode(trim($link->getAttribute('href')), ENT_QUOTES | ENT_HTML5, 'UTF-8') : null;
        if (! is_string($detail) || ! preg_match('~^https://www\.pumpwerk\.de/event/[a-z0-9-]+/?$~D', $detail)) {
            return null;
        }
        $source = $xpath->query('.//picture/source[@srcset]', $card)?->item(0);
        $artwork = $source instanceof DOMElement ? html_entity_decode(trim($source->getAttribute('srcset')), ENT_QUOTES | ENT_HTML5, 'UTF-8') : null;
        if (! is_string($artwork) || ! str_starts_with($artwork, '//img.destination.one/remote/.webp?')) {
            return null;
        }
        $artwork = 'https:'.$artwork;
        $query = parse_url($artwork, PHP_URL_QUERY);
        parse_str(is_string($query) ? $query : '', $parameters);
        if (! is_string($parameters['url'] ?? null)
            || ! preg_match('~^https://dam\.destination\.one/[0-9]{1,12}/[a-f0-9]{32,80}/[a-zA-Z0-9_.%-]+\.(?:jpg|jpeg|png|webp)$~D', $parameters['url'])) {
            return null;
        }

        return [
            'id' => 'pumpwerk-'.$globalId.'-'.$start->format('YmdHi'),
            'source_url' => $detail,
            'title' => $title,
            'start_date' => $start->format(DATE_ATOM),
            'end_date' => $start->format('Y-m-d'),
            'end_time_to_be_confirmed' => true,
            'timezone' => 'Europe/Berlin',
            'location_type' => 'venue',
            'venue_name' => 'Kulturzentrum Pumpwerk',
            'venue_address' => 'Banter Deich 1a, 26382 Wilhelmshaven',
            'city' => 'Wilhelmshaven',
            'country_code' => 'DE',
            'event_status' => 'scheduled',
            'artwork_url' => $artwork,
            'external_ticket_url' => $detail,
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
