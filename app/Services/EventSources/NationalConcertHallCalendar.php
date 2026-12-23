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

/** Official NCH index and detail must agree on one precise Main Stage show. */
final class NationalConcertHallCalendar
{
    public const URL = 'https://www.nch.ie/all-events-listing/';

    private array $issues = [];

    public function __construct(private SourceUrlPolicy $urls) {}

    public function reviewIssues(): array { return array_values(array_unique($this->issues)); }

    public function fetch(array $definition, EventSourceFetcher $fetcher): string
    {
        $this->guard($definition, self::URL);
        $deadline = microtime(true) + min(20.0, max(0.1, (float) ($definition['_timeout'] ?? 20)));
        $index = $fetcher->fetch([...$definition, 'format' => 'jsonld',
            '_timeout' => min(8.0, max(.1, $deadline - microtime(true)))]);
        $cards = $this->cards($index);
        $rows = [];
        $attempted = 0;
        foreach ($cards as $card) {
            $key = 'events:nch-main-stage:v1:'.hash('sha256', $card['url']);
            $saved = Cache::get($key);
            if (is_array($saved) && ($saved['checked_at'] ?? 0) > time() - 86400 && is_array($saved['rows'] ?? null)) {
                array_push($rows, ...$saved['rows']);
                continue;
            }
            if ($attempted >= 6 || $deadline - microtime(true) < 2.5) continue;
            $attempted++;
            try {
                $detail = $fetcher->fetch(['url' => $card['url'], 'allowed_hosts' => ['www.nch.ie'],
                    '_timeout' => min(4.0, max(.1, $deadline - microtime(true) - .2))]);
                $show = $this->detailRow($detail, $card);
                if ($show !== null) $rows[] = $show;
                if (($definition['_dry_run'] ?? false) !== true) {
                    Cache::put($key, ['checked_at' => time(), 'rows' => $show ? [$show] : []], now()->addDays(2));
                }
            } catch (Throwable $error) {
                if ($error instanceof SourceProviderCooldown
                    || preg_match('/Source returned HTTP (?:429|503)\b/', $error->getMessage())) throw $error;
                if (count($this->issues) < 20) $this->issues[] = 'One official concert needs review: '.$error->getMessage();
            }
        }
        if ($rows === []) throw new RuntimeException('The official NCH listing has no corroborated future Main Stage concerts yet.');

        return json_encode(['events' => $rows, 'review_issues' => $this->reviewIssues()], JSON_THROW_ON_ERROR);
    }

    public function parse(string $body, string $sourceUrl, array $defaults): array
    {
        $this->issues = [];
        $this->guard($defaults, $sourceUrl);
        $data = json_decode($body, true, 32, JSON_THROW_ON_ERROR);
        if (! is_array($data) || ! is_array($data['events'] ?? null) || ! array_is_list($data['events'])
            || count($data['events']) > 60 || ! is_array($data['review_issues'] ?? null)) {
            throw new RuntimeException('The official NCH projection changed.');
        }
        $this->issues = array_slice(array_filter($data['review_issues'], 'is_string'), 0, 20);
        $seen = [];
        foreach ($data['events'] as $row) {
            if (! is_array($row) || ! preg_match('/^nch-[a-z0-9-]+-20\d{6}-\d{4}$/D', (string) ($row['id'] ?? ''))
                || isset($seen[$row['id']]) || ($row['country_code'] ?? null) !== 'IE'
                || ($row['city'] ?? null) !== 'Dublin' || ($row['timezone'] ?? null) !== 'Europe/Dublin'
                || ($row['venue_name'] ?? null) !== 'National Concert Hall'
                || ! preg_match('~^https://www\.nch\.ie/all-events-listing/[a-z0-9-]+/$~D', (string) ($row['source_url'] ?? ''))
                || ! preg_match('~^https://tickets\.nch\.ie/content/Images/NCH-2018/[A-Za-z0-9_./%+()-]+\.(?:jpe?g|png|webp)$~D', (string) ($row['artwork_url'] ?? ''))) {
                throw new RuntimeException('An official concert lost its exact date, artwork or venue identity.');
            }
            $this->urls->validate($row['artwork_url'], ['tickets.nch.ie']);
            $seen[$row['id']] = true;
        }

        return $data['events'];
    }

