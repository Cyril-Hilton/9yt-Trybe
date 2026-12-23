<?php

namespace App\Services\EventSources;

use DateTimeImmutable;
use DOMDocument;
use DOMXPath;
use InvalidArgumentException;
use RuntimeException;

/** The Horseshoe Tavern's official, structured upcoming-shows cards. */
final class HorseshoePublicCalendar
{
    public const URL = 'https://horseshoetavern.com/';

    private array $issues = [];

    public function __construct(private SourceUrlPolicy $urls) {}

    public function parse(string $body, string $sourceUrl, array $defaults): array
    {
        $this->issues = [];
        if ($sourceUrl !== self::URL || ($defaults['timezone'] ?? null) !== 'America/Toronto'
            || ($defaults['country_code'] ?? null) !== 'CA') {
            throw new RuntimeException('The reviewed Toronto calendar requires its official origin and location.');
        }
        if (strlen($body) > EventSourceFetcher::MAX_BYTES) {
            throw new RuntimeException('The official venue page exceeds the source size limit.');
        }
        $dom = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        try {
            if (! $dom->loadHTML('<?xml encoding="UTF-8">'.$body, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
                throw new RuntimeException('The official venue page is unreadable.');
            }
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
        $xpath = new DOMXPath($dom);
        $cards = $xpath->query("//*[@id='shows']//*[contains(concat(' ',normalize-space(@class),' '),' collection-item ')]");
        if ($cards->length < 2 || $cards->length > 200) {
            throw new RuntimeException('The official upcoming-shows calendar has an unexpected number of cards.');
        }
        $rows = [];
        $ids = [];
        foreach ($cards as $card) {
            try {
                $row = $this->card($xpath, $card);
                if (isset($ids[$row['id']])) {
                    throw new RuntimeException('A duplicate official event detail was found.');
                }
                $ids[$row['id']] = true;
                $rows[] = $row;
            } catch (RuntimeException|InvalidArgumentException) {
                $this->issues[] = 'An official Toronto show card needs title, date, venue, link or poster review.';
            }
        }
        if ($rows === []) {
            throw new RuntimeException('No complete official Toronto shows were verified.');
        }

        return $rows;
    }

    public function reviewIssues(): array
    {
        return $this->issues;
    }

    public function reviewedExclusions(): int
    {
        return count($this->issues);
    }

    private function card(DOMXPath $xpath, \DOMNode $card): array
    {
        $scripts = $xpath->query(".//script[@type='application/ld+json']", $card);
        $names = $xpath->query(".//*[contains(concat(' ',normalize-space(@class),' '),' schedule-speaker-name ')]", $card);
        $images = $xpath->query(".//img[contains(concat(' ',normalize-space(@class),' '),' maxw ')]", $card);
        $times = $xpath->query(".//*[contains(concat(' ',normalize-space(@class),' '),' schedule-event-time ') and contains(concat(' ',normalize-space(@class),' '),' tp ')]", $card);
        if ($scripts->length !== 1 || $names->length !== 1 || $images->length !== 1 || $times->length < 3) {
            throw new RuntimeException('Incomplete official show card.');
        }
        $schema = json_decode($scripts->item(0)->textContent, true, 16);
        $title = trim($names->item(0)->textContent);
        $location = $schema['location'] ?? null;
        $address = $location['address'] ?? null;
        if (! is_array($schema) || ($schema['@type'] ?? null) !== 'Event'
            || $title === '' || $title !== ($schema['name'] ?? null) || mb_strlen($title) > 191
            || ($schema['eventStatus'] ?? null) !== 'https://schema.org/EventScheduled'
            || ($location['name'] ?? null) !== 'Horseshoe Tavern'
            || ($address['streetAddress'] ?? null) !== '370 Queen Street W'
            || ($address['addressLocality'] ?? null) !== 'Toronto'
            || ($address['addressRegion'] ?? null) !== 'ON'
            || ($address['postalCode'] ?? null) !== 'M5V 2A2'
            || ($address['addressCountry'] ?? null) !== 'Canada') {
            throw new RuntimeException('Official show identity does not match its visible card and venue.');
        }
        $start = $this->date($schema['startDate'] ?? null);
        $end = $this->date($schema['endDate'] ?? null);
        $visible = trim($times->item(0)->textContent);
        if ($start === null || $end === null || $end < $start || $end > $start->modify('+1 day')
            || $visible !== $start->format('l, F j, Y')
            || trim(preg_replace('/\s+/u', ' ', $times->item(1)->textContent)) !== 'Door Time:') {
            throw new RuntimeException('Official show date or door-time label is inconsistent.');
        }
        $doors = trim($times->item(2)->textContent);
        if (! preg_match('/^(?:1[0-2]|[1-9]):[0-5][0-9] (?:am|pm)$/D', $doors)) {
            throw new RuntimeException('Door time is not explicitly announced.');
        }
        $relative = $schema['offers']['url'] ?? null;
        if (! is_string($relative) || ! preg_match('~^/event/[a-z0-9][a-z0-9-]{0,180}$~D', $relative)) {
            throw new RuntimeException('The official show detail URL is missing.');
        }
        $detail = $this->urls->validate('https://horseshoetavern.com'.$relative, ['horseshoetavern.com']);
        $image = $this->urls->validate($images->item(0)->getAttribute('src'), ['cdn.prod.website-files.com']);
        if (! EventArtwork::isSpecific($image)) {
            throw new RuntimeException('The show poster is missing or generic.');
        }
        $booking = null;
        foreach ($xpath->query(".//*[contains(concat(' ',normalize-space(@class),' '),' schedule-event ')]//a[@href]", $card) as $anchor) {
            $url = $anchor->getAttribute('href');
            if (str_starts_with($url, 'https://tixr.com/e/')) {
                $booking = $this->urls->validate($url, ['tixr.com']);
                break;
            }
        }

        return ['id' => 'horseshoe-'.substr(hash('sha256', $detail), 0, 32), 'source_url' => $detail,
            'title' => $title, 'start_date' => $start->format('Y-m-d'), 'end_date' => $end->format('Y-m-d'),
            'timezone' => 'America/Toronto', 'country_code' => 'CA', 'city' => 'Toronto', 'region' => 'Ontario',
            'venue_name' => 'Horseshoe Tavern', 'venue_address' => '370 Queen Street W, Toronto, ON M5V 2A2, Canada',
            'summary' => 'Doors: '.$doors.'. Performance start time has not been published.',
            'artwork_url' => $image, 'external_ticket_url' => $booking];
    }

    private function date(mixed $value): ?DateTimeImmutable
    {
        if (! is_string($value)) {
            return null;
        }
        $date = DateTimeImmutable::createFromFormat('!F j, Y', $value);

        return $date && $date->format('F j, Y') === $value ? $date : null;
    }
}
