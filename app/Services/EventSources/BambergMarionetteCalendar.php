<?php

namespace App\Services\EventSources;

use DateTimeImmutable;
use DateTimeZone;
use DOMDocument;
use DOMXPath;
use RuntimeException;

/** One venue's dated Joomla Event Manager programme; its embedded UTC offsets are not local wall time. */
final class BambergMarionetteCalendar
{
    public const URL = 'https://www.bamberger-marionettentheater.de/spielplan-uebersicht/monatsspielplan';
    private const HOST = 'www.bamberger-marionettentheater.de';
    private const ZONE = 'Europe/Berlin';

    private array $issues = [];

    public function __construct(private SourceUrlPolicy $urls) {}

    public function reviewIssues(): array { return $this->issues; }

    public function parse(string $body, string $url, array $defaults): array
    {
        $this->issues = [];
        if ($url !== self::URL || ($defaults['allowed_hosts'] ?? null) !== [self::HOST]
            || ($defaults['timezone'] ?? null) !== self::ZONE
            || ($defaults['country_code'] ?? null) !== 'DE'
            || strlen($body) > EventSourceFetcher::MAX_BYTES) {
            throw new RuntimeException('The official Bamberg calendar scope changed.');
        }
        $previous = libxml_use_internal_errors(true);
        try {
            $dom = new DOMDocument;
            if (! $dom->loadHTML('<?xml encoding="UTF-8">'.$body, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
                throw new RuntimeException('The official Bamberg calendar is unreadable.');
            }
            $xpath = new DOMXPath($dom);
            $description = self::text($xpath->evaluate('string(//meta[@name="description"]/@content)'));
            $pageText = self::text($xpath->evaluate('string(//body)'));
            if ($description !== 'Monatsspielplan Bamberger Marionettentheater'
                || ! str_contains($pageText, 'Untere Sandstraße 30')
                || ! str_contains($pageText, '96049 Bamberg')) {
                throw new RuntimeException('The official Bamberg venue identity changed.');
            }
            $cards = $xpath->query('//ul[contains(concat(" ", normalize-space(@class), " "), " eventlist ")]/li[@itemtype="https://schema.org/Event"]');
            if (! $cards || $cards->length < 2 || $cards->length > 100) {
                throw new RuntimeException('The official Bamberg programme-card layout changed.');
            }
            $rows = [];
            foreach ($cards as $card) {
                try {
                    $heading = $xpath->query('.//div[contains(concat(" ", normalize-space(@class), " "), " jem-event-title ")]//a[1]', $card)?->item(0);
                    $title = self::text($heading?->textContent);
                    $href = trim((string) $heading?->attributes?->getNamedItem('href')?->nodeValue);
                    $detail = str_starts_with($href, '/') ? 'https://'.self::HOST.$href : $href;
                    $metaUrl = trim((string) $xpath->evaluate('string(.//meta[@itemprop="url"]/@content)', $card));
                    if ($title === '' || mb_strlen($title) > 191
                        || preg_match('/\b(?:abgesagt|verschoben|cancelled|postponed)\b/iu', $title)
                        || ! preg_match('~^https://www\.bamberger-marionettentheater\.de/spielplan-uebersicht/monatsspielplan/event/[0-9]{1,10}:[a-z0-9-]{2,150}$~D', $detail)
                        || $metaUrl !== $detail) {
                        throw new RuntimeException('A programme card lacks a safe named official detail.');
                    }
                    $this->urls->validate($detail, [self::HOST]);
                    $metaStart = trim((string) $xpath->evaluate('string(.//meta[@itemprop="startDate"]/@content)', $card));
                    $dateText = self::text($xpath->evaluate('string(.//span[contains(concat(" ", normalize-space(@class), " "), " jem_date-2 ")])', $card));
                    $timeText = self::text($xpath->evaluate('string(.//span[contains(concat(" ", normalize-space(@class), " "), " jem_time-2 ")])', $card));
                    $start = $this->singleStart($metaStart, $dateText, $timeText);
                    if ($start->getTimestamp() <= time() || $start->getTimestamp() > time() + 1095 * 86400) continue;
                    $art = trim((string) $xpath->evaluate('string(.//div[contains(concat(" ", normalize-space(@class), " "), " flyerimage ")]/img[1]/@src)', $card));
                    if (! preg_match('~^https://www\.bamberger-marionettentheater\.de/images/jem/events/(?:small|large)/[A-Za-z0-9._%-]{2,220}\.(?:jpe?g|png|webp)$~iD', $art)
                        || ! EventArtwork::isSpecific($art)) {
                        throw new RuntimeException('A programme card lacks specific official artwork.');
                    }
                    $this->urls->validate($art, [self::HOST]);
                    $id = 'bamberg-marionette-'.hash('sha256', $detail.'|'.$start->format('c'));
                    $rows[$id] = [
                        'id' => $id, 'source_url' => $detail, 'title' => $title,
                        'start_date' => $start->format('Y-m-d\TH:i:sP'),
                        'end_date' => $start->format('Y-m-d'), 'end_time_to_be_confirmed' => true,
                        'timezone' => self::ZONE, 'location_type' => 'venue',
                        'venue_name' => 'Bamberger Marionettentheater',
                        'venue_address' => 'Untere Sandstraße 30, 96049 Bamberg',
                        'venue_latitude' => 49.894111, 'venue_longitude' => 10.881111,
                        'city' => 'Bamberg', 'region' => 'Bavaria', 'country_code' => 'DE',
                        'external_ticket_url' => null, 'artwork_url' => $art,
                    ];
                } catch (RuntimeException $error) {
                    if (count($this->issues) < 30) $this->issues[] = $error->getMessage();
                }
            }
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
        if ($rows === []) throw new RuntimeException('No complete current Bamberg show survived review.');

        return array_values($rows);
    }

    private function singleStart(string $meta, string $date, string $time): DateTimeImmutable
    {
        $months = ['Januar' => 1, 'Februar' => 2, 'März' => 3, 'April' => 4, 'Mai' => 5,
            'Juni' => 6, 'Juli' => 7, 'August' => 8, 'September' => 9, 'Oktober' => 10,
            'November' => 11, 'Dezember' => 12];
        $weekdays = ['Mo' => 1, 'Di' => 2, 'Mi' => 3, 'Do' => 4, 'Fr' => 5, 'Sa' => 6, 'So' => 7];
        if (! preg_match('/^(20[0-9]{2})-(0[1-9]|1[0-2])-([0-3][0-9])T([01][0-9]|2[0-3]):([0-5][0-9])\+00:00$/D', $meta, $parts)
            || ! preg_match('/^(Mo|Di|Mi|Do|Fr|Sa|So), ([1-9]|[12][0-9]|3[01])\. (Januar|Februar|März|April|Mai|Juni|Juli|August|September|Oktober|November|Dezember) (20[0-9]{2})$/uD', $date, $shown)
            || ! preg_match('/^([01][0-9]|2[0-3]):([0-5][0-9]) Uhr$/D', $time, $clock)
            || (int) $parts[2] !== $months[$shown[3]] || (int) $parts[3] !== (int) $shown[2]
            || $parts[1] !== $shown[4] || $parts[4] !== $clock[1] || $parts[5] !== $clock[2]) {
            throw new RuntimeException('A show needs one corroborated local date and time.');
        }
        $wall = substr($meta, 0, 16).':00';
        $zone = new DateTimeZone(self::ZONE);
        $start = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s', $wall, $zone);
        if (! $start || $start->format('Y-m-d\TH:i:s') !== $wall
            || (int) $start->format('N') !== $weekdays[$shown[1]]) {
            throw new RuntimeException('The official show date is invalid.');
        }
        $nominal = (new DateTimeImmutable(str_replace('T', ' ', $wall), new DateTimeZone('UTC')))->getTimestamp();
        $possible = [];
        foreach (array_unique(array_column($zone->getTransitions($nominal - 172800, $nominal + 172800), 'offset')) as $offset) {
            $candidate = (new DateTimeImmutable('@'.($nominal - $offset)))->setTimezone($zone);
            if ($candidate->format('Y-m-d\TH:i:s') === $wall) $possible[$candidate->getTimestamp()] = true;
        }
        if (count($possible) !== 1) throw new RuntimeException('A show time is ambiguous at a daylight-saving transition.');

        return $start;
    }

    private static function text(?string $value): string
    {
        return trim(preg_replace('/\s+/u', ' ', html_entity_decode((string) $value, ENT_QUOTES | ENT_HTML5, 'UTF-8')) ?? '');
    }
}
