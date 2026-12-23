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

/** Source-pinned, date-explicit performances from Ottawa Little Theatre's season. */
final class OttawaLittleTheatreCalendar
{
    public const URL = 'https://www.ottawalittletheatre.com/2027-season/';

    private const MONTHS = ['january' => 1, 'february' => 2, 'march' => 3, 'april' => 4,
        'may' => 5, 'june' => 6, 'july' => 7, 'august' => 8, 'september' => 9,
        'october' => 10, 'november' => 11, 'december' => 12];

    private array $issues = [];

    public function __construct(private SourceUrlPolicy $urls) {}

    public function reviewIssues(): array { return array_values(array_unique($this->issues)); }

    public function fetch(array $definition, EventSourceFetcher $fetcher): string
    {
        $this->guard($definition, self::URL);
        $deadline = microtime(true) + min(20.0, max(0.1, (float) ($definition['_timeout'] ?? 20.0)));
        $html = $fetcher->fetch([...$definition, 'format' => 'jsonld',
            '_timeout' => min(6.0, max(0.1, $deadline - microtime(true)))]);
        $cards = $this->cards($html);
        $rows = [];
        $attempted = 0;
        foreach ($cards as $card) {
            $cacheKey = 'events:ottawa-little-theatre:v1:'.hash('sha256', $card['url']);
            $saved = Cache::get($cacheKey);
            if (is_array($saved) && isset($saved['checked_at'], $saved['rows']) && is_array($saved['rows'])
                && $saved['checked_at'] > time() - 86400) {
                array_push($rows, ...$saved['rows']);
                continue;
            }
            if ($attempted >= 8 || $deadline - microtime(true) < 2.0) continue;
            $attempted++;
            try {
                $detail = $fetcher->fetch(['url' => $card['url'],
                    'allowed_hosts' => ['www.ottawalittletheatre.com'],
                    '_timeout' => min(2.5, max(0.1, $deadline - microtime(true) - .2))]);
                $show = $this->detailRows($detail, $card);
                array_push($rows, ...$show);
                if (($definition['_dry_run'] ?? false) !== true) {
                    Cache::put($cacheKey, ['checked_at' => time(), 'rows' => $show], now()->addDays(2));
                }
            } catch (Throwable $error) {
                if ($error instanceof SourceProviderCooldown
                    || preg_match('/Source returned HTTP (?:429|503)\b/', $error->getMessage())) throw $error;
                if (count($this->issues) < 20) $this->issues[] = 'One official play needs review: '.$error->getMessage();
            }
        }
        if ($rows === []) throw new RuntimeException('The official season has no corroborated future performances yet.');

        return json_encode(['events' => $rows, 'review_issues' => $this->reviewIssues()], JSON_THROW_ON_ERROR);
    }

    public function parse(string $body, string $sourceUrl, array $defaults): array
    {
        $this->issues = [];
        $this->guard($defaults, $sourceUrl);
        $data = json_decode($body, true, 32, JSON_THROW_ON_ERROR);
        if (! is_array($data) || ! is_array($data['events'] ?? null) || ! array_is_list($data['events'])
            || count($data['events']) > 300 || ! is_array($data['review_issues'] ?? null)) {
            throw new RuntimeException('The official season projection changed.');
        }
        $this->issues = array_slice(array_filter($data['review_issues'], 'is_string'), 0, 20);
        $seen = [];
        foreach ($data['events'] as $row) {
            if (! is_array($row) || ! preg_match('/^ottawa-little-theatre-[a-z0-9-]+-20\d{6}-\d{4}$/D', (string) ($row['id'] ?? ''))
                || isset($seen[$row['id']]) || ($row['country_code'] ?? null) !== 'CA'
                || ($row['city'] ?? null) !== 'Ottawa' || ($row['timezone'] ?? null) !== 'America/Toronto'
                || ! preg_match('~^https://www\.ottawalittletheatre\.com/[a-z0-9-]+/$~D', (string) ($row['source_url'] ?? ''))) {
                throw new RuntimeException('An official performance lost its identity or physical location.');
            }
            $this->urls->validate($row['artwork_url'] ?? '', ['www.ottawalittletheatre.com']);
            $seen[$row['id']] = true;
        }

        return $data['events'];
    }

