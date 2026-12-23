<?php

namespace App\Services\EventSources;

use DateTimeImmutable;
use DateTimeZone;
use DOMDocument;
use DOMElement;
use DOMXPath;
use Illuminate\Support\Facades\Cache;
use RuntimeException;
use Throwable;

/** First-party TNP sessions joined to each show's own first-party artwork. */
final class TnpVilleurbanneCalendar
{
    public const URL = 'https://www.tnp-villeurbanne.com/agenda/';

    private const MAX_DETAILS_PER_RUN = 8;

    private array $issues = [];

    public function reviewIssues(): array { return $this->issues; }

    public function fetch(array $definition, EventSourceFetcher $fetcher): string
    {
        $this->issues = [];
        $this->guardDefinition($definition);
        $deadline = microtime(true) + min(20.0, max(0.1, (float) ($definition['_timeout'] ?? 20)));
        $index = $fetcher->fetch([...$definition, 'format' => 'jsonld',
            '_timeout' => min(8.0, max(0.1, $deadline - microtime(true) - 1.0))]);
        $candidates = $this->index($index);
        $meta = [];
        $attempted = 0;
        foreach ($candidates as $candidate) {
            $url = $candidate['source_url'];
            if (array_key_exists($url, $meta)) {
                continue;
            }
            $key = 'events:tnp-show:v1:'.hash('sha256', $url);
            $cached = Cache::get($key);
            if (is_array($cached) && ($cached['checked_at'] ?? 0) > time() - 2 * 86400
                && is_array($cached['meta'] ?? null)) {
                $meta[$url] = $cached['meta'];
                continue;
            }
            if ($attempted >= self::MAX_DETAILS_PER_RUN || $deadline - microtime(true) < 1.5) {
                continue;
            }
            $attempted++;
            try {
                $detail = $fetcher->fetch(['url' => $url, 'allowed_hosts' => ['www.tnp-villeurbanne.com'],
                    '_timeout' => min(3.0, max(0.1, $deadline - microtime(true) - 0.2))]);
                $meta[$url] = $this->detail($detail);
                if (($definition['_dry_run'] ?? false) !== true) {
                    Cache::put($key, ['checked_at' => time(), 'meta' => $meta[$url]], now()->addDays(3));
                }
            } catch (Throwable $error) {
                if ($error instanceof SourceProviderCooldown
                    || preg_match('/Source returned HTTP (?:429|503)\b/', $error->getMessage())) {
                    throw $error;
                }
                if (count($this->issues) < 20) {
                    $this->issues[] = 'A first-party TNP show detail could not be reviewed: '.$url;
                }
            }
        }
        $rows = $this->assemble($candidates, $meta);
        if ($rows === []) {
            throw new RuntimeException('No complete upcoming TNP performance survived its official agenda and show details.');
        }

        return json_encode(['events' => $rows, 'review_issues' => $this->reviewIssues()], JSON_THROW_ON_ERROR);
    }

    /** Pure page join for fixture tests; production fetching uses the same guards. */
    public function fromPages(string $agenda, array $details, ?DateTimeImmutable $reference = null): array
    {
        $this->issues = [];
        $candidates = $this->index($agenda, $reference);
        $meta = [];
        foreach ($candidates as $candidate) {
            $url = $candidate['source_url'];
            if (! isset($meta[$url]) && is_string($details[$url] ?? null)) {
                $meta[$url] = $this->detail($details[$url]);
            }
        }

        return $this->assemble($candidates, $meta);
    }

