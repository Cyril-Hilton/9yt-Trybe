<?php

namespace App\Services\EventSources;

use DateTimeImmutable;
use DateTimeZone;
use DOMDocument;
use DOMElement;
use DOMXPath;
use RuntimeException;

/** Cinesala's dated weekly film programme, without extrapolating ticket links. */
final class CinesalaProgramme
{
    public const URL = 'https://www.cinesala.com.br/em-cartaz/';
    private const ADDRESS = 'Rua Fradique Coutinho, 361, São Paulo, SP, Brazil';
    private const ZONE = 'America/Sao_Paulo';
    private const IMAGE_PREFIX = 'https://images.squarespace-cdn.com/content/v1/540e5d44e4b03111c0805763/';
    private array $issues = [];

    public function reviewIssues(): array { return $this->issues; }

    public function fetch(array $definition, EventSourceFetcher $fetcher): string
    {
        $this->guard($definition['url'] ?? '', [
            'timezone' => $definition['default_timezone'] ?? null,
            'country_code' => $definition['default_country_code'] ?? null,
            'city' => $definition['default_city'] ?? null,
            'venue_name' => $definition['default_venue_name'] ?? null,
            'allowed_hosts' => $definition['allowed_hosts'] ?? null,
            'verified_venue_identity' => $definition['verified_venue_identity'] ?? null,
        ]);
        $html = $fetcher->fetch(['url' => self::URL, 'format' => 'jsonld',
            'allowed_hosts' => ['www.cinesala.com.br'], '_timeout' => min(8.0, max(.1, (float) ($definition['_timeout'] ?? 8)))]);
        $rows = $this->fromHtml($html);
        if (count($rows) < 2) throw new RuntimeException('Cinesala has fewer than two complete future screenings.');

        return json_encode(['events' => $rows, 'review_issues' => $this->issues], JSON_THROW_ON_ERROR);
    }