    private function cards(string $html): array
    {
        $xpath = $this->document($html);
        $nodes = $xpath->query('//div[contains(concat(" ", normalize-space(@class), " "), " category-2027-season ") and contains(concat(" ", normalize-space(@class), " "), " fusion-post-grid ")]');
        if (! $nodes || $nodes->length < 2 || $nodes->length > 30) {
            throw new RuntimeException('The official season has no bounded production list.');
        }
        $cards = [];
        foreach ($nodes as $node) {
            $link = $xpath->query('.//h2[contains(concat(" ", normalize-space(@class), " "), " entry-title ")]/a[@href]', $node)?->item(0);
            if (! $link instanceof DOMElement) continue;
            $url = $link->getAttribute('href');
            $title = trim($link->textContent);
            if (! preg_match('~^https://www\.ottawalittletheatre\.com/[a-z0-9-]+/$~D', $url)
                || $title === '' || mb_strlen($title) > 190 || isset($cards[$url])) continue;
            $this->urls->validate($url, ['www.ottawalittletheatre.com']);
            $cards[$url] = ['url' => $url, 'title' => $title,
                'slug' => trim((string) parse_url($url, PHP_URL_PATH), '/')];
        }
        if (count($cards) < 2) throw new RuntimeException('The official season has fewer than two distinct plays.');

        return array_values($cards);
    }

