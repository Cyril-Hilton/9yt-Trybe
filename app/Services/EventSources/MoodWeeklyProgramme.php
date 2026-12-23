<?php

namespace App\Services\EventSources;

use Carbon\CarbonImmutable;
use DOMDocument;
use DOMElement;
use DOMXPath;
use RuntimeException;

/** Explicit standing weekly programme, not independent dated announcements. */
class MoodWeeklyProgramme
{
    public const URL = 'https://moodbaraccra.com/';

    public const CSS_URL = 'https://moodbaraccra.com/css/moodbaraccra.css';

    public const MAX_FRESH_SECONDS = 900;

    public const HORIZON_DAYS = 14;

    private const SERIES = [
        'caribbean-thursday' => ['selector' => '.featured-events', 'class' => null, 'image' => 'mood-caribbean.png'],
        'redroom' => ['selector' => '.featured-events.redroom', 'class' => 'redroom', 'image' => 'mood-events-3.jpg'],
        'house-therapy' => ['selector' => '.featured-events.house-therapy', 'class' => 'house-therapy', 'image' => 'mood-house-therapy.png'],
        'sundays' => ['selector' => '.featured-events.sundays', 'class' => 'sundays', 'image' => 'mood-events-1.jpg'],
        'after-midnight' => ['selector' => '.featured-events.aftermidnight', 'class' => 'aftermidnight', 'image' => 'mood-aftermidnight.png'],
    ];

    private const DAYS = ['MONDAY' => 1, 'TUESDAY' => 2, 'WEDNESDAY' => 3, 'THURSDAY' => 4, 'FRIDAY' => 5, 'SATURDAY' => 6, 'SUNDAY' => 7];

    public function __construct(private EventSourceFetcher $fetcher) {}

    /** Every extension first obtains the live official page and its official stylesheet. */
    public function fetch(array $definition): array
    {
        $this->definition($definition);
        $budget = min(5, max(0.2, (float) ($definition['_timeout'] ?? 5) / 2));
        $fetchDefinition = $definition;
        unset($fetchDefinition['programme_adapter']);
        $html = $this->fetcher->fetch([...$fetchDefinition, 'url' => self::URL, 'format' => 'jsonld', '_timeout' => $budget]);
        $css = $this->fetcher->fetch([...$fetchDefinition, 'url' => self::CSS_URL, 'format' => 'jsonld', '_timeout' => $budget]);

        return $this->read($html, $css, CarbonImmutable::now('UTC'), $definition);
    }

    /** Public for isolated fixtures; callers must supply the actual completed-fetch timestamp. */
    public function read(string $html, string $css, CarbonImmutable $fetchedAt, array $definition): array
    {
        $this->definition($definition);
        $now = CarbonImmutable::now('UTC');
        if ($fetchedAt->gt($now) || $fetchedAt->lt($now->subSeconds(self::MAX_FRESH_SECONDS))) {
            throw new RuntimeException('A fresh successful official programme fetch is required before extending dates.');
        }
        $programme = $this->programme($html, $css);
        $expected = $definition['programme_fingerprint'] ?? '';
        if (! is_string($expected) || ! preg_match('/^[a-f0-9]{64}$/D', $expected)
            || ! hash_equals($expected, $this->hash($programme))) {
            throw new RuntimeException('The published weekly programme changed; hold date extension for programme review.');
        }
        $today = $now->setTimezone('Africa/Accra')->startOfDay();
        $horizon = $now->addDays(self::HORIZON_DAYS);
        $rows = [];
        foreach ($programme as $key => $night) {
            for ($offset = -1; $offset <= self::HORIZON_DAYS; $offset++) {
                $date = $today->addDays($offset);
                if ($date->dayOfWeekIso !== $night['weekday']) {
                    continue;
                }
                $start = $date->addMinutes($night['start_minute']);
                $end = $date->addMinutes($night['end_minute']);
                if ($night['end_minute'] < $night['start_minute']) {
                    $end = $end->addDay();
                }
                if ($end->lte($now) || $start->gte($horizon)) {
                    continue;
                }
                $rows[] = [
                    'id' => 'mood-weekly/'.$key.'/'.$date->toDateString(),
                    'source_url' => self::URL,
                    'title' => $night['name'].' at MOOD Bar',
                    'summary' => "MOOD Bar's regular ".$date->format('l')." programme. Check the venue's official page for special editions, line-ups and changes.",
                    'overview' => "This is part of MOOD Bar's published weekly programme, rather than a separate one-off announcement for this date. See the official venue page or contact the venue for the latest line-up and reservations.",
                    'start_date' => $start->toIso8601String(),
                    'end_date' => $end->toIso8601String(),
                    'timezone' => 'Africa/Accra',
                    'time_to_be_confirmed' => false,
                    'end_time_to_be_confirmed' => false,
                    'venue_name' => 'MOOD Bar Accra',
                    'venue_address' => 'Danquah Circle, Ring Road, Osu, Accra, Ghana',
                    'city' => 'Accra',
                    'region' => 'Greater Accra',
                    'country_code' => 'GH',
                    'location_type' => 'venue',
                    'artwork_url' => 'https://moodbaraccra.com/images/'.$night['image'],
                    'external_ticket_url' => $night['reservation_url'],
                    'external_reservation_phone' => '+233256865333',
                    'event_status' => 'scheduled',
                ];
            }
        }
        usort($rows, fn ($a, $b) => strcmp($a['start_date'], $b['start_date']));

        return $rows;
    }

    /** A reviewer records this semantic fingerprint after verifying names, times and actual artwork. */
    public function fingerprint(string $html, string $css): string
    {
        return $this->hash($this->programme($html, $css));
    }

