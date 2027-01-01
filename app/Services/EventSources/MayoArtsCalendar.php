<?php

namespace App\Services\EventSources;

use DateTimeImmutable;
use DateTimeZone;
use DOMDocument;
use DOMXPath;
use RuntimeException;
use Throwable;

/** Complete, single-performance cards on MPAC's own dated show index. */
final class MayoArtsCalendar
{
    public const URL = 'https://www.mayoarts.org/events/';
    private const HOST = 'www.mayoarts.org';
    private const ZONE = 'America/New_York';

    private array $issues = [];

    public function reviewIssues(): array { return $this->issues; }

    public function __construct(private SourceUrlPolicy $urls) {}

    public function parse(string $body, string $url, array $defaults): array
    {
        $this->issues = [];
        if ($url !== self::URL || ($defaults['allowed_hosts'] ?? null) !== [self::HOST]
            || ($defaults['timezone'] ?? null) !== self::ZONE
            || ($defaults['country_code'] ?? null) !== 'US'
            || strlen($body) > EventSourceFetcher::MAX_BYTES) {
            throw new RuntimeException('The official MPAC calendar scope changed.');
        }
        $this->requireIdentity($body);
        $previous = libxml_use_internal_errors(true);
        try {
            $dom = new DOMDocument;
            if (! $dom->loadHTML('<?xml encoding="UTF-8">'.$body, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
                throw new RuntimeException('The official MPAC calendar is unreadable.');
            }
            $xpath = new DOMXPath($dom);
            $cards = $xpath->query('//main[@id="events"]//div[contains(concat(" ", normalize-space(@class), " "), " show ") and contains(concat(" ", normalize-space(@class), " "), " excerpt ")]');
            if (! $cards || $cards->length < 2 || $cards->length > 160) {
                throw new RuntimeException('The official MPAC show-card layout changed.');
            }
            $rows = [];
            foreach ($cards as $card) {
                try {
                    $detail = trim((string) $xpath->evaluate('string(.//a[contains(concat(" ", normalize-space(@class), " "), " image ")][1]/@href)', $card));
                    $headingUrl = trim((string) $xpath->evaluate('string(.//a[h3][1]/@href)', $card));
                    $title = self::text($xpath->evaluate('string(.//h3[1])', $card));
                    if (! preg_match('~^https://www\.mayoarts\.org/shows/[a-z0-9][a-z0-9-]{0,150}/$~D', $detail)
                        || $headingUrl !== $detail || $title === '' || mb_strlen($title) > 191
                        || preg_match('/\b(?:cancelled|canceled|postponed)\b/i', $title)) {
                        throw new RuntimeException('A show card lacks a safe, named official detail page.');
                    }
                    $this->urls->validate($detail, [self::HOST]);
                    $date = self::text($xpath->evaluate('string(.//div[contains(concat(" ", normalize-space(@class), " "), " datetime ")][1])', $card));
                    $start = $this->singleStart($date);
                    if ($start->getTimestamp() <= time() || $start->getTimestamp() > time() + 1095 * 86400) {
                        continue;
                    }
                    $art = trim((string) $xpath->evaluate('string(.//a[contains(concat(" ", normalize-space(@class), " "), " image ")][1]/img[1]/@data-lazy-src)', $card));
                    if (! preg_match('~^https://www\.mayoarts\.org/wp-content/uploads/[12][0-9]{3}/(?:0[1-9]|1[0-2])/[A-Za-z0-9._%/-]{1,240}\.(?:jpe?g|png|webp)$~iD', $art)
                        || ! EventArtwork::isSpecific($art)) {
                        throw new RuntimeException('A show card lacks specific official artwork.');
                    }
                    $this->urls->validate($art, [self::HOST]);
                    $ticket = trim((string) $xpath->evaluate('string(.//a[contains(concat(" ", normalize-space(@class), " "), " tickets ")][1]/@href)', $card));
                    if ($ticket !== '' && ! preg_match('~^https://secure\.mayoarts\.org/[0-9]{1,12}/[0-9]{1,12}$~D', $ticket)) {
                        throw new RuntimeException('A booking link left the verified ticketing pattern.');
                    }
                    if ($ticket !== '') {
                        $this->urls->validate($ticket, ['secure.mayoarts.org']);
                    }
                    $id = 'mayoarts-'.hash('sha256', $detail.'|'.$start->format('c'));
                    $rows[$id] = [
                        'id' => $id, 'source_url' => $detail, 'title' => $title,
                        'start_date' => $start->format('Y-m-d\TH:i:sP'),
                        'end_date' => $start->format('Y-m-d'), 'end_time_to_be_confirmed' => true,
                        'timezone' => self::ZONE, 'location_type' => 'venue',
                        'venue_name' => 'Mayo Performing Arts Center',
                        'venue_address' => '100 South Street, Morristown, NJ 07960',
                        'venue_latitude' => 40.794340, 'venue_longitude' => -74.477970,
                        'city' => 'Morristown', 'region' => 'New Jersey', 'country_code' => 'US',
                        'external_ticket_url' => $ticket !== '' ? $ticket : null, 'artwork_url' => $art,
                    ];
                } catch (RuntimeException $error) {
                    if (count($this->issues) < 30) $this->issues[] = $error->getMessage();
                }
            }
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
        if ($rows === []) {
            throw new RuntimeException('No complete, current MPAC show survived review.');
        }

        return array_values($rows);
    }

    private function requireIdentity(string $body): void
    {
        preg_match_all('~<script\b[^>]*\btype\s*=\s*[\'"]application/ld\+json[\'"][^>]*>(.*?)</script\s*>~is', $body, $scripts);
        foreach ($scripts[1] as $script) {
            try {
                $document = json_decode($script, true, 32, JSON_THROW_ON_ERROR);
            } catch (Throwable) {
                continue;
            }
            if (! is_array($document)) continue;
            $graph = is_array($document['@graph'] ?? null) ? $document['@graph'] : [];
            foreach ([$document, ...$graph] as $node) {
                if (! is_array($node) || ($node['@type'] ?? null) !== 'PerformingArtsTheater'
                    || VerifiedVenueIdentity::name((string) ($node['name'] ?? '')) !== 'mayoperformingartscenter'
                    || ($node['url'] ?? null) !== 'https://www.mayoarts.org'
                    || VerifiedVenueIdentity::name((string) ($node['address']['streetAddress'] ?? '')) !== '100southstreet'
                    || VerifiedVenueIdentity::name((string) ($node['address']['addressLocality'] ?? '')) !== 'morristown'
                    || ($node['address']['addressRegion'] ?? null) !== 'NJ'
                    || ($node['address']['postalCode'] ?? null) !== '07960'
                    || ! is_numeric($node['geo']['latitude'] ?? null) || ! is_numeric($node['geo']['longitude'] ?? null)) {
                    continue;
                }
                if (VerifiedVenueIdentity::distance(40.7941, -74.4781,
                    (float) $node['geo']['latitude'], (float) $node['geo']['longitude']) <= .2) {
                    return;
                }
            }
        }
        throw new RuntimeException('The official MPAC venue identity changed.');
    }

    private function singleStart(string $value): DateTimeImmutable
    {
        if (! preg_match('/^(Mon|Tue|Wed|Thu|Fri|Sat|Sun) (Jan|Feb|Mar|Apr|May|Jun|Jul|Aug|Sep|Oct|Nov|Dec) ([1-9]|[12][0-9]|3[01]), (20[0-9]{2}) @ (1[0-2]|[1-9]):([0-5][0-9]) (am|pm)$/iD', $value, $parts)) {
            throw new RuntimeException('A show needs one explicit date and start time.');
        }
        $zone = new DateTimeZone(self::ZONE);
        $stamp = $parts[2].' '.$parts[3].', '.$parts[4].' '.$parts[5].':'.$parts[6].' '.strtolower($parts[7]);
        $parsed = DateTimeImmutable::createFromFormat('!M j, Y g:i a', $stamp, $zone);
        if (! $parsed || $parsed->format('D M j, Y @ g:i a') !== $value) {
            throw new RuntimeException('The official show date is invalid.');
        }
        $wall = $parsed->format('Y-m-d H:i:s');
        $nominal = (new DateTimeImmutable($wall, new DateTimeZone('UTC')))->getTimestamp();
        $possible = [];
        foreach (array_unique(array_column($zone->getTransitions($nominal - 172800, $nominal + 172800), 'offset')) as $offset) {
            $candidate = (new DateTimeImmutable('@'.($nominal - $offset)))->setTimezone($zone);
            if ($candidate->format('Y-m-d H:i:s') === $wall) $possible[$candidate->getTimestamp()] = true;
        }
        if (count($possible) !== 1) {
            throw new RuntimeException('A show time is ambiguous at a daylight-saving transition.');
        }

        return $parsed;
    }

    private static function text(?string $value): string
    {
        return trim(preg_replace('/\s+/u', ' ', html_entity_decode((string) $value, ENT_QUOTES | ENT_HTML5, 'UTF-8')) ?? '');
    }
}