    public function parse(string $body, string $sourceUrl, array $defaults): array
    {
        $this->issues = [];
        $this->guardDefaults($sourceUrl, $defaults);
        $payload = json_decode($body, true, 24, JSON_THROW_ON_ERROR);
        if (! is_array($payload) || ! is_array($payload['events'] ?? null)
            || ! array_is_list($payload['events']) || count($payload['events']) < 1
            || count($payload['events']) > 250 || ! is_array($payload['review_issues'] ?? null)) {
            throw new RuntimeException('TNP official agenda projection changed.');
        }
        $this->issues = array_slice(array_values(array_filter($payload['review_issues'], 'is_string')), 0, 20);
        $seen = [];
        foreach ($payload['events'] as $row) {
            if (! is_array($row)) {
                throw new RuntimeException('A TNP projection row is not an event.');
            }
            $start = is_string($row['start_date'] ?? null)
                ? DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:sP', $row['start_date']) : false;
            $local = $start ? $start->setTimezone(new DateTimeZone('Europe/Paris')) : null;
            $room = is_string($row['summary'] ?? null)
                ? str_replace(' at Théâtre National Populaire.', '', $row['summary']) : '';
            $expectedId = $local && is_string($row['source_url'] ?? null)
                ? 'tnp-'.substr(hash('sha256', $row['source_url'].'|'.$local->format('Y-m-d H:i').'|'.$room), 0, 40) : null;
            if (! preg_match('/^tnp-[a-f0-9]{40}$/D', (string) ($row['id'] ?? ''))
                || isset($seen[$row['id']]) || ($row['venue_name'] ?? null) !== 'Théâtre National Populaire'
                || ($row['city'] ?? null) !== 'Villeurbanne' || ($row['country_code'] ?? null) !== 'FR'
                || ($row['timezone'] ?? null) !== 'Europe/Paris'
                || ($row['venue_address'] ?? null) !== '8 Place Lazare-Goujon, 69100 Villeurbanne, France'
                || ! is_string($row['title'] ?? null) || trim($row['title']) === '' || mb_strlen($row['title']) > 191
                || ! preg_match('~^https://www\.tnp-villeurbanne\.com/spectacle/[a-z0-9-]+/$~D', (string) ($row['source_url'] ?? ''))
                || ! $this->officialImage((string) ($row['artwork_url'] ?? ''))
                || ! preg_match('/^20\d{2}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}[+-]\d{2}:\d{2}$/D', (string) ($row['start_date'] ?? ''))
                || ! in_array($row['summary'] ?? null, ['salle Roger-Planchon at Théâtre National Populaire.', 'salle Jean-Bouise at Théâtre National Populaire.'], true)
                || $local === null || $local->format(DATE_ATOM) !== $row['start_date']
                || ($row['end_date'] ?? null) !== $local->format('Y-m-d')
                || ($row['id'] ?? null) !== $expectedId
                || ! in_array($row['external_ticket_url'] ?? null, [null, $row['source_url']], true)) {
                throw new RuntimeException('A TNP session lost its reviewed date, room, artwork or link.');
            }
            $seen[$row['id']] = true;
        }

        return $payload['events'];
    }

    private function guardDefinition(array $definition): void
    {
        if (($definition['url'] ?? null) !== self::URL
            || ($definition['default_timezone'] ?? null) !== 'Europe/Paris'
            || ($definition['default_country_code'] ?? null) !== 'FR'
            || ($definition['default_city'] ?? null) !== 'Villeurbanne'
            || ($definition['default_venue_name'] ?? null) !== 'Théâtre National Populaire'
            || ! in_array('www.tnp-villeurbanne.com', $definition['allowed_hosts'] ?? [], true)) {
            throw new RuntimeException('TNP fetch requires its reviewed official source definition.');
        }
    }

    private function guardDefaults(string $url, array $defaults): void
    {
        if ($url !== self::URL || ($defaults['timezone'] ?? null) !== 'Europe/Paris'
            || ($defaults['country_code'] ?? null) !== 'FR'
            || ($defaults['city'] ?? null) !== 'Villeurbanne'
            || ($defaults['venue_name'] ?? null) !== 'Théâtre National Populaire') {
            throw new RuntimeException('TNP requires its reviewed agenda, venue and timezone.');
        }
    }

