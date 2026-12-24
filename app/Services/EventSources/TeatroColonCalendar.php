<?php

namespace App\Services\EventSources;

use DateTimeImmutable;
use DateTimeZone;
use DOMDocument;
use DOMElement;
use DOMXPath;
use RuntimeException;

/** First-party, timed performances in Teatro Colón's own main hall. */
final class TeatroColonCalendar
{
    public const URL = 'https://teatrocolon.org.ar/temporada/temporada-2027/';
    public const MAX_BATCHES = 18;
    private const PER_BATCH = 4;
    private const MONTHS = ['enero' => 1, 'febrero' => 2, 'marzo' => 3, 'abril' => 4,
        'mayo' => 5, 'junio' => 6, 'julio' => 7, 'agosto' => 8, 'septiembre' => 9,
        'octubre' => 10, 'noviembre' => 11, 'diciembre' => 12];
    private const ADDRESS = 'Tucumán 1171, Ciudad Autónoma de Buenos Aires, Argentina';

    private array $issues = [];
    private array $next = [];

    public function reviewIssues(): array { return $this->issues; }
    public function nextPageUrls(): array { return $this->next; }

    public function fetch(array $definition, EventSourceFetcher $fetcher): string
    {
        [$page, $batch] = $this->cursor((string) ($definition['url'] ?? ''));
        if (($definition['allowed_hosts'] ?? null) !== ['teatrocolon.org.ar']) {
            throw new RuntimeException('The Teatro Colón publisher scope changed.');
        }
        $budget = min(20.0, max(.1, (float) ($definition['_timeout'] ?? 20)));
        if ($budget < 8.0) throw new RuntimeException('The Teatro Colón batch needs eight seconds.');
        $deadline = microtime(true) + $budget;
        $index = $fetcher->fetch(['url' => $this->indexUrl($page), 'allowed_hosts' => ['teatrocolon.org.ar'],
            'format' => 'jsonld', '_timeout' => min(3.0, max(.2, $deadline - microtime(true) - .5))]);
        [$cards, $lastPage] = $this->indexCards($index, $page);
        $slice = array_slice($cards, ($batch - 1) * self::PER_BATCH, self::PER_BATCH);
        if ($slice === []) throw new RuntimeException('The Teatro Colón batch is no longer present.');
        $rows = []; $issues = [];
        foreach ($slice as $card) {
            if (! $card['eligible']) {
                $issues[] = parse_url($card['url'], PHP_URL_PATH).': Another hall, venue or incomplete poster.';
                continue;
            }
            if ($deadline - microtime(true) < 1.0) throw new RuntimeException('The bounded Teatro Colón detail pass needs a retry.');
            $detail = $fetcher->fetch(['url' => $card['url'], 'allowed_hosts' => ['teatrocolon.org.ar'],
                'format' => 'jsonld', '_timeout' => min(3.0, max(.2, $deadline - microtime(true) - .3))]);
            $found = $this->detail($detail, $card);
            if ($found === []) $issues[] = parse_url($card['url'], PHP_URL_PATH).': No complete future on-site performance survived.';
            array_push($rows, ...$found);
        }
        return json_encode(['page' => $page, 'batch' => $batch, 'total' => count($cards),
            'last_page' => $lastPage, 'scanned' => count($slice), 'rows' => $rows,
            'issues' => array_slice($issues, 0, 20),
            'next' => $this->nextUrl($page, $batch, count($cards), $lastPage)], JSON_THROW_ON_ERROR);
    }

