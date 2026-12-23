<?php

namespace App\Services\EventSources;

use DateTimeImmutable;
use DateTimeZone;
use DOMDocument;
use DOMXPath;
use Illuminate\Support\Str;
use JsonException;
use RuntimeException;

/** Reviewed first-party Hubber show pages, with exact dated meeting records. */
final class HubberVenueCalendar
{
    public const MAX_DETAILS = 19;

    private const VENUES = [
        'www.foliesbergere.com' => [
            'name' => 'Folies Bergère', 'site' => 'hubber_site_foliesbergere8',
            'address' => '32 Rue Richer, 75009 Paris, France',
        ],
        'www.casinodeparis.fr' => [
            'name' => 'Casino de Paris', 'site' => 'hubber_site_casinodeparis8',
            'address' => '16 Rue de Clichy, 75009 Paris, France',
        ],
    ];

    private const MONTHS = [
        'janvier' => 1, 'février' => 2, 'mars' => 3, 'avril' => 4,
        'mai' => 5, 'juin' => 6, 'juillet' => 7, 'août' => 8,
        'septembre' => 9, 'octobre' => 10, 'novembre' => 11, 'décembre' => 12,
    ];

    private const WEEKDAYS = [
        'lundi' => 1, 'mardi' => 2, 'mercredi' => 3, 'jeudi' => 4,
        'vendredi' => 5, 'samedi' => 6, 'dimanche' => 7,
    ];

    private array $issues = [];

    private array $next = [];

    public function reviewIssues(): array
    {
        return $this->issues;
    }

    public function nextPageUrls(): array
    {
        return $this->next;
    }

