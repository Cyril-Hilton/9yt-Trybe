<?php

namespace App\Services\EventSources;

use DateTimeImmutable;
use DateTimeZone;
use DOMDocument;
use DOMElement;
use DOMXPath;
use RuntimeException;
use Throwable;

/** Official Jequie programme: dated day links plus venue-bound ScreeningEvent JSON-LD. */
final class CineMoonScreenings
{
    public const URL = 'https://cinemooncinemas.com.br/jequie/programacao';
    private const CURSOR = 'events:cine-moon-jequie:day-cursor:v1';
    private const MAX_DAYS = 3;
    private const MAX_ROWS = 48;
    private const ADDRESS = 'Av. Dep. Luiz Eduardo Magalhães, s/n — Golden Mall';
    private const VENUE_ID = 'https://cinemooncinemas.com.br/jequie/programacao#cinema';

    private array $issues = [];

    public function reviewIssues(): array { return $this->issues; }

    public function fetch(array $definition, EventSourceFetcher $fetcher): string
    {
        $this->guard($definition);
        $this->issues = [];
        $deadline = microtime(true) + min(19.0, max(1.0, (float) ($definition['_timeout'] ?? 19)));
        $index = $fetcher->fetch(['url' => self::URL, 'allowed_hosts' => ['cinemooncinemas.com.br'],
            'format' => 'jsonld', '_timeout' => min(6.0, max(.2, $deadline - microtime(true) - 1))]);
        $days = $this->dayLinks($index);
        $offset = ($definition['_dry_run'] ?? false) ? 0 : (int) app(SourceRefreshCheckpoint::class)->get(self::CURSOR, 0);
        $offset %= count($days);
        $pages = [];
        $attempted = 0;
        for ($i = 0; $i < min(self::MAX_DAYS, count($days)); $i++) {
            if ($deadline - microtime(true) < 1.2) break;
            $day = $days[($offset + $i) % count($days)];
            $attempted++;
            try {
                $pages[$day] = $fetcher->fetch(['url' => $day, 'allowed_hosts' => ['cinemooncinemas.com.br'],
                    'format' => 'jsonld', '_timeout' => min(2.8, max(.2, $deadline - microtime(true) - .2))]);
            } catch (Throwable $error) {
                if ($error instanceof SourceProviderCooldown || preg_match('/HTTP (?:429|503)\b/', $error->getMessage())) throw $error;
                $this->issues[] = 'Cine Moon dated programme page unavailable: '.$day;
            }
        }
        if (! ($definition['_dry_run'] ?? false)) {
            app(SourceRefreshCheckpoint::class)->put(self::CURSOR,
                ($offset + max(1, $attempted)) % count($days), now()->addDays(30)->timestamp);
        }
        $fetchIssues = $this->issues;
        $rows = $this->fromPages($index, $pages);
        $this->issues = array_slice(array_merge($fetchIssues, $this->issues), 0, 20);
        if ($rows === []) throw new RuntimeException('No complete future Cine Moon screening survived its official dated programme.');

        return json_encode(['events' => $rows, 'review_issues' => $this->issues], JSON_THROW_ON_ERROR);
    }

    /** A pure join, with no event writes or unreviewed network destinations. */
    public function fromPages(string $index, array $pages, ?DateTimeImmutable $reference = null): array
    {
        $this->issues = [];
        $now = $reference ?? new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $listed = array_fill_keys($this->dayLinks($index, $now), true);
        $rows = [];
        foreach ($pages as $url => $body) {
            if (! is_string($url) || ! isset($listed[$url]) || ! is_string($body)) continue;
            $day = substr($url, -10);
            try {
                $graph = $this->graph($body);
                if (! $this->cinema($graph)) throw new RuntimeException('The official cinema location changed.');
                $movies = $this->movies($graph);
                $screenings = 0;
                foreach ($graph as $node) {
                    if (($node['@type'] ?? null) !== 'ScreeningEvent') continue;
                    $screenings++;
                    try {
                        $row = $this->screening($node, $movies, $day, $now);
                        if ($row !== null) $rows[$row['id']] = $row;
                    } catch (Throwable) {
                        $this->issues[] = 'A Cine Moon screening lacks a matched date, venue, movie or poster: '.$url;
                    }
                    if (count($rows) > self::MAX_ROWS) throw new RuntimeException('The reviewed screening batch limit was exceeded.');
                }
                if ($screenings === 0) throw new RuntimeException('A non-empty official day has no ScreeningEvent records.');
            } catch (Throwable $error) {
                $this->issues[] = 'Cine Moon dated programme needs review: '.$url.' ('.$error->getMessage().')';
            }
        }

        return array_values($rows);
    }