    private function cards(string $html): array
    {
        $xpath = $this->document($html);
        $nodes = $xpath->query('//div[contains(concat(" ", normalize-space(@class), " "), " feature-card ")]');
        if (! $nodes || $nodes->length < 2 || $nodes->length > 60) throw new RuntimeException('The official concert index changed.');
        $cards = [];
        foreach ($nodes as $node) {
            $link = $xpath->query('.//a[contains(concat(" ", normalize-space(@class), " "), " btn-ghost ")][@href]', $node)?->item(0);
            $title = trim((string) $xpath->evaluate('string(.//h2[contains(concat(" ", normalize-space(@class), " "), " title ")][1])', $node));
            $image = trim((string) $xpath->evaluate('string(.//div[contains(concat(" ", normalize-space(@class), " "), " card-img ")]//img/@src)', $node));
            $meta = $xpath->query('.//div[contains(concat(" ", normalize-space(@class), " "), " card-body ")]/p[contains(concat(" ", normalize-space(@class), " "), " meta ")]', $node);
            $date = $meta && $meta->length ? trim(preg_replace('/\s+/u', ' ', $meta->item($meta->length - 1)->textContent)) : '';
            if (! $link instanceof DOMElement || ! preg_match('~^/all-events-listing/([a-z0-9-]+)/$~D', $link->getAttribute('href'), $parts)
                || $title === '' || mb_strlen($title) > 190 || $date === ''
                || ! preg_match('~^https://tickets\.nch\.ie/content/Images/NCH-2018/[A-Za-z0-9_./%+()-]+\.(?:jpe?g|png|webp)$~D', $image)) continue;
            $url = 'https://www.nch.ie'.$link->getAttribute('href');
            $this->urls->validate($url, ['www.nch.ie']);
            $cards[$url] = ['url' => $url, 'slug' => $parts[1], 'title' => $title,
                'date' => $date, 'image' => $this->urls->validate($image, ['tickets.nch.ie'])];
        }
        if (count($cards) < 2) throw new RuntimeException('The official index has fewer than two clear concert cards.');

        return array_values($cards);
    }

    private function detailRow(string $html, array $card): ?array
    {
        $xpath = $this->document($html);
        $title = trim((string) $xpath->evaluate('string(//div[contains(concat(" ", normalize-space(@class), " "), " wrapper-title ")]//h1[1])'));
        if ($title === '' || VerifiedVenueIdentity::name($title) !== VerifiedVenueIdentity::name($card['title'])) {
            throw new RuntimeException('The official concert index and detail title disagree.');
        }
        $date = trim((string) $xpath->evaluate('string(//dt[normalize-space(.)="Date"]/following-sibling::dd[1])'));
        $time = trim((string) $xpath->evaluate('string(//dt[normalize-space(.)="Time"]/following-sibling::dd[1])'));
        $venue = trim((string) $xpath->evaluate('string(//dt[normalize-space(.)="Venue"]/following-sibling::dd[1])'));
        if ($venue !== 'Main Stage') {
            if (count($this->issues) < 20) $this->issues[] = 'A concert names an unreviewed room or offsite venue: '.$card['url'];
            return null;
        }
        if (! preg_match('/^(Monday|Tuesday|Wednesday|Thursday|Friday|Saturday|Sunday)\s+\d{1,2}\s+(Jan|Feb|Mar|Apr|May|Jun|Jul|Aug|Sep|Oct|Nov|Dec)\s+20\d{2}$/D', $date)
            || ! preg_match('/^\d{1,2}:\d{2}(?:AM|PM)$/D', $time)
            || $card['date'] !== $date.' '.$time) {
            if (count($this->issues) < 20) $this->issues[] = 'A concert has multiple or conflicting performance times: '.$card['url'];
            return null;
        }
        $zone = new DateTimeZone('Europe/Dublin');
        $start = DateTimeImmutable::createFromFormat('!l j M Y g:iA', $date.' '.$time, $zone);
        if (! $start || $start->format('l j M Y g:iA') !== $date.' '.$time
            || $start->getTimestamp() <= time() || $start->getTimestamp() > time() + 1095 * 86400) return null;
        if (! EventArtwork::isSpecific($card['image'])) throw new RuntimeException('The concert has no specific official artwork.');

        return [
            'id' => 'nch-'.$card['slug'].'-'.$start->format('Ymd-Hi'),
            'source_url' => $card['url'], 'title' => $title,
            'start_date' => $start->format(DATE_ATOM), 'end_date' => $start->format('Y-m-d'),
            'end_time_to_be_confirmed' => true, 'timezone' => 'Europe/Dublin',
            'location_type' => 'venue', 'venue_name' => 'National Concert Hall',
            'venue_address' => 'Earlsfort Terrace, Dublin 2, D02 N527, Ireland',
            'city' => 'Dublin', 'country_code' => 'IE',
            'external_ticket_url' => $card['url'], 'artwork_url' => $card['image'],
        ];
    }

    private function document(string $html): DOMXPath
    {
        if (strlen($html) > EventSourceFetcher::MAX_BYTES || ! class_exists(DOMDocument::class)) {
            throw new RuntimeException('The official concert page is too large or cannot be parsed.');
        }
        $previous = libxml_use_internal_errors(true);
        try {
            $dom = new DOMDocument;
            if (! $dom->loadHTML('<?xml encoding="UTF-8"?>'.$html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
                throw new RuntimeException('The official concert page is unreadable.');
            }
            return new DOMXPath($dom);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    private function guard(array $definition, string $url): void
    {
        if ($url !== self::URL || ($definition['country_code'] ?? $definition['default_country_code'] ?? null) !== 'IE'
            || ($definition['city'] ?? $definition['default_city'] ?? null) !== 'Dublin'
            || ($definition['timezone'] ?? $definition['default_timezone'] ?? null) !== 'Europe/Dublin'
            || ($definition['verified_venue_identity']['name'] ?? null) !== 'National Concert Hall'
            || ($definition['allowed_hosts'] ?? []) !== ['www.nch.ie']) {
            throw new RuntimeException('The reviewed Dublin concert hall identity changed.');
        }
    }
}