    private function index(string $html, ?DateTimeImmutable $reference = null): array
    {
        $xpath = $this->document($html);
        $pageTitle = trim((string) $xpath->evaluate('string(//head/title[1])'));
        if (! str_contains($pageTitle, 'Théâtre National Populaire')) {
            throw new RuntimeException('TNP venue identity is missing from the agenda.');
        }
        $days = $xpath->query('//li[contains(concat(" ", normalize-space(@class), " "), " agenda__month-day ")]');
        if ($days === false || $days->length < 2 || $days->length > 400) {
            throw new RuntimeException('The TNP agenda has no bounded repeatable dated days.');
        }
        $zone = new DateTimeZone('Europe/Paris');
        $now = ($reference ?? new DateTimeImmutable('now', $zone))->setTimezone($zone);
        $horizon = $now->modify('+'.AnnouncedEventHorizon::days().' days');
        $rows = [];
        foreach ($days as $day) {
            $dateNode = $xpath->query('./h3[contains(concat(" ", normalize-space(@class), " "), " agenda__month-day-title ")]//time[@datetime]', $day)?->item(0);
            $date = $dateNode instanceof DOMElement ? $dateNode->getAttribute('datetime') : '';
            if (! preg_match('/^20\d{2}-(?:0[1-9]|1[0-2])-(?:0[1-9]|[12]\d|3[01])$/D', $date)) {
                $this->issues[] = 'A TNP day lacks an exact four-digit year and calendar date.';
                continue;
            }
            if ($date < $now->format('Y-m-d')) {
                continue;
            }
            $occurrences = $xpath->query('./ul[contains(concat(" ", normalize-space(@class), " "), " agenda__month-day-posts ")]/li[contains(concat(" ", normalize-space(@class), " "), " agenda__month-day-post ")]', $day);
            foreach ($occurrences ?: [] as $occurrence) {
                if (! $occurrence instanceof DOMElement) {
                    continue;
                }
                $row = $this->indexCard($xpath, $occurrence, $date, $zone, $now, $horizon);
                if ($row === null) {
                    if (count($this->issues) < 20) {
                        $this->issues[] = 'A TNP performance has an unreviewed time, hall, show link or status.';
                    }
                    continue;
                }
                $rows[$row['id']] = $row;
            }
        }
        if ($rows === []) {
            throw new RuntimeException('The official TNP agenda has no exact future venue-bound performances.');
        }

        return array_values($rows);
    }