    public function parse(string $body, string $sourceUrl, array $defaults): array
    {
        $this->guard([...$defaults, 'url' => $sourceUrl, 'format' => 'cine-moon-public']);
        $data = json_decode($body, true, 32, JSON_THROW_ON_ERROR);
        if (! is_array($data) || ! is_array($data['events'] ?? null) || ! array_is_list($data['events'])
            || count($data['events']) > self::MAX_ROWS || ! is_array($data['review_issues'] ?? null)) {
            throw new RuntimeException('Cine Moon screening projection is malformed.');
        }
        $this->issues = array_slice(array_filter($data['review_issues'], 'is_string'), 0, 20);
        $seen = [];
        foreach ($data['events'] as $row) {
            if (! is_array($row)) throw new RuntimeException('Cine Moon screening projection has a malformed row.');
            $url = $row['source_url'] ?? null;
            $start = $this->utc($row['start_date'] ?? null);
            $end = $this->utc($row['end_date'] ?? null);
            if (! $this->sessionUrl($url) || $start === null || $end === null
                || $end <= $start || $end > $start->modify('+4 hours')
                || ($row['id'] ?? null) !== $this->id($url, $start) || isset($seen[$row['id']])
                || ! $this->poster($row['artwork_url'] ?? null)
                || ! is_string($row['title'] ?? null) || trim($row['title']) === '' || mb_strlen($row['title']) > 191
                || ($row['venue_name'] ?? null) !== 'Cine Moon' || ($row['venue_address'] ?? null) !== self::ADDRESS
                || ($row['city'] ?? null) !== 'Jequié' || ($row['country_code'] ?? null) !== 'BR'
                || ($row['timezone'] ?? null) !== 'America/Bahia'
                || ($row['event_status'] ?? null) !== 'scheduled'
                || ($row['external_ticket_url'] ?? null) !== null) {
                throw new RuntimeException('Cine Moon projection lost a verified screening.');
            }
            $seen[$row['id']] = true;
        }

        return $data['events'];
    }

