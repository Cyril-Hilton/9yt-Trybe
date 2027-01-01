<?php

namespace App\Services\EventSources;

use DateTimeImmutable;
use DateTimeZone;
use DOMDocument;
use DOMXPath;
use RuntimeException;
use Throwable;

/** Venue-bound detail pages linked by Finlandia Hall's official event index. */
final class FinlandiaHallCalendar
{
    public const INDEX = 'https://www.finlandiatalo.fi/en/planning-an-event/upcoming-events/';
    private const HOST = 'www.finlandiatalo.fi';
    private const ZONE = 'Europe/Helsinki';
    private array $issues = [];

    public function __construct(private SourceUrlPolicy $urls) {}

    public function reviewIssues(): array { return $this->issues; }

    public function parse(string $body, string $url, array $defaults): array
    {
        $this->issues = [];
        if (! preg_match('~^https://www\.finlandiatalo\.fi/en/events/[a-z0-9][a-z0-9-]{0,150}/$~D', $url)
            || ($defaults['only_source_url'] ?? null) !== $url
            || ($defaults['allowed_hosts'] ?? null) !== [self::HOST]
            || ($defaults['timezone'] ?? null) !== self::ZONE
            || ($defaults['country_code'] ?? null) !== 'FI'
            || strlen($body) > EventSourceFetcher::MAX_BYTES) {
            throw new RuntimeException('The official Finlandia Hall detail scope changed.');
        }
        $previous = libxml_use_internal_errors(true);
        try {
            $dom = new DOMDocument;
            if (! $dom->loadHTML('<?xml encoding="UTF-8">'.$body, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
                throw new RuntimeException('The official Finlandia Hall detail is unreadable.');
            }
            $xpath = new DOMXPath($dom);
            $title = self::text($xpath->evaluate('string(//h1[contains(concat(" ", normalize-space(@class), " "), " entry-title ")][1])'));
            $shown = self::text($xpath->evaluate('string(//div[contains(concat(" ", normalize-space(@class), " "), " post-date ")][1])'));
            $venue = self::text($xpath->evaluate('string(//div[contains(concat(" ", normalize-space(@class), " "), " event-venue ")][1])'));
            if ($venue !== 'Finlandia Hall') {
                $this->issues[] = 'An event outside the verified Finlandia Hall room was excluded.';
                return [];
            }
            if ($title === '' || mb_strlen($title) > 191
                || ! preg_match('/^(Monday|Tuesday|Wednesday|Thursday|Friday|Saturday|Sunday) ([1-9]|[12][0-9]|3[01])\.([1-9]|1[0-2])\.(20[0-9]{2}), klo ([01]?[0-9]|2[0-3])\.([0-5][0-9])(?:[–-][0-2]?[0-9]\.[0-5][0-9])?$/uD', $shown, $parts)) {
                throw new RuntimeException('A Finlandia Hall show lacks one explicit local start time and venue.');
            }
            $zone = new DateTimeZone(self::ZONE);
            $wall = sprintf('%04d-%02d-%02d %02d:%02d:00', $parts[4], $parts[3], $parts[2], $parts[5], $parts[6]);
            $start = new DateTimeImmutable($wall, $zone);
            if ($start->format('Y-m-d H:i:s') !== $wall || $start->format('l') !== $parts[1]) {
                throw new RuntimeException('The official local show date is invalid.');
            }
            $nominal = (new DateTimeImmutable($wall, new DateTimeZone('UTC')))->getTimestamp();
            $possible = [];
            foreach (array_unique(array_column($zone->getTransitions($nominal - 172800, $nominal + 172800), 'offset')) as $offset) {
                $candidate = (new DateTimeImmutable('@'.($nominal - $offset)))->setTimezone($zone);
                if ($candidate->format('Y-m-d H:i:s') === $wall) $possible[$candidate->getTimestamp()] = true;
            }
            if (count($possible) !== 1) throw new RuntimeException('An ambiguous local show time needs review.');
            if ($start->getTimestamp() <= time() || $start->getTimestamp() > time() + 1095 * 86400) return [];
            if (preg_match_all('/\b20[0-9]{2}\b/', $title, $years)
                && count(array_unique($years[0])) > 0
                && (count(array_unique($years[0])) !== 1 || $years[0][0] !== $start->format('Y'))) {
                $this->issues[] = 'The event title year conflicts with its announced date.';
                return [];
            }

            $event = null;
            foreach ($xpath->query('//script[@type="application/ld+json"]') ?: [] as $script) {
                try { $json = json_decode((string) $script->textContent, true, 32, JSON_THROW_ON_ERROR); }
                catch (Throwable) { continue; }
                foreach (is_array($json['@graph'] ?? null) ? $json['@graph'] : [$json] as $node) {
                    if (is_array($node) && ($node['@type'] ?? null) === 'Event') {
                        if ($event !== null) throw new RuntimeException('The publisher supplies conflicting Event identities.');
                        $event = $node;
                    }
                }
            }
            $stamp = $event['startDate'] ?? null;
            $art = $event['image'][0] ?? null;
            if (! is_array($event) || ($event['url'] ?? null) !== $url
                || self::text($event['name'] ?? '') !== $title
                || ($event['eventStatus'] ?? null) !== 'https://schema.org/EventScheduled'
                || ($event['location']['name'] ?? null) !== 'Finlandia Hall'
                || VerifiedVenueIdentity::name((string) ($event['location']['address']['streetAddress'] ?? '')) !== 'mannerheimintie13e'
                || ($event['location']['address']['addressLocality'] ?? null) !== 'Helsinki'
                || ($event['location']['address']['addressCountry'] ?? null) !== 'FI'
                || ($event['organizer']['url'] ?? null) !== 'https://www.finlandiatalo.fi/en'
                || ! is_string($stamp) || $stamp !== $start->format('Y-m-d\TH:i:s').'+00:00'
                || ! is_string($art)
                || ! preg_match('~^https://www\.finlandiatalo\.fi/wp-content/uploads/[12][0-9]{3}/(?:0[1-9]|1[0-2])/[A-Za-z0-9._%/-]{1,240}\.(?:jpe?g|png|webp)$~iD', $art)
                || ! EventArtwork::isSpecific($art)) {
                $this->issues[] = 'An event detail lacks matching venue, local time or specific artwork.';
                return [];
            }
            $this->urls->validate($art, [self::HOST]);
            return [[
                'id' => 'finlandia-'.hash('sha256', $url.'|'.$start->format('c')),
                'source_url' => $url, 'title' => $title,
                'start_date' => $start->format('Y-m-d\TH:i:sP'), 'end_date' => $start->format('Y-m-d'),
                'end_time_to_be_confirmed' => true, 'timezone' => self::ZONE,
                'location_type' => 'venue', 'venue_name' => 'Finlandia Hall',
                'venue_address' => 'Mannerheimintie 13e, 00100 Helsinki, Finland',
                'venue_latitude' => 60.17606, 'venue_longitude' => 24.93346,
                'city' => 'Helsinki', 'region' => 'Uusimaa', 'country_code' => 'FI',
                'artwork_url' => $art, 'external_ticket_url' => null,
            ]];
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    private static function text(?string $value): string
    {
        return trim(preg_replace('/\s+/u', ' ', html_entity_decode((string) $value, ENT_QUOTES | ENT_HTML5, 'UTF-8')) ?? '');
    }
}
