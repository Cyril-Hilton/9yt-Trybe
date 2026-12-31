<?php

namespace App\Services\EventSources;

use DateTimeImmutable;
use DateTimeZone;
use DOMDocument;
use DOMXPath;
use RuntimeException;

/** Dated, venue-bound performances from the Boston Symphony Orchestra's Tanglewood calendar. */
final class TanglewoodCalendar
{
    public const URL = 'https://www.bso.org/events/tanglewood-events';
    private const ADDRESS_URL = 'https://www.bso.org/tanglewood/visit/getting-to-tanglewood';
    private const HOST = 'www.bso.org';
    private const IMAGE_HOST = 'cdn.bso.org';
    private const ZONE = 'America/New_York';
    private const VENUES = [
        'studio-e' => ['name' => 'Studio E, Linde Center for Music and Learning',
            'address' => '3 W Hawthorne Rd, Lenox, MA 01240, United States',
            'latitude' => 42.3459167, 'longitude' => -73.3067222],
        'koussevitzky-music-shed' => ['name' => 'Koussevitzky Music Shed',
            'address' => '297 West Street, Lenox, MA 01240, United States',
            'latitude' => 42.349166666667, 'longitude' => -73.31],
    ];

    public function __construct(private SourceUrlPolicy $urls) {}

    public function fetch(array $definition, EventSourceFetcher $fetcher): string
    {
        $this->guard($definition['url'] ?? null, [
            'timezone' => $definition['default_timezone'] ?? null,
            'country_code' => $definition['default_country_code'] ?? null,
            'city' => $definition['default_city'] ?? null,
            'venue_name' => $definition['default_venue_name'] ?? null,
            'allowed_hosts' => $definition['allowed_hosts'] ?? null,
            'verified_venue_identity' => $definition['verified_venue_identity'] ?? null,
        ]);
        $deadline = microtime(true) + min(20, max(.1, (float) ($definition['_timeout'] ?? 20)));
        $address = $fetcher->fetch(['url' => self::ADDRESS_URL, 'allowed_hosts' => [self::HOST],
            '_timeout' => min(4, max(.1, $deadline - microtime(true)))]);
        $this->address($address);
        $url = self::URL;
        $rows = [];
        for ($page = 1; $page <= 5; $page++) {
            if ($deadline - microtime(true) < 1) throw new RuntimeException('The official Tanglewood calendar exceeded its refresh budget.');
            $html = $fetcher->fetch(['url' => $url, 'allowed_hosts' => [self::HOST],
                '_timeout' => min(6, max(.1, $deadline - microtime(true) - .2))]);
            [$found, $next] = $this->index($html, $page);
            foreach ($found as $row) $rows[$row['id']] = $row;
            if ($next === null) break;
            if ($page === 5) throw new RuntimeException('The official Tanglewood calendar has more than five pages.');
            $url = $next;
        }
        if (count($rows) < 2 || count($rows) > 200) {
            throw new RuntimeException('The official Tanglewood calendar has fewer than two or more than 200 verified future performances.');
        }
        $rows = array_values($rows);
        usort($rows, static fn ($a, $b) => [$a['start_date'], $a['id']] <=> [$b['start_date'], $b['id']]);

        return json_encode(['events' => $rows], JSON_THROW_ON_ERROR);
    }