    private function dayLinks(string $html, ?DateTimeImmutable $reference = null): array
    {
        if (strlen($html) > EventSourceFetcher::MAX_BYTES || ! class_exists(DOMDocument::class)) {
            throw new RuntimeException('The official Cine Moon programme cannot be read safely.');
        }
        $dom = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        try {
            if (! $dom->loadHTML($html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
                throw new RuntimeException('The Cine Moon programme is malformed.');
            }
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
        $xpath = new DOMXPath($dom);
        if ($xpath->query('//link[@rel="canonical" and @href="'.self::URL.'"]')->length !== 1) {
            throw new RuntimeException('The official Cine Moon programme identity changed.');
        }
        $nodes = $xpath->query('//nav[contains(concat(" ", normalize-space(@class), " "), " pm-days__track ")]//a[contains(concat(" ", normalize-space(@class), " "), " pm-day ")]');
        if ($nodes === false || $nodes->length === 0 || $nodes->length > 15) {
            throw new RuntimeException('The official Cine Moon date navigation changed.');
        }
        $today = ($reference ?? new DateTimeImmutable('now', new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('America/Bahia'))->format('Y-m-d');
        $last = (new DateTimeImmutable($today, new DateTimeZone('America/Bahia')))->modify('+7 days')->format('Y-m-d');
        $days = [];
        foreach ($nodes as $node) {
            if (! $node instanceof DOMElement || str_contains(' '.$node->getAttribute('class').' ', ' is-empty ')) continue;
            $href = $node->getAttribute('href');
            if (! preg_match('~^/jequie/programacao\?data=(20\d{2}-\d{2}-\d{2})$~D', $href, $match)
                || $match[1] < $today || $match[1] > $last
                || ! checkdate((int) substr($match[1], 5, 2), (int) substr($match[1], 8, 2), (int) substr($match[1], 0, 4))) {
                continue;
            }
            $days[self::URL.'?data='.$match[1]] = true;
        }
        if ($days === []) throw new RuntimeException('No upcoming dated Cine Moon programme page has sessions.');

        return array_keys($days);
    }

    private function graph(string $html): array
    {
        if (strlen($html) > EventSourceFetcher::MAX_BYTES
            || ! preg_match('~<script[^>]+type=["\']application/ld\+json["\'][^>]*>(.*?)</script>~is', $html, $match)) {
            throw new RuntimeException('The dated cinema page has no structured programme.');
        }
        $data = json_decode($match[1], true, 32, JSON_THROW_ON_ERROR);
        if (($data['@context'] ?? null) !== 'https://schema.org' || ! is_array($data['@graph'] ?? null)
            || ! array_is_list($data['@graph']) || count($data['@graph']) > 120) {
            throw new RuntimeException('The dated cinema programme has an unexpected graph.');
        }

        return $data['@graph'];
    }

    private function cinema(array $graph): bool
    {
        foreach ($graph as $node) {
            if (! is_array($node) || ($node['@type'] ?? null) !== 'MovieTheater') continue;
            $address = $node['address'] ?? [];
            if (($node['@id'] ?? null) === self::VENUE_ID && ($node['name'] ?? null) === 'Cine Moon'
                && ($address['streetAddress'] ?? null) === self::ADDRESS
                && ($address['addressLocality'] ?? null) === 'Jequié'
                && ($address['addressCountry'] ?? null) === 'BR') return true;
        }

        return false;
    }

    private function movies(array $graph): array
    {
        $movies = [];
        foreach ($graph as $node) {
            if (! is_array($node) || ($node['@type'] ?? null) !== 'ItemList') continue;
            foreach ($node['itemListElement'] ?? [] as $entry) {
                $movie = $entry['item'] ?? [];
                if (($movie['@type'] ?? null) === 'Movie' && $this->movieUrl($movie['url'] ?? null)
                    && ($movie['@id'] ?? null) === $movie['url'].'#filme'
                    && is_string($movie['name'] ?? null) && $this->poster($movie['image'] ?? null)) {
                    $movies[$movie['@id']] = $movie;
                }
            }
        }

        return $movies;
    }

    private function screening(array $node, array $movies, string $day, DateTimeImmutable $now): ?array
    {
        $url = $node['url'] ?? null;
        $movie = $node['workPresented'] ?? [];
        $location = $node['location'] ?? [];
        $address = $location['address'] ?? [];
        $start = $this->local($node['startDate'] ?? null);
        $end = $this->local($node['endDate'] ?? null);
        $title = $node['name'] ?? null;
        $poster = $node['image'] ?? null;
        if (! $this->sessionUrl($url) || ($node['@id'] ?? null) !== $url.'#evento'
            || ! is_array($movie) || ! isset($movies[$movie['@id'] ?? ''])
            || $movies[$movie['@id']]['url'] !== ($movie['url'] ?? null)
            || $movies[$movie['@id']]['image'] !== ($movie['image'] ?? null)
            || $poster !== ($movie['image'] ?? null) || ! $this->poster($poster)
            || ! is_string($title) || trim($title) === '' || mb_strlen($title) > 191
            || ! str_starts_with($title, $movie['name'].' —')
            || $start === null || $end === null || $end <= $start || $end > $start->modify('+4 hours')
            || $start->format('Y-m-d') !== $day || $end->format('Y-m-d') !== $day
            || ($node['eventStatus'] ?? null) !== 'https://schema.org/EventScheduled'
            || ($node['eventAttendanceMode'] ?? null) !== 'https://schema.org/OfflineEventAttendanceMode'
            || ($location['@id'] ?? null) !== self::VENUE_ID || ($location['name'] ?? null) !== 'Cine Moon'
            || ($address['streetAddress'] ?? null) !== self::ADDRESS
            || ($address['addressLocality'] ?? null) !== 'Jequié'
            || ($address['addressCountry'] ?? null) !== 'BR') {
            throw new RuntimeException('The screening lacks matching official cinema, film, date, status or poster.');
        }
        if ($start <= $now || $start > $now->modify('+30 days')) return null;
        $startUtc = $start->setTimezone(new DateTimeZone('UTC'));
        $endUtc = $end->setTimezone(new DateTimeZone('UTC'));

        return ['id' => $this->id($url, $startUtc), 'source_url' => $url, 'title' => $title,
            'start_date' => $startUtc->format('Y-m-d\TH:i:s\Z'),
            'end_date' => $endUtc->format('Y-m-d\TH:i:s\Z'), 'timezone' => 'America/Bahia',
            'location_type' => 'venue', 'venue_name' => 'Cine Moon', 'venue_address' => self::ADDRESS,
            'city' => 'Jequié', 'country_code' => 'BR', 'event_status' => 'scheduled',
            'artwork_url' => $poster, 'external_ticket_url' => null,
            'summary' => $title.' screening at Cine Moon, Golden Mall, Jequié.'];
    }

    private function local(mixed $value): ?DateTimeImmutable
    {
        if (! is_string($value) || ! preg_match('/^20\d\d-\d\d-\d\dT\d\d:\d\d:\d\d-03:00$/D', $value)) return null;
        try { $date = new DateTimeImmutable($value); } catch (Throwable) { return null; }
        $local = $date->setTimezone(new DateTimeZone('America/Bahia'));

        return $local->format('Y-m-d\TH:i:sP') === $value ? $local : null;
    }

    private function utc(mixed $value): ?DateTimeImmutable
    {
        if (! is_string($value) || ! preg_match('/^20\d\d-\d\d-\d\dT\d\d:\d\d:\d\dZ$/D', $value)) return null;
        try { return new DateTimeImmutable($value); } catch (Throwable) { return null; }
    }

    private function id(string $url, DateTimeImmutable $start): string
    {
        return 'cine-moon-'.substr(hash('sha256', $url.'|'.$start->format('Y-m-d\TH:i:s\Z')), 0, 40);
    }

    private function movieUrl(mixed $url): bool
    {
        return is_string($url) && (bool) preg_match('~^https://cinemooncinemas\.com\.br/jequie/filme/\d+/[a-z0-9-]+$~D', $url);
    }

    private function sessionUrl(mixed $url): bool
    {
        return is_string($url) && (bool) preg_match('~^https://cinemooncinemas\.com\.br/sessao/\d+/[a-z0-9-]+$~D', $url);
    }

    private function poster(mixed $url): bool
    {
        return is_string($url) && (bool) preg_match('~^https://cinesis\.s3\.amazonaws\.com/movie-theater/movies/[A-Za-z0-9%._/-]+$~D', $url)
            && EventArtwork::isSpecific($url);
    }

    private function guard(array $definition): void
    {
        if (($definition['url'] ?? null) !== self::URL || ($definition['format'] ?? null) !== 'cine-moon-public'
            || ($definition['default_timezone'] ?? $definition['timezone'] ?? null) !== 'America/Bahia'
            || ($definition['default_country_code'] ?? $definition['country_code'] ?? null) !== 'BR'
            || ($definition['allowed_hosts'] ?? null) !== ['cinemooncinemas.com.br']) {
            throw new RuntimeException('The official Cine Moon programme configuration changed.');
        }
    }
}