    private function detailRows(string $html, array $card): array
    {
        $xpath = $this->document($html);
        $heading = trim((string) $xpath->evaluate('string(//h1[contains(concat(" ", normalize-space(@class), " "), " entry-title ")][1])'));
        if (VerifiedVenueIdentity::name($heading) !== VerifiedVenueIdentity::name($card['title'])) {
            throw new RuntimeException('The season title and official play detail disagree.');
        }
        $body = $xpath->query('//body')?->item(0);
        $markup = $body ? (string) $body->ownerDocument->saveHTML($body) : '';
        $markup = preg_replace('~<(?:script|style)\b[^>]*>.*?</(?:script|style)>~is', ' ', $markup);
        $markup = preg_replace('~</(?:p|div|li|h[1-6])>|<br\s*/?>~i', ' ', $markup);
        $text = preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($markup), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        if (! preg_match('/Performance Dates:\s*([A-Za-z]+)\s+(\d{1,2})\s*[–-]\s*(?:([A-Za-z]+)\s+)?(\d{1,2}),\s*(20\d{2})\s+Wednesdays to Saturdays at 7:30 p\.m\.\s+Matinee:\s+Sundays at 2:30 p\.m\./u', $text, $parts)) {
            throw new RuntimeException('The play has no complete, explicit regular performance schedule.');
        }
        $startMonth = self::MONTHS[strtolower($parts[1])] ?? null;
        $endMonth = self::MONTHS[strtolower($parts[3] ?: $parts[1])] ?? null;
        if (! $startMonth || ! $endMonth) throw new RuntimeException('The official play month is unrecognized.');
        $year = (int) $parts[5];
        $start = DateTimeImmutable::createFromFormat('!Y-m-d', sprintf('%04d-%02d-%02d', $year, $startMonth, (int) $parts[2]));
        $end = DateTimeImmutable::createFromFormat('!Y-m-d', sprintf('%04d-%02d-%02d', $year, $endMonth, (int) $parts[4]));
        if (! $start || ! $end || $start->format('Y-m-d') !== sprintf('%04d-%02d-%02d', $year, $startMonth, (int) $parts[2])
            || $end->format('Y-m-d') !== sprintf('%04d-%02d-%02d', $year, $endMonth, (int) $parts[4])
            || $end < $start || $end->getTimestamp() - $start->getTimestamp() > 31 * 86400) {
            throw new RuntimeException('The performance date range is invalid or unexpectedly long.');
        }
        $original = $xpath->evaluate('string(//meta[@property="og:image"]/@content)');
        if (! preg_match('~^https://www\.ottawalittletheatre\.com/wp-content/uploads/20\d\d/\d\d/[a-zA-Z0-9._-]+\.(?:jpe?g|png|webp)$~D', $original)
            || ! EventArtwork::isSpecific($original)) throw new RuntimeException('The play has no specific official artwork.');
        $artwork = $this->urls->validate($original, ['www.ottawalittletheatre.com']);
        $images = $xpath->query('//img[@srcset]');
        foreach ($images ?: [] as $image) {
            if ($image->getAttribute('src') !== $original) continue;
            if (preg_match('~(https://www\.ottawalittletheatre\.com/wp-content/uploads/20\d\d/\d\d/[^,\s]+)\s+600w~', $image->getAttribute('srcset'), $match)
                && preg_replace('/-\d+x\d+(?=\.[a-z]+$)/i', '', $match[1]) === $original) {
                $artwork = $this->urls->validate($match[1], ['www.ottawalittletheatre.com']);
            }
            break;
        }
        $rows = [];
        $zone = new DateTimeZone('America/Toronto');
        for ($day = $start; $day <= $end; $day = $day->modify('+1 day')) {
            $weekday = (int) $day->format('N');
            if (! in_array($weekday, [3, 4, 5, 6, 7], true)) continue;
            $time = $weekday === 7 ? '14:30' : '19:30';
            $wall = $day->format('Y-m-d').' '.$time;
            $local = DateTimeImmutable::createFromFormat('!Y-m-d H:i', $wall, $zone);
            if (! $local || $local->format('Y-m-d H:i') !== $wall
                || $local->getTimestamp() <= time() || $local->getTimestamp() > time() + 1095 * 86400) continue;
            $rows[] = ['id' => 'ottawa-little-theatre-'.$card['slug'].'-'.$day->format('Ymd').'-'.str_replace(':', '', $time),
                'source_url' => $card['url'], 'title' => $heading,
                'start_date' => $local->format(DATE_ATOM), 'end_date' => $day->format('Y-m-d'),
                'end_time_to_be_confirmed' => true, 'timezone' => 'America/Toronto',
                'location_type' => 'venue', 'venue_name' => 'Ottawa Little Theatre',
                'venue_address' => '400 King Edward Avenue, Ottawa, Ontario K1N 7M7, Canada',
                'city' => 'Ottawa', 'country_code' => 'CA',
                'external_ticket_url' => $card['url'], 'artwork_url' => $artwork];
        }
        return $rows;
    }

    private function document(string $html): DOMXPath
    {
        if (strlen($html) > EventSourceFetcher::MAX_BYTES || ! class_exists(DOMDocument::class)) {
            throw new RuntimeException('The official theatre page is too large or cannot be parsed.');
        }
        $previous = libxml_use_internal_errors(true);
        try {
            $dom = new DOMDocument;
            if (! $dom->loadHTML('<?xml encoding="UTF-8"?>'.$html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
                throw new RuntimeException('The official theatre page is unreadable.');
            }
            return new DOMXPath($dom);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    private function guard(array $definition, string $url): void
    {
        if ($url !== self::URL || ($definition['country_code'] ?? $definition['default_country_code'] ?? null) !== 'CA'
            || ($definition['city'] ?? $definition['default_city'] ?? null) !== 'Ottawa'
            || ($definition['timezone'] ?? $definition['default_timezone'] ?? null) !== 'America/Toronto'
            || ($definition['verified_venue_identity']['name'] ?? null) !== 'Ottawa Little Theatre'
            || ($definition['allowed_hosts'] ?? []) !== ['www.ottawalittletheatre.com']) {
            throw new RuntimeException('The reviewed Canadian theatre calendar identity changed.');
        }
    }
}
