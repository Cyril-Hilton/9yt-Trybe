<?php

namespace App\Services\EventSources;

use DateTimeImmutable;
use DateTimeZone;
use DOMDocument;
use DOMXPath;
use RuntimeException;

/** Exact dated cards on the Subscription Rooms' own Stroud calendar. */
final class SubRoomsCalendar
{
    public const URL = 'https://thesubrooms.co.uk/whats-on/';
    private const HOST = 'thesubrooms.co.uk';
    private const ZONE = 'Europe/London';
    private const ADDRESS = 'George Street, Stroud, Gloucestershire GL5 1AE, United Kingdom';
    private const LATITUDE = 51.744897;
    private const LONGITUDE = -2.21711;

    public function __construct(private SourceUrlPolicy $urls) {}

    public function fetch(array $definition, EventSourceFetcher $fetcher): string
    {
        $this->guard($definition['url'] ?? null, $definition);
        $html = $fetcher->fetch(['url' => self::URL, 'allowed_hosts' => [self::HOST],
            '_timeout' => min(12, max(.1, (float) ($definition['_timeout'] ?? 12)))]);

        return json_encode(['events' => $this->cards($html)], JSON_THROW_ON_ERROR);
    }

    public function parse(string $body, string $sourceUrl, array $defaults): array
    {
        $this->guard($sourceUrl, [
            'default_timezone' => $defaults['timezone'] ?? null,
            'default_country_code' => $defaults['country_code'] ?? null,
            'default_city' => $defaults['city'] ?? null,
            'default_venue_name' => $defaults['venue_name'] ?? null,
            'allowed_hosts' => $defaults['allowed_hosts'] ?? null,
            'verified_venue_identity' => $defaults['verified_venue_identity'] ?? null,
        ]);
        $data = json_decode($body, true, 32, JSON_THROW_ON_ERROR);
        if (! is_array($data['events'] ?? null) || count($data['events']) < 2 || count($data['events']) > 300) {
            throw new RuntimeException('The official Sub Rooms calendar projection changed.');
        }
        $seen = [];
        $zone = new DateTimeZone(self::ZONE);
        foreach ($data['events'] as $row) {
            $start = is_string($row['start_date'] ?? null)
                ? DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:sP', $row['start_date']) : false;
            $url = $row['source_url'] ?? null;
            $image = $row['artwork_url'] ?? null;
            $room = $row['venue_name'] ?? null;
            if (! is_array($row) || ! is_string($url) || ! $start || ! is_string($image)
                || ! in_array($room, ['The Sub Rooms', 'Central Bar & Kitchen, The Sub Rooms'], true)
                || ! preg_match('~^https://thesubrooms\.co\.uk/whats-on/[a-z0-9-]+/$~D', $url)
                || ! preg_match('~^https://thesubrooms\.co\.uk/media/[a-z0-9-]+/[^?#]+\.(?:jpe?g|png|webp)(?:\?[^#]*)?$~iD', $image)
                || ! EventArtwork::isSpecific($image)
                || ($row['id'] ?? null) !== 'sub-rooms-'.substr(hash('sha256', $url."\0".$start->format(DATE_ATOM)), 0, 32)
                || isset($seen[$row['id']]) || ! is_string($row['title'] ?? null)
                || trim($row['title']) === '' || mb_strlen($row['title']) > 190
                || ($row['start_date'] ?? null) !== $start->setTimezone($zone)->format(DATE_ATOM)
                || ($row['end_date'] ?? null) !== $start->setTimezone($zone)->format('Y-m-d')
                || ($row['timezone'] ?? null) !== self::ZONE || ($row['venue_address'] ?? null) !== self::ADDRESS
                || ($row['venue_latitude'] ?? null) !== self::LATITUDE
                || ($row['venue_longitude'] ?? null) !== self::LONGITUDE
                || ($row['country_code'] ?? null) !== 'GB' || ($row['city'] ?? null) !== 'Stroud'
                || ($row['external_ticket_url'] ?? null) !== $url) {
                throw new RuntimeException('A Sub Rooms listing lost its verified date, venue or specific artwork.');
            }
            $seen[$row['id']] = true;
            $this->urls->validate($url, [self::HOST]);
            $this->urls->validate($image, [self::HOST]);
        }

        return $data['events'];
    }

