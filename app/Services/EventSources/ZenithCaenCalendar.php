<?php

namespace App\Services\EventSources;

use DateTimeImmutable;
use DateTimeZone;
use DOMDocument;
use DOMElement;
use DOMXPath;
use RuntimeException;

/** First-party dated show cards on the reviewed Zénith de Caen venue calendar. */
final class ZenithCaenCalendar
{
    private const URL = 'https://zenith-caen.fr/';

    private const MONTHS = [
        'janvier' => 1, 'février' => 2, 'mars' => 3, 'avril' => 4,
        'mai' => 5, 'juin' => 6, 'juillet' => 7, 'août' => 8,
        'septembre' => 9, 'octobre' => 10, 'novembre' => 11, 'décembre' => 12,
    ];

    private const WEEKDAYS = [
        'lundi' => 1, 'mardi' => 2, 'mercredi' => 3, 'jeudi' => 4,
        'vendredi' => 5, 'samedi' => 6, 'dimanche' => 7,
    ];

    private array $issues = [];

    public function reviewIssues(): array
    {
        return $this->issues;
    }

    public function parse(string $body, string $url, array $defaults, ?DateTimeImmutable $reference = null): array
    {
        $this->issues = [];
        if ($url !== self::URL || ($defaults['timezone'] ?? null) !== 'Europe/Paris'
            || ($defaults['country_code'] ?? null) !== 'FR' || ($defaults['city'] ?? null) !== 'Caen'
            || ($defaults['venue_name'] ?? null) !== 'Zénith de Caen') {
            throw new RuntimeException('Zénith de Caen needs its reviewed origin, venue and timezone.');
        }
        if (strlen($body) > EventSourceFetcher::MAX_BYTES) {
            throw new RuntimeException('The official venue calendar is too large.');
        }
        $previous = libxml_use_internal_errors(true);
        try {
            $dom = new DOMDocument;
            if (! $dom->loadHTML('<?xml encoding="UTF-8"?>'.$body, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
                throw new RuntimeException('The official venue calendar is invalid HTML.');
            }
            $xpath = new DOMXPath($dom);
            $pageTitle = $xpath->query('//head/title')?->item(0)?->textContent ?? '';
            if (! str_contains($pageTitle, 'Zénith de Caen')) {
                throw new RuntimeException('The official venue identity is absent from the calendar.');
            }
            $cards = $xpath->query('//li[contains(concat(" ", normalize-space(@class), " "), " spectacle-item-wrapper ")]');
            if ($cards === false || $cards->length < 2 || $cards->length > 200) {
                throw new RuntimeException('The calendar does not contain a bounded repeatable set of show cards.');
            }
            $zone = new DateTimeZone('Europe/Paris');
            $now = ($reference ?? new DateTimeImmutable('now', $zone))->setTimezone($zone);
            $horizon = $now->modify('+'.AnnouncedEventHorizon::days().' days');
            $rows = [];
            foreach ($cards as $card) {
                if (! $card instanceof DOMElement) {
                    continue;
                }
                $row = $this->card($xpath, $card, $zone, $now, $horizon);
                if ($row === null) {
                    $this->issues[] = 'A Zénith de Caen card lacks one unambiguous future date, its own detail page, or a specific official poster.';
                    continue;
                }
                $rows[$row['id']] = $row;
            }
            if ($rows === []) {
                throw new RuntimeException('No complete future announcement survived the official venue calendar.');
            }

            return array_values($rows);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    private function card(DOMXPath $xpath, DOMElement $card, DateTimeZone $zone,
        DateTimeImmutable $now, DateTimeImmutable $horizon): ?array
    {
        $title = $this->plain($xpath->query('.//div[contains(concat(" ", normalize-space(@class), " "), " spectacle-infos ")]//h4', $card)?->item(0)?->textContent);
        $date = $this->plain($xpath->query('.//div[contains(concat(" ", normalize-space(@class), " "), " spectacle-infos ")]//p[contains(concat(" ", normalize-space(@class), " "), " date ")]//time', $card)?->item(0)?->textContent);
        $image = $xpath->query('.//figure/img[@src]', $card)?->item(0)?->getAttribute('src') ?? '';
        $links = $xpath->query('.//a[@href]', $card);
        $detail = null;
        $hasBooking = false;
        if ($links) {
            foreach ($links as $link) {
                if (str_contains(' '.$link->getAttribute('class').' ', ' billetterie-link ')
                    && str_starts_with($link->getAttribute('href'), 'https://')) {
                    $hasBooking = true;
                }
                if (preg_match('~^https://zenith-caen\.fr/evenements/[a-z0-9-]+/?$~iD', $link->getAttribute('href'))) {
                    $detail = $link->getAttribute('href');
                }
            }
        }
        if ($title === '' || mb_strlen($title) > 191 || $detail === null
            || ! preg_match('~^https://zenith-caen\.fr/app/uploads/20\d{2}/\d{2}/[a-zA-Z0-9_.%-]+\.(?:jpe?g|png|webp)$~iD', $image)
            || ! EventArtwork::isSpecific($image)
            // DOM textContent can concatenate adjacent links and labels without
            // a space; a leading word boundary would miss “reporté” there.
            || preg_match('/(?:annul|report)[ée]{1,2}(?![\p{L}\p{N}])/iu', $title)
            || preg_match('/(?:annul|report)[ée]{1,2}(?![\p{L}\p{N}])/iu', $this->plain($card->textContent))) {
            return null;
        }
        if (! preg_match('/^(lundi|mardi|mercredi|jeudi|vendredi|samedi|dimanche) ([1-9]|[12]\d|3[01]) (janvier|février|mars|avril|mai|juin|juillet|août|septembre|octobre|novembre|décembre) (20\d{2}) à ([1-9]|1\d|2[0-3])h([0-5]\d)?$/iu',
            mb_strtolower($date), $parts)) {
            return null;
        }
        $wall = sprintf('%04d-%02d-%02d %02d:%02d', (int) $parts[4], self::MONTHS[$parts[3]], (int) $parts[2],
            (int) $parts[5], (int) ($parts[6] ?? 0));
        $start = DateTimeImmutable::createFromFormat('!Y-m-d H:i', $wall, $zone);
        // Public shows begin after the Paris DST transition window; holding
        // unusual overnight times also avoids accepting ambiguous wall clocks.
        if (! $start || $start->format('Y-m-d H:i') !== $wall
            || (int) $start->format('N') !== self::WEEKDAYS[$parts[1]]
            || (int) $start->format('G') < 8 || $start <= $now || $start > $horizon) {
            return null;
        }

        return [
            'id' => 'zenith-caen-'.hash('sha256', $detail.'|'.$start->format('Y-m-d H:i')),
            'source_url' => $detail,
            'title' => $title,
            'start_date' => $start->format(DATE_ATOM),
            'end_date' => $start->format('Y-m-d'),
            'end_time_to_be_confirmed' => true,
            'timezone' => 'Europe/Paris', 'location_type' => 'venue',
            'venue_name' => 'Zénith de Caen',
            'venue_address' => '6 Rue Joseph Philippon, 14000 Caen, France',
            'city' => 'Caen', 'region' => 'Normandy', 'country_code' => 'FR',
            'event_status' => 'scheduled', 'artwork_url' => $image,
            // Send booking traffic to the first-party event detail only when
            // that card actually advertises a booking action. The official
            // page then presents its current ticket partner.
            'external_ticket_url' => $hasBooking ? $detail : null,
        ];
    }

    private function plain(?string $text): string
    {
        return trim(preg_replace('/\s+/u', ' ', (string) $text) ?? '');
    }
}
