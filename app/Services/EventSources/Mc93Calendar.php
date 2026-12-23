<?php

namespace App\Services\EventSources;

use Carbon\CarbonImmutable;
use DOMDocument;
use DOMElement;
use DOMXPath;
use RuntimeException;

/** MC93's first-party calendar occurrences joined to its own programme artwork. */
final class Mc93Calendar
{
    public const CALENDAR = 'https://www.mc93.com/calendrier';

    public const PROGRAMME = 'https://www.mc93.com/programme';

    private array $issues = [];

    public function reviewIssues(): array
    {
        return $this->issues;
    }

    public function fetch(array $source, EventSourceFetcher $fetcher): string
    {
        $this->assertSource($source);
        $deadline = microtime(true) + min(20.0, max(0.1, (float) ($source['_timeout'] ?? 20)));
        $calendar = $fetcher->fetch([...$source, 'format' => 'jsonld', 'url' => self::CALENDAR,
            '_timeout' => min(8.0, max(0.1, $deadline - microtime(true) - 2.0))]);
        if ($deadline - microtime(true) < 1.0) {
            throw new RuntimeException('The official MC93 programme exceeded its fetch budget.');
        }
        $programme = $fetcher->fetch([...$source, 'format' => 'jsonld', 'url' => self::PROGRAMME,
            '_timeout' => min(8.0, $deadline - microtime(true))]);

        return json_encode(['calendar' => $calendar, 'programme' => $programme], JSON_THROW_ON_ERROR);
    }

    public function parse(string $body, string $sourceUrl, array $source): array
    {
        $this->issues = [];
        if ($sourceUrl !== self::CALENDAR || ($source['timezone'] ?? null) !== 'Europe/Paris'
            || ($source['country_code'] ?? null) !== 'FR' || ($source['venue_name'] ?? null) !== 'MC93') {
            throw new RuntimeException('MC93 requires its reviewed calendar, venue and local timezone.');
        }
        $payload = json_decode($body, true, 4, JSON_THROW_ON_ERROR);
        if (! is_array($payload) || ! is_string($payload['calendar'] ?? null)
            || ! is_string($payload['programme'] ?? null)) {
            throw new RuntimeException('MC93 needs both first-party calendar and programme pages.');
        }
        [$programme, $programmeXPath] = $this->document($payload['programme']);
        $artwork = [];
        foreach ($programmeXPath->query('//a[starts-with(@href, "/saison/")][.//img[@src]]') as $link) {
            if (! $link instanceof DOMElement) {
                continue;
            }
            $path = trim($link->getAttribute('href'));
            if (! preg_match('~^/saison/[a-z0-9-]+$~D', $path)) {
                continue;
            }
            $image = $programmeXPath->query('.//img[@src]', $link)?->item(0);
            $src = $image instanceof DOMElement ? trim($image->getAttribute('src')) : '';
            if (preg_match('~^/sites/default/files/styles/teaser_(?:event|programme)/public/medias/images/[A-Za-z0-9%_./-]+\.webp\?itok=[A-Za-z0-9_-]{8}$~D', $src)) {
                $artwork[$path] = 'https://www.mc93.com'.$src;
            }
        }
        [$calendar, $xpath] = $this->document($payload['calendar']);
        $cards = $xpath->query('//li[contains(concat(" ", normalize-space(@class), " "), " evenement ") and contains(concat(" ", normalize-space(@class), " "), " representation ") and contains(concat(" ", normalize-space(@class), " "), " futur ")]');
        if ($cards === false || $cards->length < 1 || $cards->length > 200) {
            throw new RuntimeException('The official MC93 calendar has no bounded future performances.');
        }
        $rows = [];
        $seen = [];
        foreach ($cards as $card) {
            if (! $card instanceof DOMElement) {
                continue;
            }
            $row = $this->card($xpath, $card, $artwork);
            if ($row === null) {
                $this->issues[] = 'An MC93 performance lacks its own reviewed date, room, programme image or show link.';
                continue;
            }
            if (isset($seen[$row['id']])) {
                $this->issues[] = 'A duplicate MC93 performance was held.';
                continue;
            }
            $seen[$row['id']] = true;
            $rows[] = $row;
        }
        if ($rows === []) {
            throw new RuntimeException('No complete venue-bound MC93 performance survived the official calendar.');
        }

        return $rows;
    }

