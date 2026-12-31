<?php

namespace App\Services\EventSources;

use DateTimeImmutable;
use DateTimeZone;
use DOMDocument;
use DOMXPath;
use RuntimeException;

/** Dated, venue-bound showings embedded in a cinema's own public programme. */
final class CineamoCalendar
{
    private array $issues = [];

    public function reviewIssues(): array { return $this->issues; }

    public function parse(string $body, string $sourceUrl, array $defaults): array
    {
        $this->issues = [];
        $host = strtolower((string) parse_url($sourceUrl, PHP_URL_HOST));
        $identity = $defaults['verified_venue_identity'] ?? null;
        $cinemaId = $defaults['cineamo_cinema_id'] ?? null;
        if (! preg_match('~^https://[a-z0-9.-]+/de/programm$~D', $sourceUrl)
            || ($defaults['allowed_hosts'] ?? null) !== [$host]
            || ($defaults['timezone'] ?? null) !== 'Europe/Berlin'
            || ($defaults['country_code'] ?? null) !== 'DE'
            || ! is_array($identity) || ($identity['country_code'] ?? null) !== 'DE'
            || ($identity['name'] ?? null) !== ($defaults['venue_name'] ?? null)
            || ! is_numeric($identity['latitude'] ?? null) || ! is_numeric($identity['longitude'] ?? null)
            || ! is_int($cinemaId) || $cinemaId < 1) {
            throw new RuntimeException('Cineamo requires a reviewed official cinema and programme.');
        }
        $dom = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        try {
            if (! $dom->loadHTML('<?xml encoding="UTF-8">'.$body, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
                throw new RuntimeException('The official cinema programme could not be read.');
            }
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
        $xpath = new DOMXPath($dom);
        $place = null;
        foreach ($xpath->query('//script[@type="application/ld+json"]') as $node) {
            $data = json_decode($node->textContent, true, 24);
            foreach ((array) ($data['@graph'] ?? []) as $item) {
                if (is_array($item) && ($item['@type'] ?? null) === 'MovieTheater') {
                    $place = $item;
                    break 2;
                }
            }
        }
        if (! is_array($place) || ($place['url'] ?? null) !== 'https://'.$host
            || VerifiedVenueIdentity::name((string) ($place['name'] ?? ''))
                !== VerifiedVenueIdentity::name($identity['name'])
            || strtoupper((string) ($place['address']['addressCountry'] ?? '')) !== 'DE'
            || ! is_string($place['address']['streetAddress'] ?? null)
            || ! is_string($place['address']['postalCode'] ?? null)
            || ! is_string($place['address']['addressLocality'] ?? null)
            || ! is_numeric($place['geo']['latitude'] ?? null)
            || ! is_numeric($place['geo']['longitude'] ?? null)
            || VerifiedVenueIdentity::distance((float) $place['geo']['latitude'],
                (float) $place['geo']['longitude'], (float) $identity['latitude'],
                (float) $identity['longitude']) > .5
            || VerifiedVenueIdentity::name((string) $place['address']['addressLocality'])
                !== VerifiedVenueIdentity::name((string) ($defaults['city'] ?? ''))) {
            throw new RuntimeException('The official cinema name, address or coordinates no longer match its independent venue claim.');
        }
        $contents = [];
        $showings = [];
        foreach ($xpath->query('//script[starts-with(normalize-space(text()), "self.__next_f.push(")]') as $node) {
            $script = trim((string) $node->textContent);
            if (! str_ends_with($script, ')')) continue;
            $packet = json_decode(substr($script, strlen('self.__next_f.push('), -1), true, 32);
            if (! is_array($packet) || ! is_string($packet[1] ?? null)) continue;
            foreach ($this->arrayAt($packet[1], 'allContents') as $content) {
                if (is_array($content) && is_int($content['id'] ?? null)) {
                    $contents[$content['id']] = $content;
                }
            }
            foreach ($this->arrayAt($packet[1], 'initialShowings') as $showing) {
                if (is_array($showing)) $showings[] = $showing;
            }
        }
        if ($contents === [] || $showings === [] || count($showings) > 500) {
            throw new RuntimeException('The official cinema showtime projection is missing or unbounded.');
        }
        $rows = [];
        $zone = new DateTimeZone('Europe/Berlin');
        $now = new DateTimeImmutable('now', $zone);
        $address = trim($place['address']['streetAddress']).', '
            .trim($place['address']['postalCode']).' '.trim($place['address']['addressLocality']).', Germany';
        foreach ($showings as $showing) {
            $contentId = $showing['contentId'] ?? null;
            $showingId = $showing['id'] ?? null;
            $content = is_int($contentId) ? ($contents[$contentId] ?? null) : null;
            $instant = $showing['startDatetime'] ?? null;
            $date = is_string($instant) && preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/D', $instant)
                ? DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s\Z', $instant, new DateTimeZone('UTC')) : false;
            $poster = is_array($content) ? ($content['posterImage'] ?? null) : null;
            $title = is_array($content) ? trim((string) ($content['title'] ?? '')) : '';
            if (! is_int($showingId) || $showingId < 1 || ! is_int($contentId) || $contentId < 1
                || (int) ($showing['cinemaId'] ?? 0) !== $cinemaId
                || ($showing['state'] ?? null) !== 'scheduled' || ! $date || $date <= $now
                || $title === '' || mb_strlen($title) > 191
                || ! is_string($poster) || ! preg_match('~^https://(?:image\.tmdb\.org/t/p/original/[^?#]+\.(?:jpe?g|png|webp)|cdn\.cineamo\.com/(?:content-poster-image|movie-customization-poster-image)/[a-f0-9-]{36})$~iD', $poster)
                || ! EventArtwork::isSpecific($poster)) {
                $this->issue('An incomplete or conflicting cinema showing was held.');
                continue;
            }
            $local = $date->setTimezone($zone);
            $url = 'https://'.$host.'/de/programm/'.$contentId.'/'.$showingId;
            $rows[$showingId] = [
                'id' => 'cineamo-'.$cinemaId.'-'.$showingId,
                'source_url' => $url, 'title' => $title,
                'summary' => 'Screening at '.$identity['name'].' in '.$defaults['city'].'.',
                'start_date' => $local->format(DATE_ATOM), 'end_date' => $local->format('Y-m-d'),
                'end_time_to_be_confirmed' => true, 'timezone' => 'Europe/Berlin',
                'location_type' => 'venue', 'venue_name' => $identity['name'],
                'venue_address' => $address, 'city' => $defaults['city'], 'country_code' => 'DE',
                'venue_latitude' => (float) $place['geo']['latitude'],
                'venue_longitude' => (float) $place['geo']['longitude'],
                'event_status' => 'scheduled', 'artwork_url' => $poster,
                'external_ticket_url' => $url,
            ];
        }
        if (count($rows) < 2) {
            throw new RuntimeException('Fewer than two complete future cinema showings survived review.');
        }

        return array_values($rows);
    }

    /** Decode only the named JSON array from a bounded first-party RSC packet. */
    private function arrayAt(string $packet, string $key): array
    {
        $position = strpos($packet, '"'.$key.'":[');
        if ($position === false) return [];
        $start = strpos($packet, '[', $position);
        $depth = 0;
        $quoted = false;
        $escaped = false;
        for ($i = $start, $length = strlen($packet); $i < $length; $i++) {
            $char = $packet[$i];
            if ($quoted) {
                if ($escaped) $escaped = false;
                elseif ($char === '\\') $escaped = true;
                elseif ($char === '"') $quoted = false;
            } elseif ($char === '"') {
                $quoted = true;
            } elseif ($char === '[') {
                $depth++;
            } elseif ($char === ']' && --$depth === 0) {
                $data = json_decode(substr($packet, $start, $i - $start + 1), true, 32);
                return is_array($data) && array_is_list($data) ? $data : [];
            }
        }

        return [];
    }

    private function issue(string $reason): void
    {
        if (count($this->issues) < 20) $this->issues[] = $reason;
    }
}
