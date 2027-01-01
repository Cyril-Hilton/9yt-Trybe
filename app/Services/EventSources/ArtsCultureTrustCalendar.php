<?php

namespace App\Services\EventSources;

use DateTimeImmutable;
use DateTimeZone;
use DOMDocument;
use DOMElement;
use DOMXPath;
use RuntimeException;

/** Venue-bound wall times from the publisher's visible calendar cards. */
final class ArtsCultureTrustCalendar
{
    public const URL = 'https://www.artsculturetrust.wa.gov.au/venues/his-majestys-theatre/whats-on';

    private array $issues = [];

    public function __construct(private SourceUrlPolicy $urls) {}

    public function reviewIssues(): array
    {
        return array_values(array_unique($this->issues));
    }

    public function parse(string $body, string $sourceUrl, array $source): array
    {
        $this->issues = [];
        if (rtrim($sourceUrl, '/') !== self::URL
            || ($source['country_code'] ?? null) !== 'AU'
            || ($source['city'] ?? null) !== 'Perth'
            || ($source['timezone'] ?? null) !== 'Australia/Perth'
            || ($source['verified_venue_identity']['country_code'] ?? null) !== 'AU'
            || VerifiedVenueIdentity::name((string) ($source['verified_venue_identity']['name'] ?? ''))
                !== VerifiedVenueIdentity::name("His Majesty's Theatre")) {
            throw new RuntimeException('The reviewed theatre calendar identity or timezone changed.');
        }
        if (strlen($body) > EventSourceFetcher::MAX_BYTES || ! class_exists(DOMDocument::class)) {
            throw new RuntimeException('The official theatre calendar cannot be safely parsed.');
        }

        $document = new DOMDocument();
        $oldErrors = libxml_use_internal_errors(true);
        try {
            if (! $document->loadHTML($body, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
                throw new RuntimeException('The official theatre calendar is invalid HTML.');
            }
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($oldErrors);
        }
        $xpath = new DOMXPath($document);
        $groups = $xpath->query('//section['.$this->hasClass('event-calendar-grid').']//div['.$this->hasClass('event-calendar-grid-month-group').']');
        if ($groups === false || $groups->length < 1 || $groups->length > 4) {
            throw new RuntimeException('The official theatre calendar has no bounded month grid.');
        }
        $zone = new DateTimeZone('Australia/Perth');
        $month = null;
        $rows = [];
        $seen = [];
        $dayCount = 0;
        foreach ($groups as $group) {
            $heading = trim((string) $xpath->query('.//h3', $group)?->item(0)?->textContent);
            $month = $this->headingMonth($heading, $month, $zone, $body, $group, $xpath);
            $previousDay = null;
            $days = $xpath->query('.//div['.$this->hasClass('event-calendar-grid-day').']', $group);
            if ($days === false) {
                throw new RuntimeException('The official theatre calendar day grid is invalid.');
            }
            foreach ($days as $dayNode) {
                if (++$dayCount > 160) {
                    throw new RuntimeException('The official theatre calendar exceeds its day budget.');
                }
                $spans = $xpath->query('.//div['.$this->hasClass('event-calendar-grid-day-header').']//span['.$this->hasClass('calendar-grid-days').']', $dayNode);
                if ($spans === false || $spans->length < 1) {
                    continue;
                }
                $parts = [];
                foreach ($spans as $span) {
                    $parts[] = trim($span->textContent);
                }
                $number = end($parts);
                if (! is_string($number) || ! ctype_digit($number) || (int) $number < 1 || (int) $number > 31) {
                    continue;
                }
                $day = (int) $number;
                if ($previousDay !== null && $day < $previousDay) {
                    if ($previousDay < 25 || $day > 7) {
                        throw new RuntimeException('The official theatre calendar changed its month order.');
                    }
                    $month = $month->modify('first day of next month');
                }
                $previousDay = $day;
                $date = DateTimeImmutable::createFromFormat('!Y-n-j', $month->format('Y-n-').$day, $zone);
                if (! $date || (int) $date->format('j') !== $day
                    || (count($parts) > 1 && ! ctype_digit($parts[0]) && strcasecmp($parts[0], $date->format('l')) !== 0)) {
                    throw new RuntimeException('The official theatre calendar day does not match its heading.');
                }
                $cards = $xpath->query('.//article['.$this->hasClass('event-calendar-grid-card').']', $dayNode);
                if ($cards === false) {
                    continue;
                }
                foreach ($cards as $card) {
                    if (count($rows) >= 200) {
                        throw new RuntimeException('The official theatre calendar exceeds its event budget.');
                    }
                    $link = $xpath->query('.//a[@data-venue-slug and @href]', $card)?->item(0);
                    if (! $link instanceof DOMElement || $link->getAttribute('data-venue-slug') !== 'his-majestys-theatre') {
                        $this->issues[] = 'A calendar card named another venue or lacked a venue claim.';
                        continue;
                    }
                    $title = trim($link->getAttribute('title'));
                    $visibleTitle = trim((string) $xpath->query('.//p['.$this->hasClass('calendar-grid-large-title').']', $card)?->item(0)?->textContent);
                    if ($title === '' || VerifiedVenueIdentity::name($title) !== VerifiedVenueIdentity::name($visibleTitle)) {
                        $this->issues[] = 'A calendar card title needs review.';
                        continue;
                    }
                    $detailUrl = $link->getAttribute('href');
                    if (! preg_match('~^https://www\.artsculturetrust\.wa\.gov\.au/whats-on/productions/[a-z0-9-]+/?$~iD', $detailUrl)) {
                        $this->issues[] = 'A calendar card has no reviewed official show URL.';
                        continue;
                    }
                    $this->urls->validate($detailUrl, ['www.artsculturetrust.wa.gov.au']);
                    $image = $xpath->query('.//img[@src]', $card)?->item(0);
                    $imageUrl = $image instanceof DOMElement ? $image->getAttribute('src') : '';
                    if (! preg_match('~^https://cms\.artsculturetrust\.wa\.gov\.au/media/[a-z0-9]+/[^?#]+\.(?:jpe?g|png|webp)(?:\?[^#]*)?$~iD', $imageUrl)) {
                        $this->issues[] = 'A calendar card has no specific official show artwork.';
                        continue;
                    }
                    $this->urls->validate($imageUrl, ['cms.artsculturetrust.wa.gov.au']);
                    $timeText = trim((string) $xpath->query('.//p['.$this->hasClass('calendar-grid-small-title').']', $card)?->item(0)?->textContent);
                    $clockTimes = array_map('trim', explode(',', $timeText));
                    foreach ($clockTimes as $clockText) {
                        if (! preg_match('/^(\d{1,2})(?::(\d{2}))?\s*([ap])\.?m\.?$/iD', $clockText, $clock)) {
                            $this->issues[] = 'A calendar card has an unverified start time.';
                            continue;
                        }
                        $hour = (int) $clock[1];
                        $minute = (int) ($clock[2] !== '' ? $clock[2] : 0);
                        if ($hour < 1 || $hour > 12 || $minute > 59) {
                            $this->issues[] = 'A calendar card has an invalid start time.';
                            continue;
                        }
                        $hour = $hour % 12 + (strtolower($clock[3]) === 'p' ? 12 : 0);
                        $local = $date->setTime($hour, $minute);
                        if ($local <= new DateTimeImmutable('now', $zone)) {
                            continue;
                        }
                        $id = 'act-'.hash('sha256', $detailUrl."\n".$local->format('c'));
                        if (isset($seen[$id])) {
                            continue;
                        }
                        $seen[$id] = true;
                        $rows[] = ['id' => $id, 'source_url' => $detailUrl, 'title' => $title,
                            'start_date' => $local->format('Y-m-d\TH:i:sP'),
                            'end_date' => $local->format('Y-m-d'), 'end_time_to_be_confirmed' => true,
                            'timezone' => 'Australia/Perth', 'location_type' => 'venue',
                            'venue_name' => "His Majesty's Theatre", 'venue_address' => '825 Hay Street, Perth, WA 6000, Australia',
                            'country_code' => 'AU', 'city' => 'Perth', 'external_ticket_url' => $detailUrl,
                            'artwork_url' => $imageUrl];
                    }
                }
            }
        }
        if ($rows === []) {
            throw new RuntimeException('The official theatre calendar has no complete upcoming show card.');
        }

        return $rows;
    }

    private function headingMonth(string $heading, ?DateTimeImmutable $current, DateTimeZone $zone,
        string $body, DOMElement $group, DOMXPath $xpath): DateTimeImmutable
    {
        if (preg_match('/^([A-Za-z]+) (\d{4})(?:\s*[-–]\s*[A-Za-z]+ \d{4})?$/D', $heading, $match)) {
            $parsed = DateTimeImmutable::createFromFormat('!F Y', $match[1].' '.$match[2], $zone);
            if ($parsed && $parsed->format('F Y') === $match[1].' '.$match[2]) {
                return $parsed;
            }
        }
        if ($current && preg_match('/^[A-Za-z]+$/D', $heading)) {
            $parsed = DateTimeImmutable::createFromFormat('!F', $heading, $zone);
            if ($parsed && $parsed->format('F') === $heading) {
                $month = (int) $parsed->format('n');
                $year = (int) $current->format('Y') + ($month < (int) $current->format('n') ? 1 : 0);

                return $current->setDate($year, $month, 1);
            }
        }
        // At the turn of the year, the publisher sometimes removes the year
        // from the first grid heading. Its own server-rendered show data still
        // states full dates. Require an exact production route and day match
        // to an actual visible card before using that year; never derive it
        // from today's date or an image filename.
        if ($current === null && preg_match('/^[A-Za-z]+$/D', $heading)) {
            $embedded = str_replace('\\"', '"', $body);
            preg_match_all('~"eventRoute":"(/whats-on/productions/[a-z0-9-]+)","name":"[^"]{1,200}","startDate":"(\d{4}-\d{2}-\d{2})T~i',
                $embedded, $matches, PREG_SET_ORDER);
            $datesByRoute = [];
            foreach ($matches as $match) {
                $datesByRoute[$match[1]][] = $match[2];
            }
            $years = [];
            $days = $xpath->query('.//div['.$this->hasClass('event-calendar-grid-day').']', $group);
            if ($days === false) {
                throw new RuntimeException('The official theatre calendar day grid is invalid.');
            }
            foreach ($days as $dayNode) {
                $spans = $xpath->query('.//div['.$this->hasClass('event-calendar-grid-day-header').']//span['.$this->hasClass('calendar-grid-days').']', $dayNode);
                if ($spans === false || $spans->length < 1) {
                    continue;
                }
                $number = trim((string) $spans->item($spans->length - 1)?->textContent);
                if (! ctype_digit($number)) {
                    continue;
                }
                $weekday = $spans->length > 1 ? trim((string) $spans->item(0)?->textContent) : '';
                $links = $xpath->query('.//article['.$this->hasClass('event-calendar-grid-card').']//a[@href and @data-venue-slug="his-majestys-theatre"]', $dayNode);
                if ($links === false) {
                    continue;
                }
                foreach ($links as $link) {
                    $url = (string) $link->getAttribute('href');
                    if (! preg_match('~^https://www\.artsculturetrust\.wa\.gov\.au(/whats-on/productions/[a-z0-9-]+)/?$~iD', $url, $route)) {
                        continue;
                    }
                    foreach ($datesByRoute[$route[1]] ?? [] as $date) {
                        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date, $zone);
                        if ($parsed && $parsed->format('Y-m-d') === $date
                            && $parsed->format('F') === $heading
                            && (int) $parsed->format('j') === (int) $number
                            && ($weekday === '' || strcasecmp($weekday, $parsed->format('l')) === 0)) {
                            $years[$parsed->format('Y')] = true;
                        }
                    }
                }
            }
            if (count($years) === 1) {
                $month = DateTimeImmutable::createFromFormat('!F Y', $heading.' '.array_key_first($years), $zone);
                if ($month && $month->format('F Y') === $heading.' '.array_key_first($years)) {
                    return $month;
                }
            }
        }
        throw new RuntimeException('The official theatre calendar month heading needs review.');
    }

    private function hasClass(string $name): string
    {
        return 'contains(concat(" ", normalize-space(@class), " "), " '.$name.' ")';
    }
}