    private function assertSource(array $source): void
    {
        if (($source['url'] ?? null) !== self::CALENDAR
            || ($source['default_timezone'] ?? null) !== 'Europe/Paris'
            || ($source['default_country_code'] ?? null) !== 'FR'
            || ($source['default_venue_name'] ?? null) !== 'MC93'
            || ! in_array('www.mc93.com', $source['allowed_hosts'] ?? [], true)) {
            throw new RuntimeException('MC93 fetch requires its reviewed official source definition.');
        }
    }

    private function document(string $html): array
    {
        if ($html === '' || strlen($html) > EventSourceFetcher::MAX_BYTES) {
            throw new RuntimeException('An MC93 page is empty or exceeds the bounded page limit.');
        }
        $previous = libxml_use_internal_errors(true);
        try {
            $dom = new DOMDocument;
            if (! $dom->loadHTML('<?xml encoding="UTF-8">'.$html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
                throw new RuntimeException('An official MC93 page is invalid HTML.');
            }

            return [$dom, new DOMXPath($dom)];
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    private function card(DOMXPath $xpath, DOMElement $card, array $artwork): ?array
    {
        $time = $xpath->query('.//div[contains(concat(" ", normalize-space(@class), " "), " heure ")]//time[@datetime]', $card)?->item(0);
        $title = $xpath->query('.//div[contains(concat(" ", normalize-space(@class), " "), " titre ")]/a[@href]', $card)?->item(0);
        $room = $xpath->query('.//div[contains(concat(" ", normalize-space(@class), " "), " lieu ")]', $card)?->item(0);
        if (! $time instanceof DOMElement || ! $title instanceof DOMElement || ! $room instanceof DOMElement) {
            return null;
        }
        $announced = trim($time->getAttribute('datetime'));
        $printed = trim($time->textContent);
        $path = trim($title->getAttribute('href'));
        $name = trim(preg_replace('/\s+/u', ' ', $title->textContent) ?? '');
        $roomName = trim(preg_replace('/\s+/u', ' ', $room->textContent) ?? '');
        if (! preg_match('/^(20\d{2}-(?:0[1-9]|1[0-2])-(?:0[1-9]|[12]\d|3[01]))T((?:[01]\d|2[0-3]):[0-5]\d):00Z$/D', $announced, $match)
            || ! preg_match('/^([01]?\d|2[0-3])h([0-5]\d)$/D', $printed, $wall)
            || sprintf('%02d:%s', (int) $wall[1], $wall[2]) !== $match[2]
            || ! preg_match('~^/saison/[a-z0-9-]+$~D', $path)
            || $name === '' || mb_strlen($name) > 191
            || ! in_array($roomName, ['Nouvelle Salle', 'Salle Oleg Efremov', 'Salle Christian Bourgois'], true)
            || ! isset($artwork[$path])) {
            return null;
        }
        // This publisher appends Z to a clock that it also prints as local
        // wall time. Use the mutually matching date and displayed clock with
        // the independently reviewed Europe/Paris venue timezone.
        $clock = $match[1].' '.$match[2];
        $start = CarbonImmutable::createFromFormat('!Y-m-d H:i', $clock, 'Europe/Paris');
        if (! $start || $start->format('Y-m-d H:i') !== $clock || $start->lte(now())) {
            return null;
        }
        $ticket = null;
        foreach ($xpath->query('.//a[contains(concat(" ", normalize-space(@class), " "), " reserver ")][@href]', $card) as $link) {
            $url = html_entity_decode(trim($link->getAttribute('href')), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            if (parse_url($url, PHP_URL_SCHEME) === 'https'
                && strtolower((string) parse_url($url, PHP_URL_HOST)) === 'billetterie.mc93.com') {
                $ticket = $url;
            }
            break;
        }

        return [
            'id' => 'mc93-'.substr(hash('sha256', $path.'|'.$clock.'|'.$roomName), 0, 32),
            'source_url' => 'https://www.mc93.com'.$path,
            'title' => $name,
            'summary' => $roomName.' at MC93, Bobigny.',
            'start_date' => $start->toIso8601String(),
            'end_date' => $match[1], 'end_time_to_be_confirmed' => true,
            'timezone' => 'Europe/Paris', 'location_type' => 'venue',
            'venue_name' => 'MC93', 'venue_address' => '9 Boulevard Lénine, 93000 Bobigny, France',
            'city' => 'Bobigny', 'country_code' => 'FR', 'event_status' => 'scheduled',
            'artwork_url' => $artwork[$path], 'external_ticket_url' => $ticket,
        ];
    }
}