    public function parse(string $body, string $sourceUrl, array $defaults): array
    {
        $this->guard($sourceUrl, $defaults);
        $data = json_decode($body, true, 24, JSON_THROW_ON_ERROR);
        if (! is_array($data) || ! is_array($data['events'] ?? null) || ! array_is_list($data['events'])
            || count($data['events']) < 2 || count($data['events']) > 200) {
            throw new RuntimeException('The official Tanglewood projection changed.');
        }
        $zone = new DateTimeZone(self::ZONE);
        foreach ($data['events'] as $row) {
            $url = $row['source_url'] ?? null;
            $image = $row['artwork_url'] ?? null;
            $start = is_string($row['start_date'] ?? null)
                ? DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:sP', $row['start_date']) : false;
            $venue = self::VENUES[$row['venue_key'] ?? ''] ?? null;
            if (! is_string($url) || ! $start || $this->performance($url) !== $start->setTimezone($zone)->format('Y-m-d-H:i')
                || ! is_string($image) || ! preg_match('~^https://cdn\.bso\.org/uploads/[^?#]+\.(?:jpe?g|png|webp)(?:\?[^#]+)?$~iD', $image)
                || ! EventArtwork::isSpecific($image) || ! $venue
                || ($row['start_date'] ?? null) !== $start->setTimezone($zone)->format(DATE_ATOM)
                || ($row['venue_name'] ?? null) !== $venue['name'] || ($row['venue_address'] ?? null) !== $venue['address']
                || ($row['venue_latitude'] ?? null) !== $venue['latitude'] || ($row['venue_longitude'] ?? null) !== $venue['longitude']
                || ($row['id'] ?? null) !== 'tanglewood-'.substr(hash('sha256', $url), 0, 32)
                || ! is_string($row['title'] ?? null) || trim($row['title']) === '' || mb_strlen($row['title']) > 190
                || ($row['country_code'] ?? null) !== 'US' || ($row['city'] ?? null) !== 'Lenox'
                || ($row['timezone'] ?? null) !== self::ZONE || ($row['end_date'] ?? null) !== $start->format('Y-m-d')
                || ($row['external_ticket_url'] ?? null) !== $url) {
                throw new RuntimeException('A Tanglewood performance lost its verified date, venue or specific art.');
            }
            $this->urls->validate($url, [self::HOST]);
            $this->urls->validate($image, [self::IMAGE_HOST]);
        }

        return $data['events'];
    }

    private function address(string $html): void
    {
        $xp = $this->xpath($html);
        $title = (string) $xp->evaluate('string(//title[1])');
        $text = preg_replace('/\s+/u', ' ', str_replace("\u{00A0}", ' ', $xp->evaluate('string(//body)')));
        if (! str_contains($title, 'Tanglewood')
            || ! preg_match('/Tanglewood Main Campus.{0,200}297\s+West\s+St\.?\s*Lenox,?\s*MA\s+01240/iu', $text)
            || ! preg_match('/Linde Center for Music and Learning.{0,200}3\s+W\s+Hawthorne\s+Rd\s*Lenox,?\s*MA\s+01240/iu', $text)) {
            throw new RuntimeException('The official Tanglewood room addresses changed.');
        }
    }

