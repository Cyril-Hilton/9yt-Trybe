<?php

namespace App\Services\EventSources;

use DateTimeImmutable;
use DateTimeZone;
use DOMDocument;
use DOMXPath;
use RuntimeException;

/** Dated show cards on Bridgeworks' own Hamilton venue homepage. */
final class BridgeworksCalendar
{
    public const URL = 'https://bridgeworks.ca/';
    private const ART_PREFIX = 'https://images.squarespace-cdn.com/content/v1/5fbd51ab8216760f3dffbabe/';
    private const TICKET_HOSTS = ['tixr.com', 'www.tixr.com', 'events.humanitix.com', 'feverup.com', 'admitone.com', 'www.admitone.com'];

    private array $issues = [];

    public function reviewIssues(): array { return $this->issues; }

    public function parse(string $body, string $url, array $defaults): array
    {
        $this->issues = [];
        if ($url !== self::URL || ($defaults['allowed_hosts'] ?? null) !== ['bridgeworks.ca']
            || ($defaults['timezone'] ?? null) !== 'America/Toronto'
            || ($defaults['country_code'] ?? null) !== 'CA'
            || strlen($body) > EventSourceFetcher::MAX_BYTES) {
            throw new RuntimeException('The official Bridgeworks calendar scope changed.');
        }
        $previous = libxml_use_internal_errors(true);
        try {
            $dom = new DOMDocument;
            if (! $dom->loadHTML('<?xml encoding="UTF-8">'.$body, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
                throw new RuntimeException('The official Bridgeworks calendar is unreadable.');
            }
            $xpath = new DOMXPath($dom);
            $cards = $xpath->query('//div[contains(concat(" ", normalize-space(@class), " "), " fe-block ")][.//h4]');
            if ($cards->length === 0 || $cards->length > 120) {
                throw new RuntimeException('The official Bridgeworks calendar card count changed.');
            }
            $rows = [];
            foreach ($cards as $card) {
                try {
                    $title = self::text($xpath->query('.//h4', $card)->item(0)?->textContent);
                    $dateLine = self::text($xpath->query('.//p', $card)->item(0)?->textContent);
                    if ($title === '' || mb_strlen($title) > 191 || ! preg_match('/^[A-Z]{3} [A-Z]{3,9} \d{1,2}, 20\d{2} • /u', $dateLine)) {
                        continue;
                    }
                    $start = $this->start($dateLine);
                    if ($start->getTimestamp() <= time() || $start->getTimestamp() > time() + 1095 * 86400) {
                        continue;
                    }
                    $imageBlock = $card->previousSibling;
                    while ($imageBlock && $imageBlock->nodeType !== XML_ELEMENT_NODE) {
                        $imageBlock = $imageBlock->previousSibling;
                    }
                    if (! $imageBlock || ! str_contains(' '.($imageBlock->attributes?->getNamedItem('class')?->nodeValue ?? '').' ', ' fe-block ')) {
                        throw new RuntimeException('A Bridgeworks show has no paired official artwork block.');
                    }
                    $art = trim((string) $xpath->query('.//img/@data-src', $imageBlock)->item(0)?->nodeValue);
                    if (! str_starts_with($art, self::ART_PREFIX)
                        || ! preg_match('~^'.preg_quote(self::ART_PREFIX, '~').'[a-z0-9-]{20,}/[^/?#]{1,220}\.(?:jpe?g|png|webp)$~iD', $art)
                        || ! EventArtwork::isSpecific($art)) {
                        throw new RuntimeException('A Bridgeworks show has no specific venue-owned poster.');
                    }
                    $ticket = null;
                    foreach ($xpath->query('.//a/@href', $card) as $href) {
                        $candidate = trim((string) $href->nodeValue);
                        $parts = parse_url($candidate);
                        if (is_array($parts) && ($parts['scheme'] ?? '') === 'https'
                            && in_array(strtolower($parts['host'] ?? ''), self::TICKET_HOSTS, true)) {
                            $ticket = $candidate;
                            break;
                        }
                    }
                    $id = 'bridgeworks-'.hash('sha256', mb_strtolower($title).'|'.$start->format('Y-m-d H:i:sP'));
                    $row = [
                        'id' => $id, 'source_url' => self::URL, 'title' => $title,
                        'start_date' => $start->format('Y-m-d\TH:i:sP'),
                        'end_date' => $start->format('Y-m-d'), 'end_time_to_be_confirmed' => true,
                        'timezone' => 'America/Toronto', 'location_type' => 'venue',
                        'venue_name' => 'Bridgeworks', 'venue_address' => '200 Caroline St. N., Hamilton, ON L8R 0A6',
                        'venue_latitude' => 43.2647924, 'venue_longitude' => -79.8725521,
                        'city' => 'Hamilton', 'region' => 'Ontario', 'country_code' => 'CA',
                        'artwork_url' => $art,
                    ];
                    if ($ticket !== null) {
                        $row['external_ticket_url'] = $ticket;
                    }
                    $rows[$id] = $row;
                } catch (RuntimeException $exception) {
                    if (count($this->issues) < 20) {
                        $this->issues[] = $exception->getMessage();
                    }
                }
            }
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
        if ($rows === []) {
            throw new RuntimeException('No complete, current Bridgeworks show survived review.');
        }

        return array_values($rows);
    }

    private function start(string $line): DateTimeImmutable
    {
        if (! preg_match('/^(MON|TUE|WED|THU|FRI|SAT|SUN) ([A-Z]{3,9}) (\d{1,2}), (20\d{2}) • (.+)$/uD', $line, $parts)) {
            throw new RuntimeException('A Bridgeworks show has no complete local date.');
        }
        $hours = $parts[5];
        if (preg_match('/\b(\d{1,2}(?::[0-5]\d)?\s*[AP]M)\s+SHOW\b/i', $hours, $match)) {
            $time = $match[1];
        } elseif (preg_match('/^(\d{1,2}(?::[0-5]\d)?\s*[AP]M)\s*[-–]\s*\d{1,2}(?::[0-5]\d)?\s*[AP]M$/iD', $hours, $match)) {
            $time = $match[1];
        } else {
            throw new RuntimeException('A Bridgeworks show lists doors only or an ambiguous start time.');
        }
        $month = ucfirst(strtolower(substr($parts[2], 0, 3)));
        $dateText = $month.' '.(int) $parts[3].', '.$parts[4].' '.strtoupper(preg_replace('/\s+/', '', $time));
        $zone = new DateTimeZone('America/Toronto');
        $parsed = DateTimeImmutable::createFromFormat('!M j, Y g:iA', $dateText, $zone)
            ?: DateTimeImmutable::createFromFormat('!M j, Y gA', $dateText, $zone);
        if (! $parsed || strtoupper($parsed->format('D')) !== $parts[1]
            || strtoupper($parsed->format('M')) !== strtoupper(substr($parts[2], 0, 3))
            || (int) $parsed->format('j') !== (int) $parts[3]
            || $parsed->format('Y') !== $parts[4]) {
            throw new RuntimeException('A Bridgeworks show date is invalid or contradicts its weekday.');
        }
        $wall = $parsed->format('Y-m-d H:i:s');
        $nominal = (new DateTimeImmutable($wall, new DateTimeZone('UTC')))->getTimestamp();
        $possible = [];
        foreach (array_unique(array_column($zone->getTransitions($nominal - 172800, $nominal + 172800), 'offset')) as $offset) {
            $candidate = (new DateTimeImmutable('@'.($nominal - $offset)))->setTimezone($zone);
            if ($candidate->format('Y-m-d H:i:s') === $wall) {
                $possible[$candidate->getTimestamp()] = true;
            }
        }
        if (count($possible) !== 1) {
            throw new RuntimeException('A Bridgeworks show time is ambiguous at a daylight-saving transition.');
        }

        return $parsed;
    }

    private static function text(?string $value): string
    {
        return trim(preg_replace('/\s+/u', ' ', html_entity_decode((string) $value, ENT_QUOTES | ENT_HTML5, 'UTF-8')) ?? '');
    }
}
