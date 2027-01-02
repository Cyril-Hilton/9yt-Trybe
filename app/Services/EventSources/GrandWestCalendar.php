<?php

namespace App\Services\EventSources;

use DateTimeImmutable;
use DateTimeZone;
use DOMDocument;
use DOMXPath;
use RuntimeException;

/** First-party GrandWest event cards, corroborated by the page's server-sent data. */
final class GrandWestCalendar
{
    public const URL = 'https://www.suninternational.com/grandwest/events';

    private const TIMEZONE = 'Africa/Johannesburg';
    private const VENUE = 'GrandWest';
    private const MAX_CARDS = 80;
    private const TICKET_HOSTS = ['itickets.co.za', 'blubloodtickets.com', 'www.bigconcerts.co.za',
        'www.webtickets.co.za', 'www.ticketmaster.co.za'];

    private array $issues = [];

    public function reviewIssues(): array { return $this->issues; }

    public function fetch(array $definition, EventSourceFetcher $fetcher): string
    {
        if (($definition['url'] ?? null) !== self::URL
            || ($definition['allowed_hosts'] ?? null) !== ['www.suninternational.com']
            || ($definition['default_timezone'] ?? null) !== self::TIMEZONE
            || ($definition['default_country_code'] ?? null) !== 'ZA'
            || ($definition['default_city'] ?? null) !== 'Cape Town'
            || ($definition['default_venue_name'] ?? null) !== self::VENUE) {
            throw new RuntimeException('GrandWest needs its reviewed first-party definition.');
        }

        return $fetcher->fetch(['url' => self::URL, 'allowed_hosts' => ['www.suninternational.com'],
            'format' => 'json', '_timeout' => min(20, max(.1, (float) ($definition['_timeout'] ?? 20)))]);
    }