    public function fromHtml(string $html, ?DateTimeImmutable $reference = null): array
    {
        $this->issues = [];
        // Squarespace publishes a separate JSON-LD venue claim on the same
        // first-party page. No candidate name, location or remote poster is
        // trusted if that claim changes.
        preg_match_all('~<script\b[^>]*\btype=["\']application/ld\+json["\'][^>]*>(.*?)</script>~is', $html, $matches);
        $venueVerified = false;
        foreach ($matches[1] as $json) {
            $venue = json_decode($json, true);
            if (is_array($venue) && ($venue['name'] ?? null) === 'CINESALA'
                && str_contains((string) ($venue['address'] ?? ''), 'Rua Fradique Coutinho, 361')
                && str_contains((string) ($venue['address'] ?? ''), 'Brazil')) $venueVerified = true;
        }
        if (! $venueVerified) {
            throw new RuntimeException('The official Cinesala venue claim changed.');
        }
        $zone = new DateTimeZone(self::ZONE);
        $now = ($reference ?? new DateTimeImmutable('now', $zone))->setTimezone($zone);
        $xp = $this->xpath($html);
        $window = null;
        $rows = [];
        foreach ($xp->query('//h1|//h2') as $heading) {
            if (! $heading instanceof DOMElement) continue;
            $label = trim(preg_replace('/\s+/u', ' ', $heading->textContent));
            if ($heading->tagName === 'h1') {
                $window = $this->window($label, $now);
                continue;
            }
            if ($window === null || ! preg_match('/^(.{2,160})\s+-\s+(\d{1,2})h(\d{0,2})(\*)?$/uD', $label, $parts)) continue;
            $row = $xp->query('ancestor::div[contains(concat(" ", normalize-space(@class), " "), " row ")][1]', $heading)->item(0);
            if (! $row) { $this->issue('A film time is not bound to a programme row.'); continue; }
            $poster = trim((string) $xp->evaluate('string(.//img[@data-src][1]/@data-src)', $row));
            if (! $this->poster($poster) || parse_url($poster, PHP_URL_QUERY) !== null) {
                $this->issue('A dated film lacks a specific official poster.'); continue;
            }
            // Squarespace serves the same first-party poster at a bounded
            // display width. An original PNG on this feed exceeds 4 MB.
            $poster .= '?format=750w';
            $rowText = preg_replace('/\s+/u', ' ', $row->textContent);
            $exceptions = [];
            preg_match_all('/Dia\s+(\d{1,2})\/(\d{1,2})\s*,?\s*n[aã]o\s+haver[aá]\s+sess[aã]o/iu', $rowText, $excluded, PREG_SET_ORDER);
            foreach ($excluded as $excludedDate) $exceptions[sprintf('%02d-%02d', $excludedDate[2], $excludedDate[1])] = true;
            if (! empty($parts[4]) && $exceptions === []) {
                $this->issue('A starred showtime has an unknown exception.');
                continue;
            }
            $hour = (int) $parts[2];
            $minute = $parts[3] === '' ? 0 : (int) $parts[3];
            if ($hour > 23 || $minute > 59) { $this->issue('An invalid showtime was held.'); continue; }
            $title = trim($parts[1]);
            for ($date = $window['start']; $date <= $window['end']; $date = $date->modify('+1 day')) {
                if (isset($exceptions[$date->format('m-d')])) continue;
                $start = DateTimeImmutable::createFromFormat('!Y-m-d H:i', $date->format('Y-m-d').' '.sprintf('%02d:%02d', $hour, $minute), $zone);
                if (! $start || $start <= $now || $start > $now->modify('+90 days')) continue;
                $id = 'cinesala-'.substr(hash('sha256', mb_strtolower($title).'|'.$start->format(DATE_ATOM)), 0, 32);
                $rows[$id] = [
                    'id' => $id, 'source_url' => self::URL, 'title' => $title,
                    'summary' => 'Film screening at Cinesala in São Paulo.',
                    'start_date' => $start->format(DATE_ATOM), 'end_date' => $date->format('Y-m-d'),
                    'end_time_to_be_confirmed' => true, 'timezone' => self::ZONE,
                    'location_type' => 'venue', 'venue_name' => 'Cinesala',
                    'venue_address' => self::ADDRESS, 'city' => 'São Paulo', 'country_code' => 'BR',
                    'venue_latitude' => -23.5636173, 'venue_longitude' => -46.6863586,
                    'event_status' => 'scheduled', 'artwork_url' => $poster,
                    'external_ticket_url' => self::URL,
                ];
            }
        }
        $rows = array_values($rows);
        usort($rows, static fn ($a, $b) => [$a['start_date'], $a['id']] <=> [$b['start_date'], $b['id']]);
        if (count($rows) > 80) { $this->issue('Screenings beyond the first 80 were held.'); $rows = array_slice($rows, 0, 80); }

        return $rows;
    }

    public function parse(string $body, string $sourceUrl, array $defaults): array
    {
        $this->guard($sourceUrl, $defaults);
        $data = json_decode($body, true, 24, JSON_THROW_ON_ERROR);
        if (! is_array($data) || ! is_array($data['events'] ?? null) || ! array_is_list($data['events'])
            || count($data['events']) < 2 || count($data['events']) > 80 || ! is_array($data['review_issues'] ?? null)) {
            throw new RuntimeException('The Cinesala programme projection changed.');
        }
        $this->issues = array_slice(array_values(array_filter($data['review_issues'], 'is_string')), 0, 20);
        $seen = [];
        foreach ($data['events'] as $row) {
            $title = $row['title'] ?? null;
            $dateText = $row['start_date'] ?? null;
            $start = is_string($dateText) ? DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:sP', $dateText) : false;
            $local = $start ? $start->setTimezone(new DateTimeZone(self::ZONE)) : null;
            $id = $row['id'] ?? null;
            if (! is_string($title) || trim($title) === '' || mb_strlen($title) > 160 || ! $local
                || $local->format(DATE_ATOM) !== $dateText
                || ! is_string($id) || isset($seen[$id])
                || $id !== 'cinesala-'.substr(hash('sha256', mb_strtolower($title).'|'.$dateText), 0, 32)
                || ($row['end_date'] ?? null) !== $local->format('Y-m-d')
                || ($row['end_time_to_be_confirmed'] ?? null) !== true
                || ($row['timezone'] ?? null) !== self::ZONE || ($row['country_code'] ?? null) !== 'BR'
                || ($row['city'] ?? null) !== 'São Paulo' || ($row['venue_name'] ?? null) !== 'Cinesala'
                || ($row['venue_address'] ?? null) !== self::ADDRESS
                || ($row['venue_latitude'] ?? null) !== -23.5636173
                || ($row['venue_longitude'] ?? null) !== -46.6863586
                || ($row['source_url'] ?? null) !== self::URL
                || ($row['external_ticket_url'] ?? null) !== self::URL
                || ! $this->poster($row['artwork_url'] ?? null)) {
                throw new RuntimeException('A Cinesala screening lost its reviewed date, identity or poster.');
            }
            $seen[$id] = true;
        }

        return $data['events'];
    }

