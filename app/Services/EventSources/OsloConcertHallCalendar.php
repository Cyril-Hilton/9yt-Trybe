<?php

namespace App\Services\EventSources;

use DateTimeImmutable;
use DateTimeZone;
use RuntimeException;

/** Dated performances from Oslo Konserthus's public, first-party programme feed. */
final class OsloConcertHallCalendar
{
    public const URL = 'https://oslokonserthus.no/api/program';

    private array $issues = [];

    public function reviewIssues(): array { return $this->issues; }

    public function parse(string $body, string $url, array $defaults): array
    {
        if ($url !== self::URL || ($defaults['allowed_hosts'] ?? null) !== ['oslokonserthus.no']
            || ($defaults['timezone'] ?? $defaults['default_timezone'] ?? null) !== 'Europe/Oslo'
            || ($defaults['country_code'] ?? $defaults['default_country_code'] ?? null) !== 'NO'
            || ($defaults['verified_venue_identity']['name'] ?? null) !== 'Oslo Konserthus') {
            throw new RuntimeException('The vetted Oslo Konserthus source identity changed.');
        }
        $this->issues = [];
        $shows = json_decode($body, true, 32, JSON_THROW_ON_ERROR);
        if (! is_array($shows) || ! array_is_list($shows) || count($shows) > 350) {
            throw new RuntimeException('The official Oslo programme feed changed shape.');
        }
        $zone = new DateTimeZone('Europe/Oslo');
        $rows = [];
        foreach ($shows as $show) {
            if (! is_array($show) || ! in_array($show['sal']['value'] ?? null, ['store', 'lille'], true)
                || ($show['lukkede'] ?? null) !== false) continue;
            $id = $show['id'] ?? null;
            $title = trim((string) ($show['title'] ?? ''));
            $link = (string) ($show['url'] ?? '');
            $art = (string) ($show['bilde']['url'] ?? '');
            if (! is_int($id) || $id < 1 || $title === '' || mb_strlen($title) > 190
                || ! preg_match('~^https://oslokonserthus\.no/program/[a-z0-9-]+$~D', $link)
                || ! preg_match('~^https://cdn\.mustasj\.dev/okh/production/bilder/[0-9]+/[^/?#]+\.(?:jpe?g|png|webp)$~iD', $art)
                || ! EventArtwork::isSpecific($art) || ! is_array($show['alledatoer'] ?? null)) {
                $this->issue('A concert has no complete title, same-site page, dated performances or specific artwork.');
                continue;
            }
            foreach ($show['alledatoer'] as $date) {
                if (! is_array($date) || ! in_array($date['billettstatus']['value'] ?? null, ['kjop_na', 'fa_igjen'], true)) continue;
                $rawStart = (string) ($date['start'] ?? '');
                $rawEnd = (string) ($date['slutt'] ?? '');
                if (! preg_match('/^20[0-9]{2}-[01][0-9]-[0-3][0-9]T[0-2][0-9]:[0-5][0-9]:[0-5][0-9][+-][0-9]{2}:[0-9]{2}$/D', $rawStart)
                    || ! preg_match('/^20[0-9]{2}-[01][0-9]-[0-3][0-9]T[0-2][0-9]:[0-5][0-9]:[0-5][0-9][+-][0-9]{2}:[0-9]{2}$/D', $rawEnd)) {
                    $this->issue('A concert performance has no explicit start and end time.');
                    continue;
                }
                try {
                    $start = new DateTimeImmutable($rawStart);
                    $end = new DateTimeImmutable($rawEnd);
                } catch (\Throwable) {
                    $this->issue('A concert performance has an invalid date.');
                    continue;
                }
                if ($start->format(DATE_ATOM) !== $rawStart || $end->format(DATE_ATOM) !== $rawEnd
                    || $start->getTimestamp() <= time() || $start->getTimestamp() > time() + 1095 * 86400
                    || $end->getTimestamp() <= $start->getTimestamp() || $end->getTimestamp() - $start->getTimestamp() > 86400
                    || $start->setTimezone($zone)->format('P') !== $start->format('P')
                    || $end->setTimezone($zone)->format('P') !== $end->format('P')) {
                    $this->issue('A concert date is past, impossible, ambiguous or outside Oslo time.');
                    continue;
                }
                $booking = (string) ($date['billetturl'] ?? '');
                if (! preg_match('~^https://billetter\.okh\.no/nb/buyingflow/tickets/[0-9]+/[0-9]+/$~D', $booking)) {
                    $this->issue('A concert lacks a vetted official ticket link.');
                    continue;
                }
                $local = $start->setTimezone($zone);
                $key = 'okh-'.$id.'-'.$local->format('Ymd-Hi');
                if (isset($rows[$key])) {
                    $this->issue('A concert repeats the same dated performance.');
                    continue;
                }
                $rows[$key] = [
                    'id' => $key, 'source_url' => $link, 'title' => $title,
                    'start_date' => $rawStart, 'end_date' => $rawEnd, 'timezone' => 'Europe/Oslo',
                    'location_type' => 'venue', 'venue_name' => 'Oslo Konserthus',
                    'venue_address' => ($show['sal']['value'] === 'store' ? 'Store sal' : 'Lille sal').', Munkedamsveien 14, 0250 Oslo, Norway',
                    'city' => 'Oslo', 'country_code' => 'NO', 'external_ticket_url' => $booking,
                    'artwork_url' => $art,
                ];
            }
        }
        if ($rows === []) throw new RuntimeException('No complete upcoming performances remain in the official Oslo programme.');

        return array_values($rows);
    }

    private function issue(string $message): void
    {
        if (count($this->issues) < 20) $this->issues[] = $message;
    }
}