    private function indexCard(DOMXPath $xpath, DOMElement $card, string $date, DateTimeZone $zone,
        DateTimeImmutable $now, DateTimeImmutable $horizon): ?array
    {
        $timeNode = $xpath->query('.//time[contains(concat(" ", normalize-space(@class), " "), " agenda-manifestation-item__time ")][@datetime]', $card)?->item(0);
        $time = $timeNode instanceof DOMElement ? $timeNode->getAttribute('datetime') : '';
        $link = $xpath->query('.//a[contains(concat(" ", normalize-space(@class), " "), " agenda-manifestation-item__title ")][@href]', $card)?->item(0);
        $room = $this->plain($xpath->query('.//p[contains(concat(" ", normalize-space(@class), " "), " manifestation-place ")]', $card)?->item(0)?->textContent);
        $title = $this->plain($link?->textContent);
        $url = $link instanceof DOMElement ? trim($link->getAttribute('href')) : '';
        if (! preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/D', $time)
            || ! in_array($room, ['salle Roger-Planchon', 'salle Jean-Bouise'], true)
            || $title === '' || mb_strlen($title) > 191
            || ! preg_match('~^https://www\.tnp-villeurbanne\.com/spectacle/[a-z0-9-]+/$~D', $url)
            || preg_match('/\b(?:annul[ée]|report[ée]|cancelled|postponed)\b/iu', $this->plain($card->textContent))) {
            return null;
        }
        $wall = $date.' '.$time;
        $start = DateTimeImmutable::createFromFormat('!Y-m-d H:i', $wall, $zone);
        if (! $start || $start->format('Y-m-d H:i') !== $wall || $start <= $now || $start > $horizon) {
            return null;
        }
        $booking = false;
        foreach ($xpath->query('.//a[@href]', $card) ?: [] as $action) {
            $href = html_entity_decode(trim($action->getAttribute('href')), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            if (preg_match('~^https://indiv\.themisweb\.fr/0193/fEventChoiceIsMade\.aspx\?idstructure=0193&idevent=[1-9][0-9]{0,8}$~D', $href)) {
                $booking = true;
                break;
            }
        }

        return [
            'id' => 'tnp-'.substr(hash('sha256', $url.'|'.$wall.'|'.$room), 0, 40),
            'source_url' => $url, 'title' => $title,
            'start_date' => $start->format(DATE_ATOM),
            'end_date' => $date, 'end_time_to_be_confirmed' => true,
            'timezone' => 'Europe/Paris', 'location_type' => 'venue',
            'venue_name' => 'Théâtre National Populaire',
            'venue_address' => '8 Place Lazare-Goujon, 69100 Villeurbanne, France',
            'city' => 'Villeurbanne', 'country_code' => 'FR',
            'event_status' => 'scheduled',
            'summary' => $room.' at Théâtre National Populaire.',
            // The first-party show page carries the reviewed booking action.
            'external_ticket_url' => $booking ? $url : null,
        ];
    }

    private function detail(string $html): array
    {
        $xpath = $this->document($html);
        $title = $this->plain($xpath->query('//h1')?->item(0)?->textContent);
        $image = trim((string) $xpath->evaluate('string(//head/meta[@property="og:image"]/@content)'));
        if ($title === '' || mb_strlen($title) > 191 || ! $this->officialImage($image)) {
            throw new RuntimeException('A first-party TNP show lacks a matched title or specific official artwork.');
        }

        return ['title' => $title, 'image' => $image];
    }

    private function assemble(array $candidates, array $meta): array
    {
        $rows = [];
        $mismatches = [];
        foreach ($candidates as $candidate) {
            $show = $meta[$candidate['source_url']] ?? null;
            // A show deferred by the bounded per-run detail budget is pending,
            // rather than a failed review. A later refresh can fetch it.
            if (! is_array($show)) {
                continue;
            }
            if (VerifiedVenueIdentity::foldedName((string) ($show['title'] ?? ''))
                !== VerifiedVenueIdentity::foldedName($candidate['title'])) {
                if (! isset($mismatches[$candidate['source_url']]) && count($this->issues) < 20) {
                    $this->issues[] = 'A TNP performance has no corroborated same-title show artwork.';
                }
                $mismatches[$candidate['source_url']] = true;
                continue;
            }
            $candidate['artwork_url'] = $show['image'];
            $rows[$candidate['id']] = $candidate;
        }

        return array_values($rows);
    }

    private function officialImage(string $url): bool
    {
        return preg_match('~^https://www\.tnp-villeurbanne\.com/app/uploads/20\d{2}/(?:0[1-9]|1[0-2])/[a-zA-Z0-9_.%()\-]+\.(?:jpe?g|png|webp)$~iD', $url) === 1
            && EventArtwork::isSpecific($url);
    }

    private function document(string $html): DOMXPath
    {
        if ($html === '' || strlen($html) > EventSourceFetcher::MAX_BYTES) {
            throw new RuntimeException('A TNP page is empty or exceeds the bounded page limit.');
        }
        $previous = libxml_use_internal_errors(true);
        try {
            $dom = new DOMDocument;
            if (! $dom->loadHTML('<?xml encoding="UTF-8"?>'.$html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
                throw new RuntimeException('An official TNP page is invalid HTML.');
            }

            return new DOMXPath($dom);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    private function plain(?string $text): string
    {
        return trim(preg_replace('/\s+/u', ' ', (string) $text) ?? '');
    }
}