    private function window(string $heading, DateTimeImmutable $now): ?array
    {
        $months = ['janeiro' => 1, 'fevereiro' => 2, 'março' => 3, 'abril' => 4, 'maio' => 5, 'junho' => 6,
            'julho' => 7, 'agosto' => 8, 'setembro' => 9, 'outubro' => 10, 'novembro' => 11, 'dezembro' => 12];
        if (! preg_match('/^filmes em cartaz de\s+(\d{1,2})\s+a\s+(\d{1,2})\s+de\s+(janeiro|fevereiro|março|abril|maio|junho|julho|agosto|setembro|outubro|novembro|dezembro)$/iuD', $heading, $parts)) return null;
        $month = $months[mb_strtolower($parts[3])] ?? null;
        if (! $month || (int) $parts[2] < (int) $parts[1] || (int) $parts[2] - (int) $parts[1] > 6) return null;
        $year = (int) $now->format('Y') + ($month < (int) $now->format('n') - 6 ? 1 : 0);
        if (! checkdate($month, (int) $parts[1], $year) || ! checkdate($month, (int) $parts[2], $year)) return null;
        $zone = new DateTimeZone(self::ZONE);
        $start = new DateTimeImmutable(sprintf('%04d-%02d-%02d', $year, $month, $parts[1]), $zone);
        $end = new DateTimeImmutable(sprintf('%04d-%02d-%02d', $year, $month, $parts[2]), $zone);
        if ($end < $now->modify('-1 day') || $start > $now->modify('+90 days')) return null;

        return ['start' => $start, 'end' => $end];
    }

    private function poster(mixed $url): bool
    {
        return is_string($url) && str_starts_with($url, self::IMAGE_PREFIX)
            && in_array(parse_url($url, PHP_URL_QUERY), [null, 'format=750w'], true)
            && preg_match('~\.(?:jpe?g|png|webp)$~iD', parse_url($url, PHP_URL_PATH) ?: '')
            && EventArtwork::isSpecific($url);
    }

    private function guard(string $url, array $defaults): void
    {
        $identity = $defaults['verified_venue_identity'] ?? null;
        if ($url !== self::URL || ($defaults['timezone'] ?? null) !== self::ZONE
            || ($defaults['country_code'] ?? null) !== 'BR' || ($defaults['city'] ?? null) !== 'São Paulo'
            || ($defaults['venue_name'] ?? null) !== 'Cinesala'
            || ($defaults['allowed_hosts'] ?? null) !== ['www.cinesala.com.br']
            || ! is_array($identity) || ($identity['name'] ?? null) !== 'Cinesala'
            || ($identity['venue_address'] ?? null) !== self::ADDRESS
            || ($identity['latitude'] ?? null) !== -23.5636173
            || ($identity['longitude'] ?? null) !== -46.6863586) {
            throw new RuntimeException('Cinesala requires the reviewed official programme and venue identity.');
        }
    }

    private function xpath(string $html): DOMXPath
    {
        $dom = new DOMDocument;
        $old = libxml_use_internal_errors(true);
        try {
            if (! $dom->loadHTML('<?xml encoding="UTF-8">'.$html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING))
                throw new RuntimeException('The official Cinesala page could not be read.');
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($old);
        }

        return new DOMXPath($dom);
    }

    private function issue(string $message): void
    {
        if (count($this->issues) < 20 && ! in_array($message, $this->issues, true)) $this->issues[] = $message;
    }
}
