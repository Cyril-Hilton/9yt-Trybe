<?php

namespace App\Services\EventSources;

use DateTimeImmutable;
use DateTimeZone;
use DOMDocument;
use DOMElement;
use DOMXPath;
use RuntimeException;

/** Exact first-party Movistar Arena Madrid session cards only. */
final class MovistarArenaMadridCalendar
{
    public const URL = 'https://www.movistararena.es/programacion/?venue=arena';

    private const MONTHS = [
        'ENE' => 1, 'FEB' => 2, 'MAR' => 3, 'ABR' => 4,
        'MAY' => 5, 'JUN' => 6, 'JUL' => 7, 'AGO' => 8,
        'SEP' => 9, 'OCT' => 10, 'NOV' => 11, 'DIC' => 12,
    ];

    private array $issues = [];

    private int $excluded = 0;

    public function reviewIssues(): array { return $this->issues; }

    public function reviewedExclusions(): int { return $this->excluded; }

    public function fetch(array $definition, EventSourceFetcher $fetcher): string
    {
        if (($definition['url'] ?? null) !== self::URL
            || ($definition['default_timezone'] ?? null) !== 'Europe/Madrid'
            || ($definition['default_country_code'] ?? null) !== 'ES'
            || ($definition['default_city'] ?? null) !== 'Madrid'
            || ($definition['default_venue_name'] ?? null) !== 'Movistar Arena'
            || ! in_array('www.movistararena.es', $definition['allowed_hosts'] ?? [], true)) {
            throw new RuntimeException('Movistar Arena fetch requires its reviewed official venue definition.');
        }

        return $fetcher->fetch([...$definition, 'format' => 'jsonld']);
    }