    private function cards(string $html): array
    {
        if (strlen($html) > EventSourceFetcher::MAX_BYTES) {
            throw new RuntimeException('The official Sub Rooms calendar is too large.');
        }
        $before = libxml_use_internal_errors(true);
        try {
            $dom = new DOMDocument;
            if (! $dom->loadHTML('<?xml encoding="UTF-8"?>'.$html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
                throw new RuntimeException('The official Sub Rooms calendar is unreadable.');
            }
            $xp = new DOMXPath($dom);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($before);
        }
        $title = trim((string) $xp->evaluate('string(//title[1])'));
        $addressParts = [];
        foreach ($xp->query('//footer//address[1]//text()') ?: [] as $part) {
            $addressParts[] = $part->textContent;
        }
        $address = trim(preg_replace('/\s+/u', ' ', implode(' ', $addressParts)));
        if (! str_contains($title, 'The Sub Rooms')
            || ! preg_match('/The Subscription Rooms\s+George St,?\s+Stroud\s+GL5 1AE/iu', $address)) {
            throw new RuntimeException('The official Sub Rooms venue address changed.');
        }
        $zone = new DateTimeZone(self::ZONE);
        $now = new DateTimeImmutable('now', $zone);
        $events = [];
        foreach ($xp->query('//div[contains(concat(" ", normalize-space(@class), " "), " grid__item ")][@data-date]') ?: [] as $card) {
            $classes = ' '.$card->getAttribute('class').' ';
            // A card tagged with both rooms has no unambiguous room claim.
            if (str_contains($classes, ' stroud-sub-rooms ') && str_contains($classes, ' central-bar-kitchen ')) continue;
            $room = str_contains($classes, ' stroud-sub-rooms ') ? 'The Sub Rooms'
                : (str_contains($classes, ' central-bar-kitchen ') ? 'Central Bar & Kitchen, The Sub Rooms' : null);
            if ($room === null) continue;
            $dateClaim = trim($card->getAttribute('data-date'));
            $dateText = trim(preg_replace('/\s+/u', ' ', (string) $xp->evaluate(
                'string(.//a[contains(concat(" ", normalize-space(@class), " "), " card__date ")][1])', $card)));
            if (! preg_match('/^[A-Z][a-z]{2} \d{2} [A-Z][a-z]{2} 20\d{2} - \d{2}:\d{2}$/D', $dateText)) continue;
            $date = DateTimeImmutable::createFromFormat('!D d M Y - H:i', $dateText, $zone);
            if (! $date || $date->format('Y-m-d') !== $dateClaim
                || $date <= $now || $date > $now->modify('+730 days')) continue;
            $url = trim((string) $xp->evaluate('string(.//a[contains(concat(" ", normalize-space(@class), " "), " card__image ")][1]/@href)', $card));
            $title = trim(preg_replace('/\s+/u', ' ', (string) $xp->evaluate(
                'string(.//a[contains(concat(" ", normalize-space(@class), " "), " card__title ")][1])', $card)));
            $image = trim((string) $xp->evaluate('string(.//a[contains(concat(" ", normalize-space(@class), " "), " card__image ")]//img[1]/@src)', $card));
            $alt = trim(preg_replace('/\s+/u', ' ', (string) $xp->evaluate(
                'string(.//a[contains(concat(" ", normalize-space(@class), " "), " card__image ")]//img[1]/@alt)', $card)));
            if (! preg_match('~^/whats-on/[a-z0-9-]+/$~D', $url)
                || ! preg_match('~^/media/[a-z0-9-]+/[^?#]+\.(?:jpe?g|png|webp)(?:\?[^#]*)?$~iD', $image)
                || $title === '' || mb_strlen($title) > 190 || $alt !== $title) continue;
            $url = 'https://'.self::HOST.$url;
            $image = 'https://'.self::HOST.$image;
            if (! EventArtwork::isSpecific($image)) continue;
            $this->urls->validate($url, [self::HOST]);
            $this->urls->validate($image, [self::HOST]);
            $id = 'sub-rooms-'.substr(hash('sha256', $url."\0".$date->format(DATE_ATOM)), 0, 32);
            $events[$id] = [
                'id' => $id, 'source_url' => $url, 'title' => $title,
                'summary' => 'An event at '.($room === 'The Sub Rooms' ? 'The Sub Rooms' : 'Central Bar & Kitchen at The Sub Rooms').' in Stroud.',
                'start_date' => $date->format(DATE_ATOM), 'end_date' => $date->format('Y-m-d'),
                'end_time_to_be_confirmed' => true, 'timezone' => self::ZONE,
                'location_type' => 'venue', 'venue_name' => $room, 'venue_address' => self::ADDRESS,
                'city' => 'Stroud', 'country_code' => 'GB',
                'venue_latitude' => self::LATITUDE, 'venue_longitude' => self::LONGITUDE,
                'event_status' => 'scheduled', 'artwork_url' => $image, 'external_ticket_url' => $url,
            ];
        }
        if (count($events) < 2 || count($events) > 300) {
            throw new RuntimeException('The official Sub Rooms calendar has too few or too many complete future venue listings.');
        }

        return array_values($events);
    }

    private function guard(mixed $url, array $definition): void
    {
        $identity = $definition['verified_venue_identity'] ?? null;
        if ($url !== self::URL || ($definition['default_timezone'] ?? null) !== self::ZONE
            || ($definition['default_country_code'] ?? null) !== 'GB'
            || ($definition['default_city'] ?? null) !== 'Stroud'
            || ($definition['default_venue_name'] ?? null) !== 'The Sub Rooms'
            || ($definition['allowed_hosts'] ?? null) !== [self::HOST]
            || ! is_array($identity) || ($identity['name'] ?? null) !== 'The Sub Rooms'
            || ($identity['venue_address'] ?? null) !== self::ADDRESS
            || ($identity['latitude'] ?? null) !== self::LATITUDE
            || ($identity['longitude'] ?? null) !== self::LONGITUDE) {
            throw new RuntimeException('The reviewed Sub Rooms identity changed.');
        }
    }
}
