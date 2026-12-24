<?php

namespace App\Services\EventSources;

use DateTimeImmutable;
use DateTimeZone;
use DOMDocument;
use DOMXPath;
use RuntimeException;

/** Only dated, physical music nights on HOTA's own Gold Coast calendar. */
final class HotaMusicCalendar
{
    public const URL = 'https://hota.com.au/events?category=music&page=1';
    public const MAX_PAGES = 5;
    public const MAX_BATCHES = 10;
    private const DETAILS_PER_BATCH = 5;
    private const BASE = 'https://hota.com.au';
    private const ROOMS = ['Outdoor Stage', 'Lakeside Room', 'Theatre 1', 'Basement'];

    private array $issues = [];
    private array $next = [];

    public function reviewIssues(): array { return $this->issues; }
    public function nextPageUrls(): array { return $this->next; }

    public function fetch(array $definition, EventSourceFetcher $fetcher): string
    {
        [$page, $batch] = $this->cursor((string) ($definition['url'] ?? ''));
        if (($definition['allowed_hosts'] ?? null) !== ['hota.com.au']) {
            throw new RuntimeException('The HOTA publisher scope changed.');
        }
        $budget = min(20.0, max(.1, (float) ($definition['_timeout'] ?? 20)));
        if ($budget < 8.0) {
            throw new RuntimeException('The HOTA batch needs at least eight seconds for a safe attempt.');
        }
        $deadline = microtime(true) + $budget;
        $index = $fetcher->fetch([...$definition, 'url' => $this->indexUrl($page),
            'format' => 'jsonld', '_timeout' => min(3.0, max(.2, $deadline - microtime(true)))]);
        [$links, $total] = $this->indexLinks($index, $page);
        $links = array_slice($links, self::DETAILS_PER_BATCH * ($batch - 1), self::DETAILS_PER_BATCH);
        $rows = [];
        $issues = [];
        foreach ($links as $path) {
            if ($deadline - microtime(true) < 1.0) {
                throw new RuntimeException('The bounded HOTA detail pass needs a retry.');
            }
            $url = self::BASE.$path;
            $body = $fetcher->fetch(['url' => $url, 'allowed_hosts' => ['hota.com.au'], 'format' => 'jsonld',
                '_timeout' => min(3.0, max(.2, $deadline - microtime(true) - .3))]);
            try {
                $row = $this->detail($body, $path);
                if ($row !== null) {
                    $rows[] = $row;
                }
            } catch (RuntimeException $exception) {
                if (count($issues) < 20) {
                    $issues[] = $path.': '.$exception->getMessage();
                }
            }
        }
        $next = $this->expectedNext($page, $batch, $total);

        return json_encode(['page' => $page, 'batch' => $batch, 'total' => $total,
            'scanned' => count($links), 'rows' => $rows,
            'issues' => $issues, 'next' => $next], JSON_THROW_ON_ERROR);
    }

    public function parse(string $body, string $sourceUrl, array $defaults): array
    {
        $this->issues = [];
        $this->next = [];
        [$page, $batch] = $this->cursor($sourceUrl);
        if (($defaults['allowed_hosts'] ?? null) !== ['hota.com.au']
            || ($defaults['timezone'] ?? null) !== 'Australia/Brisbane'
            || ($defaults['country_code'] ?? null) !== 'AU'
            || strlen($body) > EventSourceFetcher::MAX_BYTES) {
            throw new RuntimeException('The reviewed HOTA source defaults changed.');
        }
        $data = json_decode($body, true, 32, JSON_THROW_ON_ERROR);
        $rows = $data['rows'] ?? null;
        $issues = $data['issues'] ?? null;
        $total = $data['total'] ?? null;
        $pageItems = is_int($total) ? min(10, max(0, $total - 10 * ($page - 1))) : 0;
        $expectedScanned = min(self::DETAILS_PER_BATCH,
            max(0, $pageItems - self::DETAILS_PER_BATCH * ($batch - 1)));
        if (($data['page'] ?? null) !== $page || ($data['batch'] ?? null) !== $batch
            || ! is_int($total) || $total < 1 || $total > self::MAX_PAGES * 10
            || $expectedScanned < 1 || ($data['scanned'] ?? null) !== $expectedScanned
            || ! is_array($rows) || ! array_is_list($rows) || count($rows) > $expectedScanned
            || ! is_array($issues) || ! array_is_list($issues) || count($issues) > 20) {
            throw new RuntimeException('The bounded HOTA calendar batch changed.');
        }
        $expectedNext = $this->expectedNext($page, $batch, $total);
        if (($data['next'] ?? null) !== $expectedNext) {
            throw new RuntimeException('The HOTA page continuation skipped or changed.');
        }
        $this->issues = array_values(array_filter($issues, 'is_string'));
        $this->next = $expectedNext ? [$expectedNext] : [];

        return $rows;
    }