    public function parse(string $body, string $sourceUrl, array $defaults): array
    {
        $this->issues = []; $this->next = [];
        [$page, $batch] = $this->cursor($sourceUrl);
        if (($defaults['allowed_hosts'] ?? null) !== ['teatrocolon.org.ar']
            || ($defaults['timezone'] ?? null) !== 'America/Argentina/Buenos_Aires'
            || ($defaults['country_code'] ?? null) !== 'AR' || strlen($body) > EventSourceFetcher::MAX_BYTES) {
            throw new RuntimeException('The Teatro Colón source defaults changed.');
        }
        $data = json_decode($body, true, 32, JSON_THROW_ON_ERROR);
        $total = $data['total'] ?? null; $last = $data['last_page'] ?? null;
        $expected = is_int($total) ? min(self::PER_BATCH, max(0, $total - ($batch - 1) * self::PER_BATCH)) : 0;
        if (($data['page'] ?? null) !== $page || ($data['batch'] ?? null) !== $batch
            || ! is_int($total) || $total < 1 || $total > 10 || $expected < 1
            || ! is_int($last) || $last < $page || $last > 6
            || ($data['scanned'] ?? null) !== $expected
            || ! is_array($data['rows'] ?? null) || ! array_is_list($data['rows'])
            || count($data['rows']) > $expected * 25
            || ! is_array($data['issues'] ?? null) || ! array_is_list($data['issues'])
            || count($data['issues']) > 20
            || ($data['next'] ?? null) !== $this->nextUrl($page, $batch, $total, $last)) {
            throw new RuntimeException('The bounded Teatro Colón batch changed or skipped a continuation.');
        }
        $seen = [];
        foreach ($data['rows'] as $row) {
            $url = is_array($row) ? ($row['source_url'] ?? null) : null;
            $when = is_array($row) ? ($row['start_date'] ?? null) : null;
            $start = is_string($when) ? DateTimeImmutable::createFromFormat(DATE_ATOM, $when) : false;
            $id = $start && is_string($url) ? $this->id($url, $start) : '';
            if (! is_array($row) || ! is_string($url) || ! $this->detailUrl($url)
                || ! $start || $start->format('Y') !== '2027' || ($row['id'] ?? null) !== $id
                || isset($seen[$id]) || ! $this->artwork($row['artwork_url'] ?? null)
                || ($row['venue_name'] ?? null) !== 'Teatro Colón · Sala principal'
                || ($row['venue_address'] ?? null) !== self::ADDRESS
                || ($row['city'] ?? null) !== 'Buenos Aires'
                || ($row['country_code'] ?? null) !== 'AR'
                || ($row['timezone'] ?? null) !== 'America/Argentina/Buenos_Aires'
                || ($row['external_ticket_url'] ?? null) !== $url) {
                throw new RuntimeException('A Teatro Colón projection lost reviewed date, venue or artwork.');
            }
            $seen[$id] = true;
        }
        $this->issues = array_values(array_filter($data['issues'], 'is_string'));
        $this->next = $data['next'] ? [$data['next']] : [];
        return $data['rows'];
    }