    private function index(string $html, int $page): array
    {
        $xp = $this->xpath($html);
        if (! str_contains((string) $xp->evaluate('string(//title[1])'), 'Tanglewood Events')) {
            throw new RuntimeException('The official Tanglewood programme identity changed.');
        }
        $zone = new DateTimeZone(self::ZONE);
        $now = new DateTimeImmutable('now', $zone);
        $rows = [];
        foreach ($xp->query('//article[contains(concat(" ", normalize-space(@class), " "), " event-tease ")][contains(concat(" ", normalize-space(@class), " "), " tanglewood ")]') ?: [] as $card) {
            $url = trim((string) $xp->evaluate('string(.//a[contains(concat(" ", normalize-space(@class), " "), " event-tease__link ")][1]/@href)', $card));
            $performance = $this->performance($url);
            if ($performance === null) continue;
            $title = trim(preg_replace('/\s+/u', ' ', (string) $xp->evaluate('string(.//h2[contains(concat(" ", normalize-space(@class), " "), " event-tease__headline ")][1])', $card)));
            $dateText = trim(preg_replace('/\s+/u', ' ', (string) $xp->evaluate('string(.//p[contains(concat(" ", normalize-space(@class), " "), " event-tease__info ")][1]/span[1])', $card)));
            $date = DateTimeImmutable::createFromFormat('!M j, Y - g:ia', $dateText, $zone);
            if (! $date || $date->format('Y-m-d-H:i') !== $performance || $date <= $now
                || $date > $now->modify('+730 days') || $title === '' || mb_strlen($title) > 190) continue;
            $venueUrl = trim((string) $xp->evaluate('string(.//p[contains(concat(" ", normalize-space(@class), " "), " event-tease__info ")][contains(concat(" ", normalize-space(@class), " "), " themed ")]//a[1]/@href)', $card));
            if (! preg_match('~^https://www\.bso\.org/venues/(studio-e|koussevitzky-music-shed)$~D', $venueUrl, $match)) continue;
            $venue = self::VENUES[$match[1]];
            $venueText = trim(preg_replace('/\s+/u', ' ', (string) $xp->evaluate('string(.//p[contains(concat(" ", normalize-space(@class), " "), " event-tease__info ")][contains(concat(" ", normalize-space(@class), " "), " themed ")]//a[1])', $card)));
            if ($venueText !== $venue['name']) continue;
            $image = trim((string) $xp->evaluate('string(.//img[contains(concat(" ", normalize-space(@class), " "), " lazy-img ")][1]/@data-src)', $card));
            if (! preg_match('~^https://cdn\.bso\.org/uploads/[^?#]+\.(?:jpe?g|png|webp)(?:\?[^#]+)?$~iD', $image)
                || ! EventArtwork::isSpecific($image)) continue;
            $this->urls->validate($url, [self::HOST]);
            $this->urls->validate($image, [self::IMAGE_HOST]);
            $id = 'tanglewood-'.substr(hash('sha256', $url), 0, 32);
            $rows[$id] = [
                'id' => $id, 'source_url' => $url, 'title' => $title,
                'summary' => 'A Tanglewood performance presented by the Boston Symphony Orchestra.',
                'start_date' => $date->format(DATE_ATOM), 'end_date' => $date->format('Y-m-d'),
                'end_time_to_be_confirmed' => true, 'timezone' => self::ZONE,
                'location_type' => 'venue', 'venue_key' => $match[1], 'venue_name' => $venue['name'],
                'venue_address' => $venue['address'], 'city' => 'Lenox', 'country_code' => 'US',
                'venue_latitude' => $venue['latitude'], 'venue_longitude' => $venue['longitude'],
                'event_status' => 'scheduled', 'artwork_url' => $image, 'external_ticket_url' => $url,
            ];
        }
        $next = trim((string) $xp->evaluate('string(//a[@data-paginate="next"][1]/@href)'));
        $expected = self::URL.'/p'.($page + 1);
        if ($next !== '' && $next !== $expected) throw new RuntimeException('The official Tanglewood pagination changed.');

        return [array_values($rows), $next !== '' ? $next : null];
    }

    private function performance(string $url): ?string
    {
        if (! preg_match('~^https://www\.bso\.org/events/[a-z0-9-]+\?performance=~D', $url)) return null;
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        if (count($query) !== 1 || ! is_string($query['performance'] ?? null)
            || ! preg_match('/^20\d{2}-\d{2}-\d{2}-\d{2}:\d{2}$/D', $query['performance'])) return null;

        return $query['performance'];
    }

    private function guard(mixed $url, array $defaults): void
    {
        $identity = $defaults['verified_venue_identity'] ?? null;
        if ($url !== self::URL || ($defaults['timezone'] ?? null) !== self::ZONE
            || ($defaults['country_code'] ?? null) !== 'US' || ($defaults['city'] ?? null) !== 'Lenox'
            || ($defaults['venue_name'] ?? null) !== 'Tanglewood' || ($defaults['allowed_hosts'] ?? null) !== [self::HOST]
            || ! is_array($identity) || ($identity['name'] ?? null) !== 'Tanglewood'
            || ($identity['venue_address'] ?? null) !== '297 West Street, Lenox, MA 01240, United States'
            || ($identity['latitude'] ?? null) !== 42.349166666667 || ($identity['longitude'] ?? null) !== -73.31) {
            throw new RuntimeException('The official Tanglewood venue identity changed.');
        }
    }

    private function xpath(string $html): DOMXPath
    {
        if (strlen($html) > EventSourceFetcher::MAX_BYTES) throw new RuntimeException('The official Tanglewood page is too large.');
        $old = libxml_use_internal_errors(true);
        try {
            $dom = new DOMDocument;
            if (! $dom->loadHTML('<?xml encoding="UTF-8"?>'.$html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING))
                throw new RuntimeException('The official Tanglewood page is unreadable.');
            return new DOMXPath($dom);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($old);
        }
    }
}
