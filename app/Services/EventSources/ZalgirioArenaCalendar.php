<?php

namespace App\Services\EventSources;

use Carbon\CarbonImmutable;
use DOMDocument;
use DOMElement;
use DOMXPath;
use RuntimeException;

/** First-party, paginated arena calendar with explicit date, time and venue fields. */
final class ZalgirioArenaCalendar
{
    public const INDEX = 'https://zalgirioarena.lt/renginiai';

    private array $issues = [];

    private array $next = [];

    public function reviewIssues(): array
    {
        return $this->issues;
    }

    public function nextPageUrls(): array
    {
        return $this->next;
    }

    public function parse(string $body, string $sourceUrl, array $source): array
    {
        $this->issues = [];
        $this->next = [];
        $page = $this->page($sourceUrl);
        if (($source['timezone'] ?? null) !== 'Europe/Vilnius'
            || ($source['country_code'] ?? null) !== 'LT'
            || ($source['venue_name'] ?? null) !== 'Žalgirio arena') {
            throw new RuntimeException('Žalgirio Arena calendar requires its reviewed venue and timezone.');
        }
        $previous = libxml_use_internal_errors(true);
        try {
            $dom = new DOMDocument;
            if (! $dom->loadHTML('<?xml encoding="UTF-8">'.$body, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
                throw new RuntimeException('The official arena calendar is invalid HTML.');
            }
            $xpath = new DOMXPath($dom);
            $cards = $xpath->query('//div[contains(concat(" ", normalize-space(@class), " "), " events_item ") and contains(concat(" ", normalize-space(@class), " "), " w-dyn-item ")]');
            if ($cards === false || $cards->length < 1 || $cards->length > 50) {
                throw new RuntimeException('The official arena calendar has no bounded event cards.');
            }
            $rows = [];
            $seen = [];
            foreach ($cards as $card) {
                if (! $card instanceof DOMElement) {
                    continue;
                }
                $row = $this->card($xpath, $card, $sourceUrl, $source);
                if ($row === null) {
                    $this->issues[] = 'An arena card lacks its own verified venue, title, date or time.';
                    continue;
                }
                if (isset($seen[$row['id']])) {
                    $this->issues[] = 'A duplicate arena occurrence was held.';
                    continue;
                }
                $seen[$row['id']] = true;
                $rows[] = $row;
            }
            if ($rows === []) {
                throw new RuntimeException('No complete venue-bound arena event survived the official calendar.');
            }
            $next = $xpath->query('//a[contains(concat(" ", normalize-space(@class), " "), " w-pagination-next ")]/@href');
            if ($next !== false && $next->length === 1) {
                $href = trim($next->item(0)->nodeValue);
                if (preg_match('/^\?b9c41bb1_page=([2-5])$/D', $href, $match)
                    && (int) $match[1] === $page + 1) {
                    $this->next[] = self::INDEX.$href;
                } else {
                    throw new RuntimeException('The arena calendar pagination changed and needs review.');
                }
            }

            return $rows;
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    private function page(string $url): int
    {
        if (preg_match('~^'.preg_quote(self::INDEX, '~').'\?b9c41bb1_page=([2-5])$~D', $url, $match)) {
            return (int) $match[1];
        }
        if ($url !== self::INDEX) {
            throw new RuntimeException('The arena calendar URL is outside its reviewed origin.');
        }

        return 1;
    }

    private function card(DOMXPath $xpath, DOMElement $card, string $sourceUrl, array $source): ?array
    {
        $date = $this->field($xpath, $card, 'date');
        $time = $this->field($xpath, $card, 'time');
        $venue = $this->field($xpath, $card, 'location');
        $title = $this->field($xpath, $card, 'name');
        if ($venue !== 'Žalgirio arena' || $title === '' || mb_strlen($title) > 191
            || ! preg_match('/^20\d{2}-(?:0[1-9]|1[0-2])-(?:0[1-9]|[12]\d|3[01])$/D', $date)
            || ! preg_match('/^(?:[01]?\d|2[0-3]):[0-5]\d$/D', $time)) {
            return null;
        }
        $clock = $date.' '.str_pad($time, 5, '0', STR_PAD_LEFT);
        $start = CarbonImmutable::createFromFormat('!Y-m-d H:i', $clock, 'Europe/Vilnius');
        if (! $start || $start->format('Y-m-d H:i') !== $clock) {
            return null;
        }
        $image = $xpath->query('.//div[contains(concat(" ", normalize-space(@class), " "), " event-list_image-wrap ")]//img[@src]', $card);
        $artwork = $image !== false && $image->length > 0 ? trim($image->item(0)->getAttribute('src')) : null;
        if (! is_string($artwork) || ! preg_match('~^https://imagedelivery\.net/XA8NPp694J5WvP7tYiakgA/[a-f0-9-]{36}/w=800$~D', $artwork)) {
            $artwork = null;
        }
        $ticket = null;
        foreach ($xpath->query('.//a[@href]', $card) as $link) {
            if (! str_contains(mb_strtolower($link->textContent), 'pirkti bilietą')) {
                continue;
            }
            $url = html_entity_decode(trim($link->getAttribute('href')), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $host = strtolower((string) parse_url($url, PHP_URL_HOST));
            if (parse_url($url, PHP_URL_SCHEME) === 'https'
                && in_array($host, $source['ticket_hosts'] ?? [], true)) {
                $ticket = $url;
            }
            break;
        }

        return [
            'id' => 'zalgirio-'.substr(hash('sha256', $date.'|'.$time.'|'.$title), 0, 32),
            'source_url' => $sourceUrl,
            'title' => $title,
            'start_date' => $start->toIso8601String(),
            'end_date' => $date,
            'end_time_to_be_confirmed' => true,
            'timezone' => 'Europe/Vilnius',
            'location_type' => 'venue',
            'venue_name' => 'Žalgirio arena',
            'venue_address' => 'Karaliaus Mindaugo pr. 50, LT-44334 Kaunas',
            'city' => 'Kaunas',
            'country_code' => 'LT',
            'event_status' => 'scheduled',
            'artwork_url' => $artwork,
            'external_ticket_url' => $ticket,
        ];
    }

    private function field(DOMXPath $xpath, DOMElement $card, string $name): string
    {
        $nodes = $xpath->query('.//*[@fs-cmsfilter-field="'.$name.'"]', $card);
        if ($nodes === false || $nodes->length !== 1) {
            return '';
        }

        return trim(preg_replace('/\s+/u', ' ', html_entity_decode($nodes->item(0)->textContent,
            ENT_QUOTES | ENT_HTML5, 'UTF-8')) ?? '');
    }
}