    public function parse(string $body, string $url, array $defaults, ?DateTimeImmutable $reference = null): array
    {
        $this->issues = [];
        $this->next = [];
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        $venue = self::VENUES[$host] ?? null;
        if ($venue === null || ! str_starts_with($url, 'https://'.$host.'/fr')
            || ($defaults['timezone'] ?? null) !== 'Europe/Paris'
            || ($defaults['country_code'] ?? null) !== 'FR'
            || ($defaults['city'] ?? null) !== 'Paris'
            || ($defaults['venue_name'] ?? null) !== $venue['name']
            || ($defaults['allowed_hosts'] ?? null) !== [$host]
            || ($defaults['artwork_hosts'] ?? null) !== [$host]
            || ($defaults['ticket_hosts'] ?? null) !== [$host]) {
            throw new RuntimeException('Hubber calendar requires its reviewed first-party venue and timezone.');
        }
        if (strlen($body) > EventSourceFetcher::MAX_BYTES) {
            throw new RuntimeException('The official venue page is too large.');
        }
        $previous = libxml_use_internal_errors(true);
        try {
            $dom = new DOMDocument;
            if (! $dom->loadHTML('<?xml encoding="UTF-8"?>'.$body, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
                throw new RuntimeException('The official venue page is invalid HTML.');
            }
            $xpath = new DOMXPath($dom);
            $title = $this->plain($xpath->query('//head/title')?->item(0)?->textContent);
            if (! str_contains(Str::slug($title), Str::slug($venue['name']))
                || ! str_contains($body, '/sites/'.$venue['site'].'/files/')) {
                throw new RuntimeException('The first-party venue marker is absent.');
            }
            if (in_array($url, ['https://'.$host.'/fr', 'https://'.$host.'/fr/'], true)) {
                $this->index($xpath, $host, $reference);

                return [];
            }
            if (! $this->detailUrl($url, $host)) {
                throw new RuntimeException('The Hubber detail URL is outside the reviewed path.');
            }

            return $this->detail($xpath, $url, $host, $venue, $reference);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    private function index(DOMXPath $xpath, string $host, ?DateTimeImmutable $reference): void
    {
        $linksByUrl = [];
        $links = $xpath->query('//a[@href]');
        if ($links) {
            foreach ($links as $link) {
                $href = $link->getAttribute('href');
                $url = str_starts_with($href, '/fr/') ? 'https://'.$host.$href : $href;
                if ($this->detailUrl($url, $host)) {
                    $linksByUrl[$url] = true;
                }
                if (count($linksByUrl) >= 200) {
                    break;
                }
            }
        }
        $urls = array_keys($linksByUrl);
        if (count($urls) < 2) {
            throw new RuntimeException('The official Hubber index has fewer than two linked show pages.');
        }
        // A source pass fetches at most nineteen details. Advance the bounded
        // window once per UTC day so larger indexes are eventually covered.
        $day = intdiv(($reference ?? new DateTimeImmutable('now', new DateTimeZone('UTC')))->getTimestamp(), 86400);
        $offset = ($day * self::MAX_DETAILS) % count($urls);
        for ($index = 0; $index < min(self::MAX_DETAILS, count($urls)); $index++) {
            $this->next[] = $urls[($offset + $index) % count($urls)];
        }
    }

    private function detail(DOMXPath $xpath, string $url, string $host, array $venue,
        ?DateTimeImmutable $reference): array
    {
        $title = $this->plain($xpath->query('//h1[contains(concat(" ", normalize-space(@class), " "), " manifestation-title ")]')?->item(0)?->textContent);
        $publishedVenue = $this->plain($xpath->query('//*[contains(concat(" ", normalize-space(@class), " "), " manifestation-venue ")]')?->item(0)?->textContent);
        if ($title === '' || mb_strlen($title) > 191
            || Str::slug($publishedVenue) !== Str::slug($venue['name'])
            || preg_match('/\b(?:annul[ée]|report[ée]|cancelled|postponed)\b/iu', $title)) {
            $this->issues[] = 'A linked Hubber page lacks the reviewed venue and a current show title.';

            return [];
        }
        $artwork = null;
        $images = $xpath->query('//img[@src and @alt]');
        if ($images) {
            foreach ($images as $image) {
                $src = $image->getAttribute('src');
                $alt = $this->plain($image->getAttribute('alt'));
                if (preg_match('~^/sites/'.preg_quote($venue['site'], '~').'/files/(?!styles/)[a-zA-Z0-9._%/-]+\.(?:jpe?g|png|webp)$~iD', $src)
                    && str_contains(Str::slug($alt), Str::slug($title))
                    && str_contains(Str::slug($alt), Str::slug($venue['name']))
                    && EventArtwork::isSpecific($src)) {
                    $artwork = 'https://'.$host.$src;
                    break;
                }
            }
        }
        if ($artwork === null) {
            $this->issues[] = 'A linked Hubber show lacks matched first-party event artwork.';

            return [];
        }
        $fields = $xpath->query('//input[@name="meeting_calendar[calendar_events]" and @value]');
        if ($fields === false || $fields->length !== 1) {
            $this->issues[] = 'A linked Hubber show has no unique first-party meeting calendar.';

            return [];
        }
        try {
            $calendar = json_decode($fields->item(0)->getAttribute('value'), true, 16, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            $this->issues[] = 'A linked Hubber show has invalid meeting JSON.';

            return [];
        }
        $events = $calendar['events'] ?? null;
        if (! is_array($events) || ! array_is_list($events) || count($events) < 1 || count($events) > 200) {
            $this->issues[] = 'A linked Hubber show has no bounded occurrence list.';

            return [];
        }
        $zone = new DateTimeZone('Europe/Paris');
        $now = ($reference ?? new DateTimeImmutable('now', $zone))->setTimezone($zone);
        $horizon = $now->modify('+'.AnnouncedEventHorizon::days().' days');
        $rows = [];
        foreach ($events as $event) {
            $row = is_array($event) ? $this->occurrence($event, $url, $host, $title, $venue, $artwork, $zone, $now, $horizon) : null;
            if ($row === null) {
                $this->issues[] = 'A Hubber meeting lacked an exact current date, time, identity or same-host booking path.';
                continue;
            }
            if (isset($rows[$row['id']])) {
                $this->issues[] = 'A duplicate Hubber occurrence identity was held.';
                continue;
            }
            $rows[$row['id']] = $row;
        }

        return array_values($rows);
    }

    private function occurrence(array $event, string $url, string $host, string $title, array $venue,
        string $artwork, DateTimeZone $zone, DateTimeImmutable $now, DateTimeImmutable $horizon): ?array
    {
        $date = $event['date'] ?? null;
        $clock = $event['time_short'] ?? null;
        $id = $event['id'] ?? null;
        $product = $event['url'] ?? null;
        $publishedTitle = $this->plain($event['title'] ?? null);
        $full = mb_strtolower($this->plain($event['time'] ?? null));
        $status = $this->plain($event['classname'] ?? null).' '.$this->plain($event['infos'] ?? null);
        if (! is_string($date) || ! preg_match('/^20\d{2}-\d{2}-\d{2}$/D', $date)
            || ! is_string($clock) || ! preg_match('/^(?:0[8-9]|1\d|2[0-3]):[0-5]\d$/D', $clock)
            || ! is_string($id) || ! preg_match('/^[1-9]\d{0,11}$/D', $id)
            || ! is_string($product) || ! preg_match('~^/fr/product/[1-9]\d{0,11}/'.($host === 'www.foliesbergere.com' ? 'folies_bergere' : 'casino_de_paris').'/[a-z0-9_]+$~D', $product)
            || Str::slug($publishedTitle) !== Str::slug($title)
            || preg_match('/annul|report|cancel|postpon/iu', $status)
            || ! preg_match('/^(lundi|mardi|mercredi|jeudi|vendredi|samedi|dimanche) ([1-9]|[12]\d|3[01]) (janvier|février|mars|avril|mai|juin|juillet|août|septembre|octobre|novembre|décembre) (20\d{2}) - ([01]\d|2[0-3]):([0-5]\d)$/iu', $full, $parts)) {
            return null;
        }
        $wall = $date.' '.$clock;
        $start = DateTimeImmutable::createFromFormat('!Y-m-d H:i', $wall, $zone);
        if (! $start || $start->format('Y-m-d H:i') !== $wall || $start <= $now || $start > $horizon
            || (int) $start->format('j') !== (int) $parts[2]
            || (int) $start->format('n') !== self::MONTHS[$parts[3]]
            || (int) $start->format('Y') !== (int) $parts[4]
            || (int) $start->format('N') !== self::WEEKDAYS[$parts[1]]
            || $start->format('H:i') !== $parts[5].':'.$parts[6]) {
            return null;
        }

        return [
            'id' => 'hubber-'.$host.'-'.$id,
            'source_url' => $url, 'title' => $title,
            'start_date' => $start->format(DATE_ATOM),
            'end_date' => $date, 'end_time_to_be_confirmed' => true,
            'timezone' => 'Europe/Paris', 'location_type' => 'venue',
            'venue_name' => $venue['name'], 'venue_address' => $venue['address'],
            'city' => 'Paris', 'country_code' => 'FR',
            'event_status' => 'scheduled', 'artwork_url' => $artwork,
            'external_ticket_url' => ($event['is_sale'] ?? false) === true ? 'https://'.$host.$product : null,
        ];
    }

    private function detailUrl(string $url, string $host): bool
    {
        if (! preg_match('~^https://'.preg_quote($host, '~').'/fr/((?:[a-z0-9-]|%[0-9a-f]{2}){1,220})-Billetterie-Paris$~iD', $url, $match)) {
            return false;
        }
        // Encoded accents and punctuation occur in official slugs. Decoded
        // separators, traversal and controls must never become fetch paths.
        $slug = rawurldecode($match[1]);

        return preg_match("/^[\\p{L}\\p{N} ,’'-]+$/uD", $slug) === 1
            && ! str_contains($slug, '..');
    }

    private function plain(mixed $text): string
    {
        return trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags((string) $text), ENT_QUOTES | ENT_HTML5, 'UTF-8')) ?? '');
    }
}