    public function parse(string $html, string $url, array $defaults, ?DateTimeImmutable $reference = null): array
    {
        $this->issues = [];
        if ($url !== self::URL || ($defaults['timezone'] ?? null) !== self::TIMEZONE
            || ($defaults['country_code'] ?? null) !== 'ZA'
            || ($defaults['city'] ?? null) !== 'Cape Town'
            || ($defaults['venue_name'] ?? null) !== self::VENUE
            || strlen($html) > EventSourceFetcher::MAX_BYTES) {
            throw new RuntimeException('GrandWest page or venue defaults left the reviewed scope.');
        }
        $previous = libxml_use_internal_errors(true);
        try {
            $dom = new DOMDocument();
            if (! $dom->loadHTML('<?xml encoding="UTF-8">'.$html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
                throw new RuntimeException('GrandWest public event page is unreadable.');
            }
            $xpath = new DOMXPath($dom);
            $pageTitle = trim($xpath->query('//title')->item(0)?->textContent ?? '');
            if (! str_contains($pageTitle, 'GrandWest Events') || ! str_contains($pageTitle, 'Sun International')
                || ! $xpath->query('//link[@rel="canonical" and @href="'.self::URL.'"]')->length) {
                throw new RuntimeException('GrandWest publisher identity or canonical page changed.');
            }
            $cards = $this->renderedCards($xpath);
            if ($cards === [] || count($cards) > self::MAX_CARDS) {
                throw new RuntimeException('GrandWest public card count is missing or unbounded.');
            }
            $objects = [];
            foreach ($xpath->query('//script') as $script) {
                $text = trim($script->textContent);
                if (! str_starts_with($text, 'self.__next_f.push(')
                    || ! preg_match('/^self\.__next_f\.push\((\[1,.*\])\)\s*;?$/sD', $text, $match)) {
                    continue;
                }
                $outer = json_decode($match[1], true, 64);
                if (! is_array($outer) || ! is_string($outer[1] ?? null)
                    || ! preg_match('/^\d+:(\[.*\])$/sD', trim($outer[1]), $payload)) {
                    continue;
                }
                $tree = json_decode($payload[1], true, 128);
                if (is_array($tree)) {
                    $this->collectObjects($tree, $objects);
                }
            }
            if ($objects === [] || count($objects) > self::MAX_CARDS) {
                throw new RuntimeException('GrandWest server-sent event data is missing or unbounded.');
            }
            $zone = new DateTimeZone(self::TIMEZONE);
            $now = ($reference ?? new DateTimeImmutable('now', $zone))->setTimezone($zone);
            $horizon = $now->modify('+'.AnnouncedEventHorizon::days().' days');
            $rows = [];
            foreach ($objects as $object) {
                $row = $this->row($object, $cards, $zone, $now, $horizon);
                if ($row === null) {
                    $this->issue();
                    continue;
                }
                if (isset($rows[$row['id']]) && $rows[$row['id']] !== $row) {
                    throw new RuntimeException('GrandWest published conflicting details for one event.');
                }
                $rows[$row['id']] = $row;
            }
            if ($rows === []) {
                throw new RuntimeException('No complete upcoming single-date GrandWest events survived review.');
            }

            return array_values($rows);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    private function renderedCards(DOMXPath $xpath): array
    {
        $cards = [];
        foreach ($xpath->query('//a[starts-with(@href,"/grandwest/events/") and .//*[@data-testid="molecule-offer-card"]]') as $link) {
            $path = $link->getAttribute('href');
            if (! preg_match('~^/grandwest/events/[a-z0-9-]{4,100}$~D', $path)) {
                continue;
            }
            $title = trim(preg_replace('/\s+/u', ' ', $xpath->query('.//p[contains(@class,"OfferCard_offer-card__title")]', $link)->item(0)?->textContent ?? ''));
            $date = trim(preg_replace('/\s+/u', ' ', $xpath->query('.//p[contains(@class,"OfferCard_offer-card__date")]', $link)->item(0)?->textContent ?? ''));
            $image = $xpath->query('.//img[@data-testid="atom-image"][@src]', $link)->item(0)?->getAttribute('src') ?? '';
            if ($title === '' || $date === '' || $image === '' || isset($cards[$path])) {
                continue;
            }
            $cards[$path] = compact('title', 'date', 'image');
        }

        return $cards;
    }

    private function collectObjects(mixed $node, array &$objects, int $depth = 0): void
    {
        if ($depth > 40 || count($objects) > self::MAX_CARDS || ! is_array($node)) {
            return;
        }
        if (isset($node['title'], $node['image'], $node['cta'], $node['exploreLink'], $node['subheading'], $node['endDate'])) {
            $objects[] = $node;

            return;
        }
        foreach ($node as $child) {
            $this->collectObjects($child, $objects, $depth + 1);
        }
    }

    private function row(array $object, array $cards, DateTimeZone $zone,
        DateTimeImmutable $now, DateTimeImmutable $horizon): ?array
    {
        if (($object['isCancelled'] ?? null) !== false || ($object['isPostponed'] ?? null) !== false
            || ($object['isSoldOut'] ?? null) !== false || ! is_array($object['image'] ?? null)
            || ! is_array($object['cta'] ?? null) || ! is_array($object['exploreLink'] ?? null)) {
            return null;
        }
        $path = $object['exploreLink']['href'] ?? null;
        if (is_string($path)) $path = rtrim($path, '/');
        if (! is_string($object['title'] ?? null) || ! is_string($object['subheading'] ?? null)) return null;
        $title = trim(preg_replace('/\s+/u', ' ', $object['title']));
        $date = trim(preg_replace('/\s+/u', ' ', $object['subheading']));
        if (! is_string($path) || ! preg_match('~^/grandwest/events/[a-z0-9-]{4,100}$~D', $path)
            || $title === '' || mb_strlen($title) > 191 || ! isset($cards[$path])
            || $cards[$path]['title'] !== $title || $cards[$path]['date'] !== $date
            || ! preg_match('/^([0-3]?\d) ([A-Za-z]+) (20\d{2})$/D', $date, $match)) {
            return null;
        }
        $start = DateTimeImmutable::createFromFormat('!d F Y', sprintf('%02d %s %s', (int) $match[1], $match[2], $match[3]), $zone);
        if (! $start || $start->format('d F Y') !== sprintf('%02d %s %s', (int) $match[1], $match[2], $match[3])
            || $start->format('Y-m-d') < $now->format('Y-m-d') || $start > $horizon) {
            return null;
        }
        $end = $object['endDate'] ?? null;
        if (! is_string($end) || ! preg_match('/^20\d{2}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/D', $end)) {
            return null;
        }
        $endUtc = new DateTimeImmutable($end);
        if ($endUtc->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z') !== $end) return null;
        $endDay = $endUtc->setTimezone($zone)->format('Y-m-d');
        if ($endDay < $start->format('Y-m-d') || $endDay > $start->modify('+1 day')->format('Y-m-d')) {
            return null;
        }
        $ticket = $object['cta']['href'] ?? null;
        $image = $object['image']['url'] ?? null;
        if (! $this->ticket($ticket) || ! $this->artwork($image)
            || ! $this->sameImage($image, $cards[$path]['image'])) {
            return null;
        }

        return ['id' => 'grandwest-'.substr($path, strlen('/grandwest/events/')),
            'source_url' => 'https://www.suninternational.com'.$path,
            'title' => $title, 'start_date' => $start->format('Y-m-d'),
            'end_date' => $start->format('Y-m-d'), 'time_to_be_confirmed' => true,
            'end_time_to_be_confirmed' => true, 'timezone' => self::TIMEZONE,
            'location_type' => 'venue', 'venue_name' => self::VENUE,
            'city' => 'Cape Town', 'region' => 'Western Cape', 'country_code' => 'ZA',
            'external_ticket_url' => $ticket, 'artwork_url' => $image];
    }

    private function ticket(mixed $url): bool
    {
        if (! is_string($url) || strlen($url) > 500) return false;
        $parts = parse_url($url);

        return is_array($parts) && ($parts['scheme'] ?? null) === 'https'
            && in_array($parts['host'] ?? null, self::TICKET_HOSTS, true)
            && ! isset($parts['user']) && ! isset($parts['pass']) && ! isset($parts['port'])
            && ! empty($parts['path']);
    }

    private function artwork(mixed $url): bool
    {
        if (! is_string($url) || strlen($url) > 500) return false;
        $parts = parse_url($url);

        return is_array($parts) && ($parts['scheme'] ?? null) === 'https'
            && ($parts['host'] ?? null) === 'media.suninternational.com'
            && preg_match('~^/media/[a-z0-9]+/[a-zA-Z0-9_.-]+\.(?:jpe?g|png|webp)$~iD', $parts['path'] ?? '')
            && ! isset($parts['user']) && ! isset($parts['pass']) && ! isset($parts['port'])
            && ! isset($parts['query']) && ! isset($parts['fragment'])
            && EventArtwork::isSpecific($url);
    }

    private function sameImage(string $image, string $rendered): bool
    {
        $parts = parse_url($rendered);

        return is_array($parts) && ($parts['scheme'] ?? null) === 'https'
            && ($parts['host'] ?? null) === 'media.suninternational.com'
            && ! isset($parts['user']) && ! isset($parts['pass']) && ! isset($parts['port'])
            && ($parts['path'] ?? null) === parse_url($image, PHP_URL_PATH);
    }

    private function issue(): void
    {
        if (count($this->issues) < 20) {
            $this->issues[] = 'A GrandWest card lacks one exact upcoming date, its matching artwork or an approved booking link.';
        }
    }
}