    private function definition(array $definition): void
    {
        if (($definition['url'] ?? '') !== self::URL || ($definition['allowed_hosts'] ?? []) !== ['moodbaraccra.com']
            || ($definition['artwork_hosts'] ?? []) !== ['moodbaraccra.com'] || ($definition['ticket_hosts'] ?? []) !== ['wa.me']
            || empty($definition['enabled']) || empty($definition['official']) || empty($definition['auto_publish'])) {
            throw new RuntimeException('MOOD weekly programmes require the reviewed exact official source configuration.');
        }
    }

    private function programme(string $html, string $css): array
    {
        if (strlen($html) > EventSourceFetcher::MAX_BYTES || strlen($css) > EventSourceFetcher::MAX_BYTES) {
            throw new RuntimeException('The official programme exceeds its bounded page size.');
        }
        $previous = libxml_use_internal_errors(true);
        try {
            $document = new DOMDocument;
            if (! $document->loadHTML($html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
                throw new RuntimeException('The official programme could not be read.');
            }
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
        $xpath = new DOMXPath($document);
        if ($xpath->query('//link[@rel="stylesheet" and @href="css/moodbaraccra.css"]')->length !== 1) {
            throw new RuntimeException('The official programme stylesheet changed; artwork review is required.');
        }
        $blocks = $xpath->query('//*[contains(concat(" ", normalize-space(@class), " "), " featured-boss ")]');
        if ($blocks->length !== count(self::SERIES) || ! str_contains(VerifiedVenueIdentity::name($document->textContent), 'danquahcircleringroadosu')) {
            throw new RuntimeException('The official venue or weekly programme structure changed; review is required.');
        }
        $result = [];
        foreach ($blocks as $block) {
            $heading = $xpath->query('.//h3', $block);
            $times = $xpath->query('.//p[contains(concat(" ", normalize-space(@class), " "), " paragraph-11 ")]', $block);
            $visual = $xpath->query('.//*[contains(concat(" ", normalize-space(@class), " "), " featured-events ")]', $block);
            $reservations = $xpath->query('.//a[contains(concat(" ", normalize-space(@class), " "), " main-button-white ")]', $block);
            if ($heading->length !== 1 || $times->length !== 1 || $visual->length !== 1 || $reservations->length !== 1) {
                throw new RuntimeException('The official weekly programme has missing or ambiguous fields.');
            }
            $classes = preg_split('/\s+/', trim($visual->item(0)->getAttribute('class')));
            $key = null;
            foreach (self::SERIES as $candidate => $item) {
                if ($item['class'] === null ? $classes === ['featured-events'] : in_array($item['class'], $classes, true)) {
                    if ($key !== null) {
                        throw new RuntimeException('The programme artwork mapping is ambiguous.');
                    }
                    $key = $candidate;
                }
            }
            if ($key === null || isset($result[$key])) {
                throw new RuntimeException('The official programme contains an unknown or repeated night.');
            }
            $time = strtoupper($this->text($xpath, $times->item(0)));
            if (! preg_match('/^(MONDAY|TUESDAY|WEDNESDAY|THURSDAY|FRIDAY|SATURDAY|SUNDAY)S\s+FROM\s+(\d{1,2})(?::(\d{2}))?\s*(AM|PM)\s*-\s*(\d{1,2})(?::(\d{2}))?\s*(AM|PM)$/D', $time, $match)) {
                throw new RuntimeException('An explicit weekly day and start/end clock time are required.');
            }
            $start = $this->minutes($match[2], $match[3], $match[4]);
            $end = $this->minutes($match[5], $match[6], $match[7]);
            if ($start === $end) {
                throw new RuntimeException('Equal programme start and end times are ambiguous.');
            }
            $reservation = html_entity_decode($reservations->item(0)->getAttribute('href'), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            if ($reservation !== 'https://wa.me/233256865333?text=Hi%20there,%20I%27d%20like%20to%20make%20a%20reservation') {
                throw new RuntimeException('The official reservation destination changed; review is required.');
            }
            $item = self::SERIES[$key];
            preg_match_all('/(?<![\w.-])'.preg_quote($item['selector'], '/').'\s*\{([^}]+)\}/s', $css, $rules);
            $images = [];
            foreach ($rules[1] as $rule) {
                if (preg_match('/background-image\s*:\s*([^;]+)/i', $rule, $background)) {
                    preg_match_all('/url\(\s*[\'"]?([^\'"\)\s]+)[\'"]?\s*\)/i', $background[1], $urls);
                    $images = [...$images, ...$urls[1]];
                }
            }
            if (array_values(array_unique($images)) !== ['../images/'.$item['image']]) {
                throw new RuntimeException('The programme flyer mapping changed; hold new dates for artwork review.');
            }
            $result[$key] = ['name' => $this->text($xpath, $heading->item(0)), 'weekday' => self::DAYS[$match[1]], 'start_minute' => $start,
                'end_minute' => $end, 'image' => $item['image'], 'reservation_url' => $reservation];
        }
        ksort($result);

        return $result;
    }

    private function text(DOMXPath $xpath, DOMElement $node): string
    {
        $parts = [];
        foreach ($xpath->query('.//text()', $node) as $text) {
            $parts[] = $text->textContent;
        }

        return trim(preg_replace('/\s+/u', ' ', implode(' ', $parts)));
    }

    private function minutes(string $hours, string $minutes, string $period): int
    {
        if ((int) $hours < 1 || (int) $hours > 12 || (int) $minutes > 59) {
            throw new RuntimeException('Invalid published weekly clock time.');
        }

        return ((int) $hours % 12 + ($period === 'PM' ? 12 : 0)) * 60 + (int) $minutes;
    }

    private function hash(array $programme): string
    {
        return hash('sha256', json_encode($programme, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }
}
