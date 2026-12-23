<?php

namespace App\Services\EventSources;

use DateTimeImmutable;
use DOMDocument;
use DOMElement;
use DOMXPath;
use Illuminate\Support\Facades\Cache;
use RuntimeException;
use Throwable;

/** Read only dated shows corroborated by 3Arena's own event detail pages. */
final class ThreeArenaPublicCalendar
{
    public const URL = 'https://3arena.ie/events';

    private array $issues = [];

    public function __construct(private SourceUrlPolicy $urls) {}

    public function reviewIssues(): array { return array_values(array_unique($this->issues)); }

    public function fetch(array $definition, EventSourceFetcher $fetcher): string
    {
        $this->guard($definition, self::URL);
        $deadline = microtime(true) + min(20.0, max(0.1, (float) ($definition['_timeout'] ?? 20)));
        $index = $fetcher->fetch([...$definition, 'format' => 'jsonld',
            '_timeout' => min(8.0, max(0.1, $deadline - microtime(true)))]);
        $cards = $this->cards($index);
        $rows = [];
        $attempted = 0;
        foreach ($cards as $card) {
            $key = 'events:3arena:v1:'.hash('sha256', $card['url']);
            $saved = Cache::get($key);
            if (is_array($saved) && ($saved['checked_at'] ?? 0) > time() - 86400 && is_array($saved['rows'] ?? null)) {
                array_push($rows, ...$saved['rows']);
                continue;
            }
            if ($attempted >= 6 || $deadline - microtime(true) < 2.5) continue;
            $attempted++;
            try {
                $detail = $fetcher->fetch(['url' => $card['url'], 'allowed_hosts' => ['3arena.ie'],
                    '_timeout' => min(4.0, max(0.1, $deadline - microtime(true) - .2))]);
                $show = $this->detailRows($detail, $card);
                array_push($rows, ...$show);
                if (($definition['_dry_run'] ?? false) !== true) {
                    Cache::put($key, ['checked_at' => time(), 'rows' => $show], now()->addDays(2));
                }
            } catch (Throwable $error) {
                if ($error instanceof SourceProviderCooldown
                    || preg_match('/Source returned HTTP (?:429|503)\b/', $error->getMessage())) throw $error;
                if (count($this->issues) < 20) $this->issues[] = 'One official show needs review: '.$error->getMessage();
            }
        }
        if ($rows === []) throw new RuntimeException('The official arena listing has no corroborated future shows yet.');

        return json_encode(['events' => $rows, 'review_issues' => $this->reviewIssues()], JSON_THROW_ON_ERROR);
    }

    public function parse(string $body, string $sourceUrl, array $defaults): array
    {
        $this->issues = [];
        $this->guard($defaults, $sourceUrl);
        $data = json_decode($body, true, 32, JSON_THROW_ON_ERROR);
        if (! is_array($data) || ! is_array($data['events'] ?? null) || ! array_is_list($data['events'])
            || count($data['events']) > 200 || ! is_array($data['review_issues'] ?? null)) {
            throw new RuntimeException('The official arena projection changed.');
        }
        $this->issues = array_slice(array_filter($data['review_issues'], 'is_string'), 0, 20);
        $seen = [];
        foreach ($data['events'] as $row) {
            if (! is_array($row) || ! preg_match('/^three-arena-[a-z0-9-]+-20\d{6}$/D', (string) ($row['id'] ?? ''))
                || isset($seen[$row['id']]) || ($row['country_code'] ?? null) !== 'IE'
                || ($row['city'] ?? null) !== 'Dublin' || ($row['timezone'] ?? null) !== 'Europe/Dublin'
                || ($row['time_to_be_confirmed'] ?? null) !== true
                || ! preg_match('~^https://3arena\.ie/events/[a-z0-9-]+$~D', (string) ($row['source_url'] ?? ''))
                || ! preg_match('~^https://3arena\.ie/images/uploads/events/_resize/[A-Za-z0-9_.-]+\.(?:jpe?g|png|webp)$~D', (string) ($row['artwork_url'] ?? ''))) {
                throw new RuntimeException('An official show lost its identity, date status or physical location.');
            }
            $this->urls->validate($row['artwork_url'], ['3arena.ie']);
            $seen[$row['id']] = true;
        }

        return $data['events'];
    }

    private function cards(string $html): array
    {
        $xpath = $this->document($html);
        $nodes = $xpath->query('//*[contains(concat(" ", normalize-space(@class), " "), " listing__wrapper ")]//noscript/a[@href]');
        if (! $nodes || $nodes->length < 2 || $nodes->length > 250) {
            throw new RuntimeException('The arena has no bounded official show list.');
        }
        $cards = [];
        foreach ($nodes as $node) {
            if (! $node instanceof DOMElement) continue;
            $url = trim($node->getAttribute('href'));
            $title = trim(preg_replace('/\s+/u', ' ', $node->textContent));
            if (! preg_match('~^https://3arena\.ie/events/([a-z0-9-]+)$~D', $url, $parts)
                || $title === '' || mb_strlen($title) > 190 || isset($cards[$url])) continue;
            $this->urls->validate($url, ['3arena.ie']);
            $cards[$url] = ['url' => $url, 'slug' => $parts[1], 'title' => $title];
        }
        if (count($cards) < 2) throw new RuntimeException('The arena has fewer than two distinct show pages.');

        return array_values($cards);
    }

