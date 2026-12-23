<?php

namespace App\Services\EventSources;

use DateTimeImmutable;
use DateTimeZone;
use DOMDocument;
use DOMElement;
use DOMXPath;
use RuntimeException;

/** Exact, first-party session cards on Casa da Música's public agenda. */
final class CasaDaMusicaCalendar
{
    public const INDEX = 'https://casadamusica.com/agenda/';

    public const MAX_PAGES = 5;

    private array $issues = [];

    private array $next = [];

    public function reviewIssues(): array { return $this->issues; }

    public function nextPageUrls(): array { return $this->next; }

    public function parse(string $body, string $url, array $defaults, ?DateTimeImmutable $reference = null): array
    {
        $this->issues = $this->next = [];
        $page = $this->page($url);
        if (($defaults['timezone'] ?? null) !== 'Europe/Lisbon'
            || ($defaults['country_code'] ?? null) !== 'PT'
            || ($defaults['city'] ?? null) !== 'Porto'
            || ($defaults['venue_name'] ?? null) !== 'Casa da Música') {
            throw new RuntimeException('Casa da Música requires its reviewed origin, venue and timezone.');
        }
        if (strlen($body) > EventSourceFetcher::MAX_BYTES) {
            throw new RuntimeException('Casa da Música agenda is too large.');
        }
        $previous = libxml_use_internal_errors(true);
        try {
            $dom = new DOMDocument;
            if (! $dom->loadHTML('<?xml encoding="UTF-8"?>'.$body, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
                throw new RuntimeException('Casa da Música agenda is invalid HTML.');
            }
            $xpath = new DOMXPath($dom);
            $title = trim($xpath->query('//head/title')?->item(0)?->textContent ?? '');
            $pagedTitle = preg_match('/^Agenda - Page ([2-5]) of ([1-9][0-9]?) - Casa da Música$/uD', $title, $parts) === 1
                && (int) $parts[1] === $page && (int) $parts[2] >= $page;
            if (($page === 1 && $title !== 'Agenda - Casa da Música')
                || ($page > 1 && ! $pagedTitle)) {
                throw new RuntimeException('Casa da Música identity is absent from the agenda.');
            }
            $cards = $xpath->query('//*[@itemscope and @itemtype="https://schema.org/Event"]');
            if ($cards === false || $cards->length < 2 || $cards->length > 30) {
                throw new RuntimeException('Casa da Música agenda has no bounded repeatable session cards.');
            }
            $zone = new DateTimeZone('Europe/Lisbon');
            $now = ($reference ?? new DateTimeImmutable('now', $zone))->setTimezone($zone);
            $horizon = $now->modify('+'.AnnouncedEventHorizon::days().' days');
            $rows = [];
            foreach ($cards as $card) {
                if (! $card instanceof DOMElement) {
                    continue;
                }
                $row = $this->card($xpath, $card, $zone, $now, $horizon);
                if ($row === null) {
                    $this->issues[] = 'A Casa da Música session lacks one exact future time, a known room, a first-party detail, or its own artwork.';
                    continue;
                }
                $rows[$row['id']] = $row;
            }
            if ($rows === []) {
                throw new RuntimeException('No complete future Casa da Música session survived the official agenda.');
            }
            $next = $xpath->query('//head/link[@rel="next"]/@href');
            if ($next !== false && $next->length === 1 && $page < self::MAX_PAGES) {
                $expected = self::INDEX.'page/'.($page + 1).'/';
                if (trim($next->item(0)->nodeValue) !== $expected) {
                    throw new RuntimeException('Casa da Música agenda pagination changed and needs review.');
                }
                $this->next[] = $expected;
            }

            return array_values($rows);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    private function page(string $url): int
    {
        if ($url === self::INDEX) {
            return 1;
        }
        if (preg_match('~^https://casadamusica\.com/agenda/page/([2-5])/$~D', $url, $parts)) {
            return (int) $parts[1];
        }
        throw new RuntimeException('Casa da Música agenda URL is outside its reviewed origin.');
    }

    private function card(DOMXPath $xpath, DOMElement $card, DateTimeZone $zone,
        DateTimeImmutable $now, DateTimeImmutable $horizon): ?array
    {
        $times = $xpath->query('.//time[@datetime]', $card);
        if ($times === false || $times->length !== 2) {
            return null;
        }
        $wall = $times->item(0)->getAttribute('datetime');
        if ($times->item(1)->getAttribute('datetime') !== $wall
            || ! preg_match('/^20\d{2}-(?:0[1-9]|1[0-2])-(?:0[1-9]|[12]\d|3[01]) (?:[01]\d|2[0-3]):[0-5]\d:00$/D', $wall)) {
            return null;
        }
        $start = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $wall, $zone);
        if (! $start || $start->format('Y-m-d H:i:s') !== $wall || $start <= $now || $start > $horizon) {
            return null;
        }
        $printedDate = trim($times->item(0)->textContent);
        if ($printedDate !== $start->format('d.m.Y')) {
            return null;
        }
        $room = $this->plain($xpath->query('.//time[@datetime]/../following-sibling::div[contains(concat(" ", normalize-space(@class), " "), " uppercase ")]/div[1]', $card)?->item(0)?->textContent);
        if (! in_array($room, ['Casa da Música', 'Sala Suggia', 'Sala Suggia (Sem marcação)',
            'Sala 2', 'Sala Ensaio 2', 'Foyer', 'Café Casa da Música'], true)) {
            return null;
        }
        $heading = $xpath->query('.//h2/a[@href and @itemprop="name"]', $card)?->item(0);
        if (! $heading instanceof DOMElement) {
            return null;
        }
        $title = $this->plain($heading->textContent);
        $detail = html_entity_decode(trim($heading->getAttribute('href')), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        if ($title === '' || mb_strlen($title) > 191
            || ! preg_match('~^https://casadamusica\.com/event/[a-z0-9%_-]+/\?selected_session=[1-9][0-9]{0,9}$~iD', $detail)
            || preg_match('/\b(?:cancelad[oa]|adiad[oa]|cancelled|postponed)\b/iu', $this->plain($card->textContent))) {
            return null;
        }
        $image = $xpath->query('.//a[@href="'.$detail.'"]/img[@src]', $card)?->item(0)?->getAttribute('src') ?? '';
        // The publisher uses a literal copyright symbol in one poster URL.
        // Encode only that character; the exact host, upload path and file
        // extension checks below still determine whether artwork is trusted.
        $image = str_replace('©', '%C2%A9', $image);
        if (! preg_match('~^https://casadamusica\.com/wp-content/uploads/20\d{2}/(?:0[1-9]|1[0-2])/[a-zA-Z0-9_%.\-]+\.(?:jpe?g|png|webp)$~iD', $image)
            || ! EventArtwork::isSpecific($image)) {
            return null;
        }
        $booking = null;
        foreach ($xpath->query('.//a[@href]', $card) ?: [] as $link) {
            $href = trim($link->getAttribute('href'));
            if (preg_match('~^https://casadamusica\.com/bilheteira/events/[a-f0-9-]{36}/sessions/[a-f0-9-]{36}$~iD', $href)) {
                $booking = $href;
                break;
            }
        }

        return [
            'id' => 'casa-da-musica-'.substr(hash('sha256', $detail.'|'.$wall), 0, 40),
            'source_url' => $detail,
            'title' => $title,
            'start_date' => $start->format(DATE_ATOM),
            'end_date' => $start->format('Y-m-d'),
            'end_time_to_be_confirmed' => true,
            'timezone' => 'Europe/Lisbon', 'location_type' => 'venue',
            'venue_name' => 'Casa da Música',
            'venue_address' => 'Avenida da Boavista, 604-610, 4149-071 Porto, Portugal',
            'city' => 'Porto', 'country_code' => 'PT',
            'event_status' => 'scheduled', 'artwork_url' => $image,
            'external_ticket_url' => $booking,
        ];
    }

    private function plain(?string $text): string
    {
        return trim(preg_replace('/\s+/u', ' ', (string) $text) ?? '');
    }
}
