<?php

namespace App\Services\EventSources;

use DateTimeImmutable;
use DateTimeZone;
use DOMDocument;
use DOMElement;
use DOMXPath;
use RuntimeException;
use Throwable;

/** Exact, venue-bound performances from the Auditorio Nacional's own public sitemap and show pages. */
final class AuditorioNacionalCalendar
{
    public const URL = 'https://www.auditorio.com.mx/sitemap.xml';
    public const MAX_BATCHES = 20;
    private const BASE = 'https://www.auditorio.com.mx/';
    private const ADDRESS = 'Avenida Paseo de la Reforma 50, Polanco, V Sección, 11560 Ciudad de México, CDMX, Mexico';
    private const PER_BATCH = 4;
    private const MONTHS = ['enero' => 1, 'febrero' => 2, 'marzo' => 3, 'abril' => 4, 'mayo' => 5,
        'junio' => 6, 'julio' => 7, 'agosto' => 8, 'septiembre' => 9, 'octubre' => 10,
        'noviembre' => 11, 'diciembre' => 12];

    private array $issues = [];
    private array $next = [];

    public function reviewIssues(): array { return $this->issues; }
    public function nextPageUrls(): array { return $this->next; }

    public function fetch(array $definition, EventSourceFetcher $fetcher): string
    {
        $batch = $this->batch((string) ($definition['url'] ?? ''));
        if (($definition['allowed_hosts'] ?? null) !== ['www.auditorio.com.mx']) {
            throw new RuntimeException('The Auditorio publisher scope changed.');
        }
        $budget = min(20.0, max(.1, (float) ($definition['_timeout'] ?? 20)));
        if ($budget < 7.5) {
            throw new RuntimeException('The Auditorio batch needs at least eight seconds for a safe attempt.');
        }
        $deadline = microtime(true) + $budget;
        $sitemap = $fetcher->fetch(['url' => self::URL, 'allowed_hosts' => ['www.auditorio.com.mx'],
            'format' => 'jsonld', '_timeout' => min(3.0, max(.2, $deadline - microtime(true) - .4))]);
        $links = $this->links($sitemap);
        $total = count($links);
        $subset = array_slice($links, self::PER_BATCH * ($batch - 1), self::PER_BATCH);
        if ($subset === []) {
            throw new RuntimeException('The Auditorio sitemap no longer has this reviewed batch.');
        }
        $rows = []; $issues = [];
        foreach ($subset as $url) {
            if ($deadline - microtime(true) < 1.0) {
                throw new RuntimeException('The bounded Auditorio detail pass needs a retry.');
            }
            try {
                $body = $fetcher->fetch(['url' => $url, 'allowed_hosts' => ['www.auditorio.com.mx'],
                    'format' => 'jsonld', '_timeout' => min(2.4, max(.2, $deadline - microtime(true) - .3))]);
                $found = $this->detail($body, $url);
                if ($found === []) {
                    $issues[] = parse_url($url, PHP_URL_PATH).': Incomplete, offsite, untimed or conflicting performance.';
                }
                array_push($rows, ...$found);
            } catch (SourceProviderCooldown $exception) {
                throw $exception;
            } catch (Throwable $exception) {
                if (preg_match('/HTTP (?:429|503)\b/', $exception->getMessage())) throw $exception;
                $issues[] = parse_url($url, PHP_URL_PATH).': Official detail unavailable or unreviewed.';
            }
        }
        return json_encode(['batch' => $batch, 'total' => $total, 'scanned' => count($subset),
            'rows' => $rows, 'issues' => array_slice($issues, 0, 20),
            'next' => $this->expectedNext($batch, $total)], JSON_THROW_ON_ERROR);
    }