    /** @return array{0: int, 1: int} */
    private function cursor(string $url): array
    {
        if (! preg_match('~^https://hota\.com\.au/events\?category=music&page=([1-5])(?:#hota-batch-(2))?$~D', $url, $match)) {
            throw new RuntimeException('Only the reviewed HOTA music pages are allowed.');
        }

        return [(int) $match[1], isset($match[2]) ? 2 : 1];
    }

    private function indexUrl(int $page): string
    {
        return self::BASE.'/events?category=music&page='.$page;
    }

    private function expectedNext(int $page, int $batch, int $total): ?string
    {
        $pageItems = min(10, max(0, $total - 10 * ($page - 1)));
        if ($batch === 1 && $pageItems > self::DETAILS_PER_BATCH) {
            return $this->indexUrl($page).'#hota-batch-2';
        }

        return $page * 10 < $total ? $this->indexUrl($page + 1) : null;
    }

    /** @return array{0: array<int, string>, 1: int} */
    private function indexLinks(string $body, int $page): array
    {
        $clean = preg_replace('/<!--.*?-->/s', '', $body) ?? $body;
        if (! preg_match('/Showing\s+([0-9]+)\s*–\s*([0-9]+)\s+of\s+([0-9]+)\s+events/u', $clean, $match)) {
            throw new RuntimeException('The HOTA music listing has no bounded result count.');
        }
        $first = (int) $match[1]; $last = (int) $match[2]; $total = (int) $match[3];
        if ($total < 1 || $total > self::MAX_PAGES * 10 || $first !== 1 + 10 * ($page - 1)
            || $last !== min($total, 10 * $page) || $last < $first) {
            throw new RuntimeException('The HOTA music listing pagination changed.');
        }
        $xpath = $this->html($body);
        $links = [];
        foreach ($xpath->query('//h3/a/@href') as $node) {
            $path = trim((string) $node->nodeValue);
            if (! preg_match('~^/events/[a-z0-9][a-z0-9-]{0,150}$~D', $path)) {
                throw new RuntimeException('A HOTA calendar card links outside the reviewed event path.');
            }
            $links[$path] = true;
        }
        if (count($links) !== $last - $first + 1) {
            throw new RuntimeException('The HOTA music page omitted or repeated event cards.');
        }

        return [array_keys($links), $total];
    }

