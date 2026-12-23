<?php

namespace App\Services\EventSources;

use DateTimeImmutable;
use DateTimeZone;
use DOMDocument;
use DOMElement;
use DOMXPath;
use RuntimeException;

/** First-party Ghana cinema pages publish a dated week and film-specific showtimes. */
final class SilverbirdWeeklyCinema
{
    private const VENUES = [
        'https://silverbirdcinemas.com/cinema/accra/' => [
            'heading' => 'Silverbird Cinemas, Accra Mall, Ghana',
            'week_label' => 'Accra Mall',
            'name' => 'Silverbird Cinemas, Accra Mall',
            'address' => 'Accra Mall, Accra, Ghana',
            'slug' => 'accra-mall',
        ],
        'https://silverbirdcinemas.com/cinema/westhills/' => [
            'heading' => 'Silverbird Cinemas, West Hills, Ghana',
            'week_label' => 'West Hills Mall',
            'name' => 'Silverbird Cinemas, West Hills Mall',
            'address' => 'West Hills Mall, New Weija, Accra, Ghana',
            'slug' => 'west-hills',
        ],
    ];

    private array $issues = [];

    public function reviewIssues(): array
    {
        return $this->issues;
    }

    public function parse(string $body, string $url, array $defaults, ?DateTimeImmutable $reference = null): array
    {
        $this->issues = [];
        $venue = self::VENUES[$url] ?? null;
        if ($venue === null || ($defaults['timezone'] ?? null) !== 'Africa/Accra'
            || ($defaults['country_code'] ?? null) !== 'GH'
            || ($defaults['city'] ?? null) !== 'Accra'
            || ($defaults['venue_name'] ?? null) !== $venue['name']) {
            throw new RuntimeException('Silverbird schedule needs its reviewed Ghana cinema and timezone.');
        }
        $previous = libxml_use_internal_errors(true);
        try {
            $dom = new DOMDocument;
            if (! $dom->loadHTML('<?xml encoding="UTF-8"?>'.$body, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
                throw new RuntimeException('The official cinema schedule is invalid HTML.');
            }
            $xpath = new DOMXPath($dom);
            $heading = $xpath->query('//h1[contains(concat(" ", normalize-space(@class), " "), " entry-title ")]')?->item(0);
            if (! $heading instanceof DOMElement || trim($heading->textContent) !== $venue['heading']) {
                throw new RuntimeException('The cinema page does not identify the reviewed venue.');
            }
            $zone = new DateTimeZone('Africa/Accra');
            $now = ($reference ?? new DateTimeImmutable('now', $zone))->setTimezone($zone);
            $week = $this->week($xpath, $venue['week_label'], $zone);
            if ($week[1] < $now->setTime(0, 0) || $week[0] > $now->modify('+14 days')) {
                throw new RuntimeException('The printed cinema week is stale or beyond the near-term schedule.');
            }
            // This booking URL is linked directly on both reviewed Ghana venue pages.
            $booking = $xpath->query('//a[starts-with(@href, "https://prod-sb.fusionintel.io/")]')?->item(0);
            if (! $booking instanceof DOMElement) {
                throw new RuntimeException('The cinema page no longer links its reviewed Ghana ticket desk.');
            }
            $cards = $xpath->query('//div[contains(concat(" ", normalize-space(@class), " "), " grid-item ")]/article[contains(concat(" ", normalize-space(@class), " "), " entry-item ")]');
            if ($cards === false || $cards->length < 1 || $cards->length > 50) {
                throw new RuntimeException('The cinema page has no bounded film cards.');
            }
            $events = [];
            foreach ($cards as $card) {
                if (! $card instanceof DOMElement) {
                    continue;
                }
                $rows = $this->card($xpath, $card, $venue, $week, $now);
                if ($rows === []) {
                    $this->issues[] = 'A cinema film has no complete future showtime, specific poster or first-party detail.';
                    continue;
                }
                foreach ($rows as $row) {
                    $events[$row['id']] = $row;
                }
            }
            if ($events === []) {
                throw new RuntimeException('No dated future cinema showtimes survived the official schedule.');
            }
            if (count($events) > 200) {
                throw new RuntimeException('The weekly cinema schedule exceeded its reviewed event limit.');
            }

            return array_values($events);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    private function week(DOMXPath $xpath, string $label, DateTimeZone $zone): array
    {
        foreach ($xpath->query('//p[contains(., "Movies Showing from")]') ?: [] as $node) {
            $text = preg_replace('/\s+/u', ' ', trim($node->textContent));
            if (! is_string($text) || ! preg_match('/^Movies Showing from (\d{1,2})(?:st|nd|rd|th)?\s*[-–]\s*(\d{1,2})(?:st|nd|rd|th)?\s+([A-Za-z]+),\s*(20\d{2}) at Silverbird Cinemas, ([^.]+), Ghana\.$/D', $text, $match)
                || $match[5] !== $label) {
                continue;
            }
            $month = DateTimeImmutable::createFromFormat('!F', $match[3], $zone);
            if (! $month || $month->format('F') !== $match[3]) {
                continue;
            }
            $startWall = $match[4].'-'.$month->format('m').'-'.sprintf('%02d', (int) $match[1]);
            $endWall = $match[4].'-'.$month->format('m').'-'.sprintf('%02d', (int) $match[2]);
            $start = DateTimeImmutable::createFromFormat('!Y-m-d', $startWall, $zone);
            $end = DateTimeImmutable::createFromFormat('!Y-m-d', $endWall, $zone);
            if ($start && $end && $start->format('Y-m-d') === $startWall && $end->format('Y-m-d') === $endWall
                && $end >= $start && $start->diff($end)->days <= 7) {
                return [$start, $end];
            }
        }

        throw new RuntimeException('The cinema page has no valid venue-bound dated week.');
    }

    private function card(DOMXPath $xpath, DOMElement $card, array $venue, array $week, DateTimeImmutable $now): array
    {
        $link = $xpath->query('.//h4[contains(concat(" ", normalize-space(@class), " "), " entry-title ")]/a[@href]', $card)?->item(0);
        $poster = $xpath->query('.//*[contains(concat(" ", normalize-space(@class), " "), " entry-thumb ")]//img[@src]', $card)?->item(0);
        $show = $xpath->query('.//p[contains(concat(" ", normalize-space(@class), " "), " cinema_page_showtime ")]', $card)?->item(0);
        if (! $link instanceof DOMElement || ! $poster instanceof DOMElement || ! $show instanceof DOMElement) {
            return [];
        }
        $title = trim(preg_replace('/\s+/u', ' ', $link->textContent) ?? '');
        $movieUrl = trim($link->getAttribute('href'));
        $posterUrl = trim($poster->getAttribute('src'));
        if ($title === '' || mb_strlen($title) > 140
            || ! preg_match('~^https://silverbirdcinemas\.com/movie/([a-z0-9-]{2,100})/$~D', $movieUrl, $movie)
            || ! preg_match('~^https://silverbirdcinemas\.com/wp-content/uploads/20\d{2}/(?:0[1-9]|1[0-2])/[a-zA-Z0-9_.-]+\.(?:jpg|jpeg|png|webp)$~D', $posterUrl)
            || ! EventArtwork::isSpecific($posterUrl)) {
            return [];
        }
        $html = $card->ownerDocument?->saveHTML($show) ?: '';
        $lines = preg_split('/\n/', strip_tags(preg_replace('~<br\s*/?>~i', "\n", $html) ?? '')) ?: [];
        $byDay = [];
        $days = ['MON' => 1, 'TUE' => 2, 'WED' => 3, 'THUR' => 4, 'FRI' => 5, 'SAT' => 6, 'SUN' => 7];
        for ($day = $week[0]; $day <= $week[1]; $day = $day->modify('+1 day')) {
            $byDay[$day->format('Y-m-d')] = [];
        }
        foreach ($lines as $line) {
            $line = trim(preg_replace('/\s+/u', ' ', html_entity_decode($line, ENT_QUOTES | ENT_HTML5, 'UTF-8')) ?? '');
            if (! preg_match('/^(MON|TUE|WED|THUR|FRI|SAT|SUN)(?:-(MON|TUE|WED|THUR|FRI|SAT|SUN))?:\s*(.+)$/D', $line, $match)
                || preg_match('/\b(?:COMING SOON|To be updated|TBA)\b/i', $match[3])) {
                continue;
            }
            $first = $days[$match[1]];
            $last = $days[($match[2] ?? '') !== '' ? $match[2] : $match[1]];
            if ($last < $first) {
                continue;
            }
            preg_match_all('/\b(1[0-2]|0?[1-9]):([0-5]\d)(AM|PM)(\s*\(SOLD OUT\))?/i', $match[3], $clocks, PREG_SET_ORDER);
            foreach ($byDay as $date => &$times) {
                $weekday = (int) (new DateTimeImmutable($date, new DateTimeZone('Africa/Accra')))->format('N');
                if ($weekday < $first || $weekday > $last) {
                    continue;
                }
                foreach ($clocks as $clock) {
                    if (! empty($clock[4])) {
                        continue;
                    }
                    $wall = $date.' '.(int) $clock[1].':'.$clock[2].strtoupper($clock[3]);
                    $at = DateTimeImmutable::createFromFormat('!Y-m-d g:iA', $wall, new DateTimeZone('Africa/Accra'));
                    if ($at && $at > $now) {
                        $times[$at->format('H:i')] = $at;
                    }
                }
            }
            unset($times);
        }
        $rows = [];
        foreach ($byDay as $date => $times) {
            if ($times === []) {
                continue;
            }
            ksort($times);
            $first = reset($times);
            $display = array_map(static fn (DateTimeImmutable $time): string => $time->format('g:i A'), array_values($times));
            $rows[] = [
                'id' => 'silverbird-'.$venue['slug'].'-'.$movie[1].'-'.str_replace('-', '', $date),
                'source_url' => $movieUrl,
                'title' => $title.' showtimes at '.$venue['name'],
                'summary' => 'Official screenings on '.$first->format('j F Y').': '.implode(', ', $display).'. Showtimes may change; confirm with the cinema.',
                'start_date' => $first->format(DATE_ATOM),
                'end_date' => $date,
                'end_time_to_be_confirmed' => true,
                'timezone' => 'Africa/Accra',
                'location_type' => 'venue',
                'venue_name' => $venue['name'],
                'venue_address' => $venue['address'],
                'city' => 'Accra', 'region' => 'Greater Accra', 'country_code' => 'GH',
                'event_status' => 'scheduled',
                'artwork_url' => $posterUrl,
                'external_ticket_url' => 'https://prod-sb.fusionintel.io/',
            ];
        }

        return $rows;
    }
}