    public function parse(string $body, string $sourceUrl, array $defaults): array
    {
        $this->issues = []; $this->next = [];
        $batch = $this->batch($sourceUrl);
        if (($defaults['allowed_hosts'] ?? null) !== ['www.auditorio.com.mx']
            || ($defaults['timezone'] ?? null) !== 'America/Mexico_City'
            || ($defaults['country_code'] ?? null) !== 'MX'
            || strlen($body) > EventSourceFetcher::MAX_BYTES) {
            throw new RuntimeException('The reviewed Auditorio source defaults changed.');
        }
        $data = json_decode($body, true, 32, JSON_THROW_ON_ERROR);
        $total = $data['total'] ?? null;
        $expectedScanned = is_int($total) ? min(self::PER_BATCH, max(0, $total - self::PER_BATCH * ($batch - 1))) : 0;
        if (($data['batch'] ?? null) !== $batch || ! is_int($total) || $total < 1
            || $total > self::MAX_BATCHES * self::PER_BATCH || $expectedScanned < 1
            || ($data['scanned'] ?? null) !== $expectedScanned
            || ! is_array($data['rows'] ?? null) || ! array_is_list($data['rows'])
            || count($data['rows']) > self::PER_BATCH * 10
            || ! is_array($data['issues'] ?? null) || ! array_is_list($data['issues'])
            || count($data['issues']) > 20 || ($data['next'] ?? null) !== $this->expectedNext($batch, $total)) {
            throw new RuntimeException('The bounded Auditorio batch changed or skipped a continuation.');
        }
        $seen = [];
        foreach ($data['rows'] as $row) {
            $url = is_array($row) ? ($row['source_url'] ?? '') : '';
            $when = is_array($row) ? ($row['start_date'] ?? '') : '';
            $art = is_array($row) ? ($row['artwork_url'] ?? '') : '';
            $start = is_string($when) ? DateTimeImmutable::createFromFormat(DATE_ATOM, $when) : false;
            $id = $start ? $this->id($url, $start) : '';
            if (! is_array($row) || ! $this->detailUrl($url) || ! $this->artwork($art)
                || ($row['id'] ?? null) !== $id || isset($seen[$id]) || ! $start
                || ($row['venue_name'] ?? null) !== 'Auditorio Nacional'
                || ($row['venue_address'] ?? null) !== self::ADDRESS
                || ($row['city'] ?? null) !== 'Mexico City' || ($row['country_code'] ?? null) !== 'MX'
                || ($row['timezone'] ?? null) !== 'America/Mexico_City'
                || ! in_array($row['external_ticket_url'] ?? null, [null, $url], true)) {
                throw new RuntimeException('An Auditorio projection lost its reviewed performance or venue.');
            }
            $seen[$id] = true;
        }
        $this->issues = array_values(array_filter($data['issues'], 'is_string'));
        $this->next = $data['next'] ? [$data['next']] : [];
        return $data['rows'];
    }

