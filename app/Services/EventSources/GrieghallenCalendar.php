<?php

namespace App\Services\EventSources;

use DateTimeImmutable;
use DateTimeZone;
use RuntimeException;

/** One-response, dated repertoire from the concert hall's own events page. */
final class GrieghallenCalendar
{
    public const URL = 'https://www.grieghallen.no/en/events/';
    private const CDN = 'st-3e7unmpj5a.nf.cdn.netflexapp.com';

    private array $issues = [];

    public function reviewIssues(): array { return $this->issues; }

    public function parse(string $body, string $url, array $defaults): array
    {
        if ($url !== self::URL || ($defaults['allowed_hosts'] ?? null) !== ['www.grieghallen.no']
            || ($defaults['timezone'] ?? $defaults['default_timezone'] ?? null) !== 'Europe/Oslo'
            || ($defaults['country_code'] ?? $defaults['default_country_code'] ?? null) !== 'NO'
            || ($defaults['verified_venue_identity']['name'] ?? null) !== 'Grieghallen') {
            throw new RuntimeException('The vetted Grieghallen calendar identity changed.');
        }
        $this->issues = [];
        if (! preg_match('/\bcdnUrl:\s*"'.preg_quote(self::CDN, '/').'"/', $body)) {
            throw new RuntimeException('The official venue artwork host changed.');
        }
        $anchor = strpos($body, 'eventListing: {');
        $start = $anchor === false ? false : strpos($body, 'events: [', $anchor);
        if ($start === false || $start - $anchor > 2500) {
            throw new RuntimeException('The official Grieghallen event list changed.');
        }
        $shows = json_decode($this->arrayAt($body, $start + strlen('events: ')), true, 32, JSON_THROW_ON_ERROR);
        if (! is_array($shows) || ! array_is_list($shows) || count($shows) < 2 || count($shows) > 300) {
            throw new RuntimeException('The official venue event list changed shape.');
        }
        $zone = new DateTimeZone('Europe/Oslo');
        $rows = [];
        foreach ($shows as $show) {
            if (! is_array($show) || ($show['showAnyways'] ?? false) === true
                || ($show['fullDayFrom'] ?? null) !== null || ($show['fullDayTo'] ?? null) !== null
                || ($show['ticketStatus']['type'] ?? null) === 'danger') continue;
            $id = $show['id'] ?? null;
            $title = trim(html_entity_decode(strip_tags((string) ($show['name'] ?? '')), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            $path = (string) ($show['url'] ?? '');
            $image = (string) ($show['image'] ?? '');
            $dates = $show['eventDatesList'] ?? null;
            if (! is_int($id) || $id < 1 || $title === '' || mb_strlen($title) > 190
                || ! preg_match('~^/en/events/[a-z0-9-]+/$~D', $path)
                || ! preg_match('~^[0-9]{8,12}/[A-Za-z0-9._%+() -]+\.(?:jpe?g|png|webp)$~iD', $image)
                || ! EventArtwork::isSpecific($image)
                || ! is_array($dates) || ! array_is_list($dates) || $dates === [] || count($dates) > 100) {
                $this->issue('An official calendar card has incomplete title, detail, artwork or dated performances.');
                continue;
            }
            $converted = [];
            foreach ($dates as $date) {
                $raw = (string) ($date['dateTime'] ?? '');
                if (! preg_match('/^20[0-9]{2}-[01][0-9]-[0-3][0-9]T[0-2][0-9]:[0-5][0-9]:[0-5][0-9]\.000000Z$/D', $raw)) {
                    $this->issue('A performance has no explicit UTC instant.');
                    continue 2;
                }
                $instant = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s.u\Z', $raw, new DateTimeZone('UTC'));
                if (! $instant || $instant->format('Y-m-d\TH:i:s.u\Z') !== $raw) {
                    $this->issue('A performance UTC instant is invalid.');
                    continue 2;
                }
                $converted[] = $instant->setTimezone($zone);
            }
            $first = min($converted)->format('Y-m-d H:i:s');
            $last = max($converted)->format('Y-m-d H:i:s');
            if ($first !== ($show['firstEventDate'] ?? null) || $last !== ($show['lastEventDate'] ?? null)) {
                $this->issue('The official UTC dates disagree with the venue-local dates.');
                continue;
            }
            $art = 'https://'.self::CDN.'/media/rc/1200x630/'.$image;
            foreach ($dates as $index => $date) {
                $instant = $converted[$index];
                if ($instant->getTimestamp() <= time() || $instant->getTimestamp() > time() + 1095 * 86400) continue;
                $dateId = (string) ($date['id'] ?? '');
                if (! preg_match('/^[a-f0-9]{32}$/D', $dateId)) {
                    $this->issue('A dated performance has no stable identity.');
                    continue;
                }
                $key = 'grieghallen-'.$id.'-'.$dateId;
                if (isset($rows[$key])) {
                    $this->issue('The official calendar repeats a performance identity.');
                    continue;
                }
                $booking = (string) (($date['ticketUrl'] ?? null) ?: ($show['ticketUrl'] ?? ''));
                $ticket = preg_match('~^https://(?:www\.ticketmaster\.no|billett\.fib\.no|billetter\.harmonien\.no|tix\.no)/[^\s<>"\']+$~D', $booking)
                    ? $booking : null;
                if ($booking !== '' && $ticket === null) $this->issue('A ticket link needs venue-source review.');
                $rows[$key] = [
                    'id' => $key, 'source_url' => 'https://www.grieghallen.no'.$path,
                    'title' => $title, 'start_date' => $instant->format(DATE_ATOM),
                    'end_date' => $instant->format('Y-m-d'), 'end_time_to_be_confirmed' => true,
                    'timezone' => 'Europe/Oslo', 'location_type' => 'venue',
                    'venue_name' => 'Grieghallen',
                    'venue_address' => 'Edvard Griegs Plass 1, 5015 Bergen, Norway',
                    'city' => 'Bergen', 'country_code' => 'NO',
                    'external_ticket_url' => $ticket, 'artwork_url' => $art,
                ];
            }
        }
        if ($rows === []) throw new RuntimeException('No complete upcoming performances remain on the official Grieghallen calendar.');
        if (count($rows) > 190) {
            uasort($rows, static fn ($a, $b) => strcmp($a['start_date'], $b['start_date']));
            $this->issue('The distant tail of the venue calendar exceeds this bounded refresh window.');
            $rows = array_slice($rows, 0, 190, true);
        }

        return array_values($rows);
    }

    private function arrayAt(string $body, int $start): string
    {
        if (($body[$start] ?? '') !== '[') throw new RuntimeException('The event list no longer begins with JSON.');
        $depth = 0; $quoted = false; $escaped = false;
        for ($index = $start, $length = strlen($body); $index < $length; $index++) {
            $character = $body[$index];
            if ($quoted) {
                if ($escaped) $escaped = false;
                elseif ($character === '\\') $escaped = true;
                elseif ($character === '"') $quoted = false;
            } elseif ($character === '"') {
                $quoted = true;
            } elseif ($character === '[') {
                $depth++;
            } elseif ($character === ']' && --$depth === 0) {
                return substr($body, $start, $index - $start + 1);
            }
        }
        throw new RuntimeException('The venue event list is incomplete.');
    }

    private function issue(string $message): void
    {
        if (count($this->issues) < 20) $this->issues[] = $message;
    }
}