    /** Only the detail's own dated sessions may create rows. */
    public function detail(string $body, array $card, ?DateTimeImmutable $reference = null): array
    {
        $url = $card['url'] ?? null;
        if (! is_string($url) || ! $this->detailUrl($url) || strlen($body) > EventSourceFetcher::MAX_BYTES) return [];
        $xp = $this->document($body);
        $title = $this->plain($xp->evaluate('string(//main[@itemtype="https://schema.org/TheaterEvent"]//h1[@itemprop="name"])'));
        $canonical = $this->plain($xp->evaluate('string(//head/meta[@property="og:url"]/@content)'));
        $venue = $this->plain($xp->evaluate('string(//main//meta[@itemprop="name" and parent::*[@itemprop="location"]]/@content)'));
        $street = $this->plain($xp->evaluate('string(//main//*[@itemprop="location"]//*[@itemprop="streetAddress"])'));
        $country = $this->plain($xp->evaluate('string(//main//*[@itemprop="location"]//*[@itemprop="addressCountry"])'));
        $ogArt = $this->plain($xp->evaluate('string(//head/meta[@property="og:image"]/@content)'));
        $heroArt = $this->plain($xp->evaluate('string(//main//div[contains(@class,"background") and contains(@class,"places-sala-principal")]//img[@itemprop="image"]/@src)'));
        $class = $this->plain($xp->evaluate('string(//main//div[contains(@class,"background")]/@class)'));
        $rangeStart = $this->plain($xp->evaluate('string(//main/meta[@itemprop="startDate"]/@content)'));
        $rangeEnd = $this->plain($xp->evaluate('string(//main/meta[@itemprop="endDate"]/@content)'));
        if ($title === '' || mb_strlen($title) > 191 || $title !== ($card['title'] ?? null)
            || $canonical !== $url || $venue !== 'Teatro Colón' || $street !== 'Tucumán 1171'
            || $country !== 'AR' || ! str_contains($class, 'season-temporada-2027')
            || ! str_contains($class, 'places-sala-principal')
            || ! $this->artwork($heroArt) || ! $this->artwork($ogArt)
            || $heroArt !== ($card['artwork_url'] ?? null) || $this->artStem($heroArt) !== $this->artStem($ogArt)
            || ! preg_match('~^([0-3]\d)/(0[1-9]|1[0-2])/2027$~D', $rangeStart, $startParts)
            || ! preg_match('~^([0-3]\d)/(0[1-9]|1[0-2])/2027\b~D', $rangeEnd, $endParts)
            || preg_match('/(?:cancelad[oa]|pospuest[oa]|reprogramad[oa])/iu', $title)) return [];

        $zone = new DateTimeZone('America/Argentina/Buenos_Aires');
        $now = ($reference ?? new DateTimeImmutable('now', $zone))->setTimezone($zone);
        $horizon = $now->modify('+'.AnnouncedEventHorizon::days().' days');
        $begin = DateTimeImmutable::createFromFormat('!d/m/Y', $rangeStart, $zone);
        $end = DateTimeImmutable::createFromFormat('!d/m/Y', sprintf('%s/%s/2027', $endParts[1], $endParts[2]), $zone);
        if (! $begin || ! $end || $begin->format('d/m/Y') !== $rangeStart
            || $end->format('d/m/Y') !== sprintf('%s/%s/2027', $endParts[1], $endParts[2])
            || $end < $begin) return [];
        $rows = []; $month = null;
        foreach ($xp->query('//main//section[contains(@class,"dates")]//div[contains(@class,"months")]/div') as $section) {
            if (! $section instanceof DOMElement) continue;
            $sectionClass = ' '.$section->getAttribute('class').' ';
            if (str_contains($sectionClass, ' head ')) {
                $label = mb_strtolower($this->plain($xp->evaluate('string(.//h4)', $section)));
                $month = self::MONTHS[$label] ?? null;
                continue;
            }
            if (! str_contains($sectionClass, ' month-days ') || ! $month) continue;
            foreach ($xp->query('./div[contains(concat(" ",normalize-space(@class)," ")," day ")]', $section) as $day) {
                if (preg_match('/cancelad[oa]|suspendid[oa]|pospuest[oa]|reprogramad[oa]/iu', $day->textContent)) continue;
                $number = $this->plain($xp->evaluate('string(.//p[contains(@class,"day-number")])', $day));
                $clock = $this->plain($xp->evaluate('string(.//p[contains(@class,"day-hour")])', $day));
                $mobile = $this->plain($xp->evaluate('string(.//span[contains(@class,"hide-desktop")]/p[1])', $day));
                if (! preg_match('/^([1-9]|[12]\d|3[01])$/D', $number)
                    || ! preg_match('/^([01]?\d|2[0-3]):([0-5]\d) hs$/D', $clock, $time)
                    || ! preg_match('~\b'.preg_quote(str_pad($number, 2, '0', STR_PAD_LEFT).'/'.sprintf('%02d', $month), '~').', '
                        .preg_quote(sprintf('%02d:%s', (int) $time[1], $time[2]), '~').' hs\b~u', $mobile)) continue;
                $wall = sprintf('2027-%02d-%02d %02d:%02d:00', $month, (int) $number, (int) $time[1], (int) $time[2]);
                $start = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $wall, $zone);
                if (! $start || $start->format('Y-m-d H:i:s') !== $wall || $start <= $now || $start > $horizon
                    || $start < $begin || $start > $end->modify('+1 day')) continue;
                $rows[] = [
                    'id' => $this->id($url, $start), 'source_url' => $url, 'title' => $title,
                    'start_date' => $start->format(DATE_ATOM), 'end_date' => $start->format('Y-m-d'),
                    'end_time_to_be_confirmed' => true, 'timezone' => 'America/Argentina/Buenos_Aires',
                    'location_type' => 'venue', 'venue_name' => 'Teatro Colón · Sala principal',
                    'venue_address' => self::ADDRESS, 'city' => 'Buenos Aires', 'region' => 'Buenos Aires',
                    'country_code' => 'AR', 'event_status' => 'scheduled', 'artwork_url' => $ogArt,
                    'external_ticket_url' => $url,
                ];
            }
        }
        return $rows;
    }

    private function indexCards(string $html, int $page): array
    {
        $xp = $this->document($html);
        $heading = $this->plain($xp->evaluate('string(//head/meta[@property="og:title"]/@content)'));
        if (! str_contains($heading, 'Temporada 2027')
            || ($page > 1 && ! str_contains($heading, 'Página '.$page.' de '))
            || $this->plain($xp->evaluate('string(//head/meta[@property="og:url"]/@content)')) !== self::URL) {
            throw new RuntimeException('The reviewed Teatro Colón season index changed.');
        }
        $last = $page;
        foreach ($xp->query('//div[contains(@class,"pagination")]//a[contains(@class,"page-numbers")]') as $a) {
            if (preg_match('~^https://teatrocolon\.org\.ar/temporada/temporada-2027/page/([2-6])/$~D', $a->getAttribute('href'), $m)) {
                $last = max($last, (int) $m[1]);
            }
        }
        $cards = [];
        foreach ($xp->query('//article[contains(concat(" ",normalize-space(@class)," ")," event-card ")]') as $article) {
            $class = ' '.$article->getAttribute('class').' ';
            $url = $this->plain($xp->evaluate('string(.//div[contains(@class,"event-card-image")]//a/@href)', $article));
            $art = $this->plain($xp->evaluate('string(.//div[contains(@class,"event-card-image")]//img/@src)', $article));
            $title = $this->plain($xp->evaluate('string(.//div[contains(@class,"event-card-title")]//h1)', $article));
            if (! $this->detailUrl($url) || $title === '' || mb_strlen($title) > 191) continue;
            $cards[] = ['url' => $url, 'title' => $title, 'artwork_url' => $art,
                'eligible' => str_contains($class, ' season-temporada-2027 ')
                    && str_contains($class, ' places-sala-principal ') && $this->artwork($art)];
        }
        if ($cards === [] || count($cards) > 10 || count($cards) !== count(array_unique(array_column($cards, 'url')))
            || $last > 6 || $page > $last) throw new RuntimeException('The Teatro Colón season index has no bounded unique production cards.');
        return [$cards, $last];
    }

    private function cursor(string $url): array
    {
        if (! preg_match('~^https://teatrocolon\.org\.ar/temporada/temporada-2027/(?:page/([2-6])/)?(?:#colon-batch-([2-3]))?$~D', $url, $m)) {
            throw new RuntimeException('Only the reviewed Teatro Colón season pages are allowed.');
        }
        return [isset($m[1]) && $m[1] !== '' ? (int) $m[1] : 1, isset($m[2]) ? (int) $m[2] : 1];
    }

    private function indexUrl(int $page): string
    {
        return self::URL.($page === 1 ? '' : 'page/'.$page.'/');
    }

    private function nextUrl(int $page, int $batch, int $total, int $last): ?string
    {
        if ($batch * self::PER_BATCH < $total) return $this->indexUrl($page).'#colon-batch-'.($batch + 1);
        return $page < $last ? $this->indexUrl($page + 1) : null;
    }

    private function detailUrl(?string $url): bool
    {
        return is_string($url) && preg_match('~^https://teatrocolon\.org\.ar/produccion/[a-z0-9-]{3,100}/$~D', $url) === 1;
    }

    private function artwork(?string $url): bool
    {
        return is_string($url) && preg_match('~^https://teatrocolon\.org\.ar/wp-content/uploads/20\d{2}/(?:0[1-9]|1[0-2])/[a-zA-Z0-9_À-ÿ.%+-]{5,180}\.(?:jpe?g|png|webp)$~Du', $url) === 1
            && EventArtwork::isSpecific($url);
    }

    private function artStem(string $url): string
    {
        return preg_replace('/-\d{2,4}x\d{2,4}(?=\.[^.]+$)/', '', $url);
    }

    private function id(string $url, DateTimeImmutable $start): string
    {
        return 'colon-'.substr(hash('sha256', $url.'|'.$start->format(DATE_ATOM)), 0, 32);
    }

    private function document(string $html): DOMXPath
    {
        if (strlen($html) > EventSourceFetcher::MAX_BYTES) throw new RuntimeException('The Teatro Colón page is too large.');
        $previous = libxml_use_internal_errors(true);
        try {
            $dom = new DOMDocument;
            if (! $dom->loadHTML('<?xml encoding="UTF-8"?>'.$html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
                throw new RuntimeException('Invalid Teatro Colón HTML.');
            }
            return new DOMXPath($dom);
        } finally {
            libxml_clear_errors(); libxml_use_internal_errors($previous);
        }
    }

    private function plain(string $value): string
    {
        return trim(preg_replace('/\s+/u', ' ', html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8')));
    }
}