    private function detailRows(string $html, array $card): array
    {
        $xpath = $this->document($html);
        $heading = trim((string) $xpath->evaluate('string(//section[contains(concat(" ", normalize-space(@class), " "), " hero-banner ")]//h1[contains(concat(" ", normalize-space(@class), " "), " hero-banner__heading ")][1])'));
        if ($heading === '' || VerifiedVenueIdentity::name($heading) !== VerifiedVenueIdentity::name($card['title'])) {
            throw new RuntimeException('The official list and show title disagree.');
        }
        $image = (string) $xpath->evaluate('string(//section[contains(concat(" ", normalize-space(@class), " "), " hero-banner ")]//img[contains(concat(" ", normalize-space(@class), " "), " hero-banner__source ")]/@src)');
        if (! preg_match('~^https://3arena\.ie/images/uploads/events/_resize/[A-Za-z0-9_.-]+\.(?:jpe?g|png|webp)$~D', $image)
            || ! EventArtwork::isSpecific($image)) throw new RuntimeException('The official show has no specific artwork.');
        $image = $this->urls->validate($image, ['3arena.ie']);
        $dateColumns = $xpath->query('//section[contains(concat(" ", normalize-space(@class), " "), " hero-banner ")]//div[contains(concat(" ", normalize-space(@class), " "), " hero-strip__col ")][.//span[contains(concat(" ", normalize-space(@class), " "), " hero-strip__title ") and normalize-space(.)="Dates and Door Times"]]');
        if (! $dateColumns || $dateColumns->length !== 1) throw new RuntimeException('The show has no distinct date panel.');
        $rows = [];
        $dates = $xpath->query('.//span[contains(concat(" ", normalize-space(@class), " "), " hero-strip__sub-title ")]', $dateColumns->item(0));
        foreach ($dates ?: [] as $span) {
            if (! $span instanceof DOMElement || stripos($span->textContent, 'Sold Out') !== false) continue;
            $strong = $xpath->query('./strong', $span)?->item(0);
            $label = trim($strong?->textContent ?? '');
            if (! preg_match('/^(Mon|Tue|Wed|Thu|Fri|Sat|Sun)\s+(\d{1,2})\s+(Jan|Feb|Mar|Apr|May|Jun|Jul|Aug|Sep|Oct|Nov|Dec)\s+(20\d{2})$/D', $label)) {
                if (count($this->issues) < 20) $this->issues[] = 'An arena show date needs review: '.$card['url'];
                continue;
            }
            $day = DateTimeImmutable::createFromFormat('!D j M Y', $label);
            if (! $day || $day->format('D j M Y') !== $label || $day->getTimestamp() < strtotime('today')
                || $day->getTimestamp() > strtotime('+1095 days')) continue;
            $date = $day->format('Y-m-d');
            $rows[] = [
                'id' => 'three-arena-'.$card['slug'].'-'.$day->format('Ymd'),
                'source_url' => $card['url'], 'title' => $heading,
                'start_date' => $date, 'end_date' => $date,
                'time_to_be_confirmed' => true, 'end_time_to_be_confirmed' => true,
                'timezone' => 'Europe/Dublin', 'location_type' => 'venue', 'venue_name' => '3Arena',
                'venue_address' => '3Arena, North Wall Quay, Dublin 1, D01 EW90, Ireland',
                'city' => 'Dublin', 'country_code' => 'IE',
                'external_ticket_url' => $card['url'], 'artwork_url' => $image,
            ];
        }
        if (count($rows) > 20) throw new RuntimeException('The official show lists too many dates on one page.');

        return $rows;
    }

    private function document(string $html): DOMXPath
    {
        if (strlen($html) > EventSourceFetcher::MAX_BYTES || ! class_exists(DOMDocument::class)) {
            throw new RuntimeException('The arena page is too large or cannot be parsed.');
        }
        $previous = libxml_use_internal_errors(true);
        try {
            $dom = new DOMDocument;
            if (! $dom->loadHTML('<?xml encoding="UTF-8"?>'.$html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
                throw new RuntimeException('The arena page is unreadable.');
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
            || ($definition['verified_venue_identity']['name'] ?? null) !== '3Arena'
            || ($definition['allowed_hosts'] ?? []) !== ['3arena.ie']) {
            throw new RuntimeException('The reviewed Dublin arena identity changed.');
        }
    }
}