    public function parse(string $body, string $url, array $defaults, ?DateTimeImmutable $reference = null): array
    {
        $this->issues = [];
        $this->excluded = 0;
        if ($url !== self::URL || ($defaults['timezone'] ?? null) !== 'Europe/Madrid'
            || ($defaults['country_code'] ?? null) !== 'ES'
            || ($defaults['city'] ?? null) !== 'Madrid'
            || ($defaults['venue_name'] ?? null) !== 'Movistar Arena') {
            throw new RuntimeException('Movistar Arena needs its reviewed URL, venue and timezone.');
        }
        if ($body === '' || strlen($body) > EventSourceFetcher::MAX_BYTES) {
            throw new RuntimeException('The official arena calendar is empty or too large.');
        }
        $previous = libxml_use_internal_errors(true);
        try {
            $dom = new DOMDocument;
            if (! $dom->loadHTML('<?xml encoding="UTF-8"?>'.$body, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
                throw new RuntimeException('The official arena calendar is invalid HTML.');
            }
            $xpath = new DOMXPath($dom);
            $pageTitle = trim((string) $xpath->evaluate('string(//head/title[1])'));
            $siteName = trim((string) $xpath->evaluate('string(//head/meta[@property="og:site_name"]/@content)'));
            if ($pageTitle !== 'Programación de eventos | Movistar Arena' || $siteName !== 'Movistar Arena') {
                throw new RuntimeException('The official arena publisher identity is absent from its programme.');
            }
            $cards = $xpath->query('//div[@id="listado"]//article[contains(concat(" ", normalize-space(@class), " "), " event-card ")]');
            if ($cards === false || $cards->length < 2 || $cards->length > 250) {
                throw new RuntimeException('The official arena has no bounded repeatable event cards.');
            }
            $zone = new DateTimeZone('Europe/Madrid');
            $now = ($reference ?? new DateTimeImmutable('now', $zone))->setTimezone($zone);
            $horizon = $now->modify('+'.AnnouncedEventHorizon::days().' days');
            $rows = [];
            $blocked = [];
            foreach ($cards as $card) {
                if (! $card instanceof DOMElement) {
                    continue;
                }
                $row = $this->card($xpath, $card, $zone, $now, $horizon);
                if ($row === null) {
                    $this->excluded++;
                    if (count($this->issues) < 20) {
                        $this->issues[] = 'An arena card lacks one exact upcoming session, its verified venue, matched first-party artwork or detail link.';
                    }
                    continue;
                }
                $id = $row['id'];
                if (isset($blocked[$id])) {
                    continue;
                }
                if (isset($rows[$id])) {
                    if ($rows[$id]['title'] !== $row['title'] || $rows[$id]['start_date'] !== $row['start_date']) {
                        unset($rows[$id]);
                        $blocked[$id] = true;
                        $this->excluded++;
                        if (count($this->issues) < 20) {
                            $this->issues[] = 'Two official cards disagreed about one arena session.';
                        }
                    }
                    continue;
                }
                $rows[$id] = $row;
            }
            if ($rows === []) {
                throw new RuntimeException('No complete upcoming arena session survived the official programme.');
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
        $location = $this->plain($xpath->query('.//p[contains(concat(" ", normalize-space(@class), " "), " event-card__location ")]', $card)?->item(0)?->textContent);
        if ($location !== 'Movistar Arena · Madrid') {
            return null;
        }
        $schedule = $xpath->query('.//p[contains(concat(" ", normalize-space(@class), " "), " event-card__schedule ")]//time[@datetime]', $card);
        if ($schedule === false || $schedule->length !== 2) {
            return null;
        }
        $timestamp = trim($schedule->item(0)->getAttribute('datetime'));
        $clock = trim($schedule->item(1)->getAttribute('datetime'));
        if (! preg_match('/^20\d{2}-(?:0[1-9]|1[0-2])-(?:0[1-9]|[12]\d|3[01])T(?:[01]\d|2[0-3]):[0-5]\d:00[+-]\d{2}:\d{2}$/D', $timestamp)
            || ! preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/D', $clock)) {
            return null;
        }
        $start = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:sP', $timestamp);
        if (! $start || $start->format(DATE_ATOM) !== $timestamp
            || $start->setTimezone($zone)->format(DATE_ATOM) !== $timestamp
            || $start->format('H:i') !== $clock || $start <= $now || $start > $horizon) {
            return null;
        }
        $printed = mb_strtoupper($this->plain($schedule->item(0)->textContent));
        if (! preg_match('/^(0?[1-9]|[12]\d|3[01]) (ENE|FEB|MAR|ABR|MAY|JUN|JUL|AGO|SEP|OCT|NOV|DIC) (20\d{2})$/D', $printed, $parts)
            || (int) $parts[1] !== (int) $start->format('j')
            || self::MONTHS[$parts[2]] !== (int) $start->format('n')
            || (int) $parts[3] !== (int) $start->format('Y')) {
            return null;
        }
        $media = $xpath->query('.//a[contains(concat(" ", normalize-space(@class), " "), " event-card__media-link ")][@href]', $card)?->item(0);
        $heading = $xpath->query('.//div[contains(concat(" ", normalize-space(@class), " "), " event-card__heading ")]//h3/a[@href]', $card)?->item(0);
        if (! $media instanceof DOMElement || ! $heading instanceof DOMElement) {
            return null;
        }
        $path = trim($heading->getAttribute('href'));
        $imagePath = trim($xpath->query('.//img[contains(concat(" ", normalize-space(@class), " "), " media-zoom ")][@src]', $media)?->item(0)?->getAttribute('src') ?? '');
        if ($path !== trim($media->getAttribute('href'))
            || ! preg_match('~^/programacion/evento/([a-z0-9-]+)/([1-9]|[12]\d|3[01])-([1-9]|1[0-2])-(20\d{2})/((?:[01]\d|2[0-3]):[0-5]\d)$~D', $path, $urlParts)
            || (int) $urlParts[2] !== (int) $start->format('j')
            || (int) $urlParts[3] !== (int) $start->format('n')
            || (int) $urlParts[4] !== (int) $start->format('Y')
            || $urlParts[5] !== $clock
            || ! preg_match('~^/assets/generated/[a-f0-9]{64}\.webp$~D', $imagePath)) {
            return null;
        }
        $title = $this->plain($heading->textContent);
        $subtitle = $this->plain($xpath->query('.//div[contains(concat(" ", normalize-space(@class), " "), " event-card__heading ")]/p', $card)?->item(0)?->textContent);
        if ($subtitle !== '' && VerifiedVenueIdentity::name($subtitle) !== VerifiedVenueIdentity::name($title)) {
            $title .= ' — '.$subtitle;
        }
        $status = $this->plain($xpath->query('.//span[contains(concat(" ", normalize-space(@class), " "), " event-card__status ")]', $card)?->item(0)?->textContent);
        if ($title === '' || mb_strlen($title) > 191
            || preg_match('/\b(?:aplazad[oa]|cancelad[oa]|postponed|cancelled|canceled)\b/iu', $status.' '.$title)) {
            return null;
        }
        $detail = 'https://www.movistararena.es'.$path;
        $image = 'https://www.movistararena.es'.$imagePath;
        $hasBooking = false;
        foreach ($xpath->query('.//div[contains(concat(" ", normalize-space(@class), " "), " event-card__actions ")]//a[@data-action="buy"][@href]', $card) ?: [] as $action) {
            if (str_starts_with(trim($action->getAttribute('href')), 'https://')) {
                $hasBooking = true;
                break;
            }
        }

        return [
            'id' => 'movistar-arena-'.substr(hash('sha256', $detail.'|'.$timestamp), 0, 40),
            'source_url' => $detail,
            'title' => $title,
            'start_date' => $timestamp,
            'end_date' => $start->format('Y-m-d'),
            'end_time_to_be_confirmed' => true,
            'timezone' => 'Europe/Madrid', 'location_type' => 'venue',
            'venue_name' => 'Movistar Arena',
            'venue_address' => 'Avenida Felipe II, s/n, 28009 Madrid, Spain',
            'city' => 'Madrid', 'region' => 'Community of Madrid', 'country_code' => 'ES',
            'event_status' => 'scheduled', 'artwork_url' => $image,
            'external_ticket_url' => $hasBooking ? $detail : null,
        ];
    }

    private function plain(?string $text): string
    {
        return trim(preg_replace('/\s+/u', ' ', (string) $text) ?? '');
    }
}