    private function detail(string $body, string $path): ?array
    {
        if (! str_contains($body, '<link rel="canonical" href="'.self::BASE.$path.'"')) {
            throw new RuntimeException('The official detail canonical changed.');
        }
        $xpath = $this->html($body);
        $title = $this->text($xpath->query('//div[contains(concat(" ", normalize-space(@class), " "), " tn-event-detail ")]//h1[1]')->item(0)?->textContent);
        $item = $xpath->query('//div[contains(concat(" ", normalize-space(@class), " "), " tn-event-detail ")]')->item(0);
        $date = trim((string) $item?->attributes?->getNamedItem('data-tn-item-date')?->nodeValue);
        $itemTitle = trim((string) $item?->attributes?->getNamedItem('data-tn-item-name')?->nodeValue);
        $room = $this->text($xpath->query('//p[normalize-space(.)="Where"]/following-sibling::p[1]')->item(0)?->textContent);
        $address = $this->text($xpath->query('//h3[normalize-space(.)="Location"]/following-sibling::p[1]')->item(0)?->textContent);
        if ($title === '' || mb_strlen($title) > 191 || VerifiedVenueIdentity::name($title) !== VerifiedVenueIdentity::name($itemTitle)
            || ! preg_match('/^20[0-9]{2}-[01][0-9]-[0-3][0-9]$/D', $date)
            || ! in_array($room, self::ROOMS, true)
            || $address !== '135 Bundall Rd, Surfers Paradise, QLD 4217') {
            throw new RuntimeException('The exact date, on-site room or publisher address is unverified.');
        }
        $times = $xpath->query('//p[normalize-space(.)="Times"]/following-sibling::ul[1]//li/a');
        if ($times->length !== 1) {
            throw new RuntimeException('A recurring or untimed announcement needs separate review.');
        }
        $timeNode = $times->item(0);
        $text = $this->text($timeNode?->textContent);
        $ticketPath = trim((string) $timeNode?->attributes?->getNamedItem('href')?->nodeValue);
        if (! preg_match('~^'.preg_quote($path, '~').'/tickets\?performanceId=([1-9][0-9]{0,11})$~D', $ticketPath, $ticket)
            || ! preg_match('/^([A-Z][a-z]+) ([1-9][0-9]?) ([A-Z][a-z]+), ((?:[1-9]|1[0-2]):[0-5][0-9]) (am|pm)\s*→?$/D', $text, $when)) {
            throw new RuntimeException('The venue did not announce a complete, local ticket time.');
        }
        $zone = new DateTimeZone('Australia/Brisbane');
        $year = substr($date, 0, 4);
        $start = DateTimeImmutable::createFromFormat('!l j F Y g:i a',
            $when[1].' '.$when[2].' '.$when[3].' '.$year.' '.$when[4].' '.$when[5], $zone);
        if (! $start || $start->format('Y-m-d') !== $date || $start->format('l') !== $when[1]
            || $start->format('j F g:i a') !== $when[2].' '.$when[3].' '.$when[4].' '.$when[5]) {
            throw new RuntimeException('The displayed show time conflicts with the published show date.');
        }
        if ($start->getTimestamp() <= time() || $start->getTimestamp() > time() + 1095 * 86400) {
            return null;
        }
        $image = trim((string) $xpath->query('//div[contains(concat(" ", normalize-space(@class), " "), " tn-event-detail ")]/section[1]//img/@src')->item(0)?->nodeValue);
        if (str_starts_with($image, '/')) {
            $image = self::BASE.$image;
        }
        $imagePath = (string) parse_url($image, PHP_URL_PATH);
        if (strtolower((string) parse_url($image, PHP_URL_HOST)) !== 'hota.com.au'
            || ! preg_match('~^/(?:api/img|uploads)/[a-zA-Z0-9_./%-]+\.(?:jpe?g|png|webp)$~iD', $imagePath)
            || ! EventArtwork::isSpecific($image)) {
            throw new RuntimeException('The show has no specific first-party artwork.');
        }
        $url = self::BASE.$path;

        return [
            'id' => 'hota-music-'.$ticket[1], 'source_url' => $url, 'title' => $title,
            'start_date' => $start->format('Y-m-d\TH:i:sP'),
            'end_date' => $start->format('Y-m-d'), 'end_time_to_be_confirmed' => true,
            'timezone' => 'Australia/Brisbane', 'location_type' => 'venue',
            'venue_name' => 'HOTA - Home of the Arts', 'venue_address' => $address,
            'venue_latitude' => -28.0015, 'venue_longitude' => 153.416,
            'city' => 'Gold Coast', 'region' => 'Queensland', 'country_code' => 'AU',
            'external_ticket_url' => $url, 'artwork_url' => $image,
        ];
    }

    private function html(string $body): DOMXPath
    {
        $previous = libxml_use_internal_errors(true);
        try {
            $dom = new DOMDocument;
            if (! $dom->loadHTML('<?xml encoding="UTF-8">'.$body,
                LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
                throw new RuntimeException('The official HOTA page is unreadable.');
            }

            return new DOMXPath($dom);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    private function text(?string $value): string
    {
        return trim(preg_replace('/\s+/u', ' ', html_entity_decode((string) $value, ENT_QUOTES | ENT_HTML5, 'UTF-8')) ?? '');
    }
}