    /** Pure detail-page proof; no listing is created from a sitemap URL alone. */
    public function detail(string $body, string $url, ?DateTimeImmutable $reference = null): array
    {
        if (! $this->detailUrl($url) || strlen($body) > EventSourceFetcher::MAX_BYTES) {
            throw new RuntimeException('Unreviewed Auditorio detail URL or oversized page.');
        }
        $xp = $this->document($body);
        $title = $this->plain($xp->evaluate('string(//section[contains(@class,"info-evento")]//h2[contains(@class,"titulo")])'));
        $hero = $this->plain($xp->evaluate('string(//h1[@itemprop="name"])'));
        $venue = $this->plain($xp->evaluate('string(//section[contains(@class,"info-evento")]//div[contains(@class,"evento-location")]/p[@itemprop="name"])'));
        $subtitle = $this->plain($xp->evaluate('string(//section[contains(@class,"info-evento")]//h3[contains(@class,"subtitulo")])'));
        $ogUrl = $this->plain($xp->evaluate('string(//head/meta[@property="og:url"]/@content)'));
        $image = $this->plain($xp->evaluate('string(//head/meta[@property="og:image"]/@content)'));
        $ld = $this->plain($xp->evaluate('string(//head/script[@type="application/ld+json"])'));
        $artwork = $this->artworkUrl($image);
        if ($title === '' || mb_strlen($title) > 191 || $hero !== $title || $venue !== 'Auditorio Nacional'
            || $ogUrl !== $url || ! str_contains($ld, 'Paseo de la Reforma 50')
            || ! str_contains($ld, '"addressCountry": "MX"') || $artwork === null
            || preg_match('/(?:cancelad[oa]|pospuest[oa]|reprogramad[oa]|transmisi[oó]n en vivo desde el met)/iu', $title.' '.$subtitle)) {
            return [];
        }
        $zone = new DateTimeZone('America/Mexico_City');
        $now = ($reference ?? new DateTimeImmutable('now', $zone))->setTimezone($zone);
        $horizon = $now->modify('+'.AnnouncedEventHorizon::days().' days');
        $yearMonth = $this->urlYearMonth($url);
        $rows = [];
        foreach ($xp->query('//section[contains(@class,"info-evento")]//ul[contains(@class,"lista-fecha")]/li[@itemprop="startDate"]') as $li) {
            if (! $li instanceof DOMElement) continue;
            $machine = $li->getAttribute('content');
            $clock = $li->getAttribute('data-hora');
            $printDate = mb_strtolower($this->plain($xp->evaluate('string(.//p[contains(@class,"fecha")])', $li)));
            $printTime = $this->plain($xp->evaluate('string(.//p[contains(@class,"hora")])', $li));
            $calendar = $this->plain($xp->evaluate('string(.//a[contains(@class,"btn-agendar")]/@href)', $li));
            if (! preg_match('/^([0-3]?\d) de ([a-zñé]+)$/u', $printDate, $parts)
                || ! isset(self::MONTHS[$parts[2]])
                || self::MONTHS[$parts[2]] !== $yearMonth[1]
                || ! preg_match('/^([01]?\d|2[0-3]):([0-5]\d)$/D', $clock, $time)
                || ! preg_match('/^'.preg_quote($clock, '/').' h\.$/D', $printTime)
                || ! preg_match('/^20\d{2}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D', $machine)) continue;
            $wall = sprintf('%04d-%02d-%02d %02d:%02d:00', $yearMonth[0], $yearMonth[1], (int) $parts[1], (int) $time[1], (int) $time[2]);
            $start = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $wall, $zone);
            // The publisher consistently labels its two-hour end as startDate.
            // Require both the printed clock and its own calendar link to agree on the actual start.
            if (! $start || $start->format('Y-m-d H:i:s') !== $wall || $start <= $now || $start > $horizon
                || $start->modify('+2 hours')->format('Y-m-d H:i:s') !== $machine
                || ! str_starts_with($calendar, 'https://calendar.google.com/calendar/r/eventedit?')) continue;
            parse_str((string) parse_url($calendar, PHP_URL_QUERY), $query);
            $dates = (string) ($query['dates'] ?? '');
            $location = (string) ($query['location'] ?? '');
            if (! str_starts_with($dates, $start->format('Ymd\THis').'/')
                || ! str_contains($location, 'Auditorio Nacional')
                || ! str_contains($location, 'Paseo de la Reforma 50')) continue;
            $rows[] = [
                'id' => $this->id($url, $start), 'source_url' => $url, 'title' => $title,
                'start_date' => $start->format(DATE_ATOM), 'end_date' => $start->format('Y-m-d'),
                'end_time_to_be_confirmed' => true, 'timezone' => 'America/Mexico_City',
                'location_type' => 'venue', 'venue_name' => 'Auditorio Nacional',
                'venue_address' => self::ADDRESS, 'city' => 'Mexico City', 'region' => 'CDMX',
                'country_code' => 'MX', 'event_status' => 'scheduled', 'artwork_url' => $artwork,
                'external_ticket_url' => $xp->query('//section[contains(@class,"info-evento")]//a[contains(.,"Compra tus boletos")]')?->length ? $url : null,
            ];
        }
        return $rows;
    }

    private function links(string $xml): array
    {
        if (strlen($xml) > EventSourceFetcher::MAX_BYTES) throw new RuntimeException('Auditorio sitemap too large.');
        $previous = libxml_use_internal_errors(true);
        try {
            $dom = new DOMDocument;
            if (! $dom->loadXML($xml, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
                throw new RuntimeException('Auditorio sitemap is invalid XML.');
            }
            $xp = new DOMXPath($dom); $links = [];
            $today = new DateTimeImmutable('now', new DateTimeZone('America/Mexico_City'));
            $currentYear = (int) $today->format('Y');
            $currentMonth = (int) $today->format('n');
            foreach ($xp->query('//*[local-name()="loc"]') as $loc) {
                $url = trim($loc->textContent);
                if (! $this->detailUrl($url)) continue;
                [$year, $month] = $this->urlYearMonth($url);
                if ($year < $currentYear || $year > $currentYear + 2
                    || ($year === $currentYear && $month < $currentMonth)) continue;
                $links[$url] = $url;
            }
            if ($links === [] || count($links) > self::MAX_BATCHES * self::PER_BATCH) {
                throw new RuntimeException('Auditorio sitemap has no bounded reviewed show-page set.');
            }
            return array_values($links);
        } finally {
            libxml_clear_errors(); libxml_use_internal_errors($previous);
        }
    }

    private function document(string $body): DOMXPath
    {
        $previous = libxml_use_internal_errors(true);
        try {
            $dom = new DOMDocument;
            if (! $dom->loadHTML('<?xml encoding="UTF-8"?>'.$body, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
                throw new RuntimeException('Auditorio detail is invalid HTML.');
            }
            return new DOMXPath($dom);
        } finally {
            libxml_clear_errors(); libxml_use_internal_errors($previous);
        }
    }

    private function batch(string $url): int
    {
        if ($url === self::URL) return 1;
        if (! preg_match('~^https://www\.auditorio\.com\.mx/sitemap\.xml#auditorio-batch-([2-9]|1\d|20)$~D', $url, $match)) {
            throw new RuntimeException('Only the reviewed Auditorio sitemap cursor is allowed.');
        }
        return (int) $match[1];
    }

    private function expectedNext(int $batch, int $total): ?string
    {
        return $batch * self::PER_BATCH < $total ? self::URL.'#auditorio-batch-'.($batch + 1) : null;
    }

    private function detailUrl(string $url): bool
    {
        return preg_match('~^https://www\.auditorio\.com\.mx/cartelera/(20[2-9]\d)/(enero|febrero|marzo|abril|mayo|junio|julio|agosto|septiembre|octubre|noviembre|diciembre)/[a-z0-9%_.-]+\.html$~iD', $url) === 1;
    }

    private function urlYearMonth(string $url): array
    {
        preg_match('~^https://www\.auditorio\.com\.mx/cartelera/(20[2-9]\d)/([a-z]+)/~i', $url, $match);
        return [(int) ($match[1] ?? 0), self::MONTHS[strtolower($match[2] ?? '')] ?? 0];
    }

    private function artwork(string $value): bool
    {
        return $this->artworkUrl($value) !== null;
    }

    /** The publisher uses two exact image hosts; retain only its show-poster path. */
    private function artworkUrl(string $value): ?string
    {
        $value = str_replace(' ', '%20', $value);
        if (str_starts_with($value, 'assets/images/cartelera/')) {
            $value = self::BASE.$value;
        }
        if (! preg_match('~^https://(?:www|imagenes)\.auditorio\.com\.mx/assets/images/cartelera/20[2-9]\d/[a-zA-Z0-9_.-]+(?:%20[a-zA-Z0-9_.-]+)*/[a-zA-Z0-9_.-]+(?:%20[a-zA-Z0-9_.-]+)*\.(?:jpe?g|png|webp)$~iD', $value)
            || ! EventArtwork::isSpecific($value)) {
            return null;
        }

        return $value;
    }

    private function id(string $url, DateTimeImmutable $start): string
    {
        return 'auditorio-'.substr(hash('sha256', $url.'|'.$start->format('Y-m-d H:i')), 0, 40);
    }

    private function plain(?string $value): string
    {
        return trim(preg_replace('/\s+/u', ' ', (string) $value) ?? '');
    }
}
