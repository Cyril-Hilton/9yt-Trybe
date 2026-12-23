<?php

namespace App\Services\EventSources;

use DateTimeImmutable;
use DateTimeZone;
use DOMDocument;
use DOMXPath;
use Illuminate\Support\Facades\Cache;
use RuntimeException;
use Throwable;

/** A bounded, source-pinned reading of the official Vendelbohus programme. */
final class VendelbohusPublicCalendar
{
    public const URL = 'https://vendelbohus.dk/det-sker/';

    private const MONTHS = ['januar' => 1, 'februar' => 2, 'marts' => 3, 'april' => 4, 'maj' => 5, 'juni' => 6,
        'juli' => 7, 'august' => 8, 'september' => 9, 'oktober' => 10, 'november' => 11, 'december' => 12];

    private array $issues = [];

    public function __construct(private SourceUrlPolicy $urls) {}

    public function reviewIssues(): array { return array_values(array_unique($this->issues)); }

    public function fetch(array $definition, EventSourceFetcher $fetcher): string
    {
        $this->guard($definition, self::URL);
        $deadline = microtime(true) + min(20.0, max(0.1, (float) ($definition['_timeout'] ?? 20.0)));
        $body = $fetcher->fetch([...$definition, 'format' => 'jsonld', '_timeout' => min(6.0, max(0.1, $deadline - microtime(true)))]);
        if (strlen($body) > EventSourceFetcher::MAX_BYTES
            || ! preg_match('~\bwindow\.__EVENTS__\s*=\s*(\[.*?\]);~s', $body, $match)) {
            throw new RuntimeException('The official venue programme changed its bounded structure.');
        }
        $cards = json_decode($match[1], true, 32, JSON_THROW_ON_ERROR);
        if (! is_array($cards) || ! array_is_list($cards) || count($cards) < 2 || count($cards) > 100) {
            throw new RuntimeException('The official venue has no bounded repeatable programme.');
        }
        $rows = [];
        $attempted = 0;
        $seen = [];
        foreach ($cards as $card) {
            $id = $card['id'] ?? null;
            $path = $card['route']['path'] ?? null;
            $category = $card['kategori'] ?? null;
            $artPath = $card['billede'][0]['url'] ?? null;
            $date = $card['eventDate'] ?? null;
            if (! is_int($id) || $id < 1 || isset($seen[$id])
                || ! in_array($category, ['Musik', 'Teater', 'Comedy'], true)
                || ! is_string($path) || ! preg_match('~^/det-sker/events/[a-z0-9-]+/$~D', $path)
                || ! is_string($artPath) || ! preg_match('~^/media/[a-z0-9]+/[a-z0-9._-]+\.(?:jpe?g|png|webp)$~iD', $artPath)
                || ! is_string($date) || ! preg_match('/^20\d\d-\d\d-\d\dT\d\d:\d\d:\d\d$/D', $date)
                || ! is_string($card['name'] ?? null) || trim($card['name']) === '') {
                $this->note('An official card has an incomplete or unreviewed entertainment claim.');
                continue;
            }
            $seen[$id] = true;
            $url = 'https://vendelbohus.dk'.$path;
            $this->urls->validate($url, ['vendelbohus.dk']);
            $cacheKey = 'events:vendelbohus-show:v1:'.hash('sha256', $url);
            $saved = Cache::get($cacheKey);
            if (is_array($saved) && isset($saved['checked_at'], $saved['rows']) && is_array($saved['rows'])
                && $saved['checked_at'] > time() - 86400) {
                array_push($rows, ...$saved['rows']);
                continue;
            }
            if ($attempted >= 8 || $deadline - microtime(true) < 2.0) {
                continue;
            }
            $attempted++;
            try {
                $detail = $fetcher->fetch(['url' => $url, 'allowed_hosts' => ['vendelbohus.dk'],
                    '_timeout' => min(2.5, max(0.1, $deadline - microtime(true) - .2))]);
                $show = $this->detailRow($detail, $card, $url, $artPath);
                if ($show !== null) $rows[] = $show;
                if (($definition['_dry_run'] ?? false) !== true) {
                    Cache::put($cacheKey, ['checked_at' => time(), 'rows' => $show === null ? [] : [$show]], now()->addDays(2));
                }
            } catch (Throwable $exception) {
                if ($exception instanceof SourceProviderCooldown
                    || preg_match('/Source returned HTTP (?:429|503)\b/', $exception->getMessage())) throw $exception;
                $this->note('An official show detail needs review: '.$exception->getMessage());
            }
        }
        if ($rows === []) throw new RuntimeException('No corroborated upcoming venue performances were found.');

        return json_encode(['events' => $rows, 'review_issues' => $this->reviewIssues()], JSON_THROW_ON_ERROR);
    }

    public function parse(string $body, string $url, array $defaults): array
    {
        $this->guard($defaults, $url);
        $data = json_decode($body, true, 32, JSON_THROW_ON_ERROR);
        if (! is_array($data) || ! is_array($data['events'] ?? null) || ! array_is_list($data['events'])
            || count($data['events']) > 100 || ! is_array($data['review_issues'] ?? null)) {
            throw new RuntimeException('The official programme projection changed.');
        }
        $this->issues = array_slice(array_filter($data['review_issues'], 'is_string'), 0, 20);
        $seen = [];
        foreach ($data['events'] as $index => $row) {
            if (! is_array($row) || ! preg_match('/^vendelbohus-[1-9][0-9]{0,9}$/D', (string) ($row['id'] ?? ''))
                || isset($seen[$row['id']]) || ($row['country_code'] ?? null) !== 'DK'
                || ($row['city'] ?? null) !== 'Hjørring' || ($row['timezone'] ?? null) !== 'Europe/Copenhagen'
                || ! preg_match('~^https://vendelbohus\.dk/det-sker/events/[a-z0-9-]+/$~D', (string) ($row['source_url'] ?? ''))) {
                throw new RuntimeException('An official venue show lost its identity or location.');
            }
            $originalArtwork = $this->urls->validate($row['artwork_url'] ?? '', ['vendelbohus.dk']);
            // The publisher serves its own bounded WebP transform, also used
            // on its event pages. Keep the source path and flyer identity;
            // replace the multi-megabyte original at the display boundary.
            if (! preg_match('~^https://vendelbohus\.dk/media/[a-z0-9]+/[a-z0-9._-]+\.(?:jpe?g|png|webp)$~iD', $originalArtwork)) {
                throw new RuntimeException('The official artwork path changed.');
            }
            $data['events'][$index]['artwork_url'] = $this->urls->validate($originalArtwork.'?width=700&height=700&format=webp&quality=80', ['vendelbohus.dk']);
            $seen[$row['id']] = true;
        }

        return $data['events'];
    }

    private function detailRow(string $html, array $card, string $url, string $artPath): ?array
    {
        if (strlen($html) > EventSourceFetcher::MAX_BYTES || ! class_exists(DOMDocument::class)) {
            throw new RuntimeException('The official show detail is too large or cannot be parsed.');
        }
        $previous = libxml_use_internal_errors(true);
        try {
            $dom = new DOMDocument;
            if (! $dom->loadHTML('<?xml encoding="UTF-8"?>'.$html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
                throw new RuntimeException('The official show detail is unreadable.');
            }
            $xpath = new DOMXPath($dom);
            $title = trim($xpath->evaluate('string(//div[@id="eventTopContent"]/h1[1])'));
            $claim = trim($xpath->evaluate('string(//strong[@id="eventTopContentDate"])'));
            $image = $xpath->evaluate('string(//div[@id="eventTopImage"]/img[1]/@src)');
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
        if (VerifiedVenueIdentity::name($title) !== VerifiedVenueIdentity::name($card['name'])
            || ! preg_match('/^(\d{1,2})\.\s*([\pL]+)\s*(20\d{2})\s*kl\.\s*([01]?\d|2[0-3]):([0-5]\d)$/uD', $claim, $parts)
            || ! isset(self::MONTHS[mb_strtolower($parts[2] ?? '')])
            || ! str_starts_with($image, $artPath)
            || ! in_array(substr($image, strlen($artPath), 1), ['', '?'], true)) {
            throw new RuntimeException('The indexed title, date or artwork disagrees with its show detail.');
        }
        $day = (int) $parts[1]; $month = self::MONTHS[mb_strtolower($parts[2])]; $year = (int) $parts[3];
        $wall = sprintf('%04d-%02d-%02d %02d:%02d', $year, $month, $day, (int) $parts[4], (int) $parts[5]);
        if (! str_starts_with($card['eventDate'], substr($wall, 0, 10))) {
            throw new RuntimeException('The official index and detail dates disagree.');
        }
        $local = DateTimeImmutable::createFromFormat('!Y-m-d H:i', $wall, new DateTimeZone('Europe/Copenhagen'));
        if (! $local || $local->format('Y-m-d H:i') !== $wall || $local->getTimestamp() <= time()
            || $local->getTimestamp() > time() + 1095 * 86400) return null;
        $artwork = $this->urls->validate('https://vendelbohus.dk'.$artPath, ['vendelbohus.dk']);
        if (! EventArtwork::isSpecific($artwork)) throw new RuntimeException('The show artwork is generic.');

        return ['id' => 'vendelbohus-'.$card['id'], 'source_url' => $url, 'title' => $title,
            'start_date' => $local->format(DATE_ATOM), 'end_date' => $local->format('Y-m-d'),
            'end_time_to_be_confirmed' => true, 'timezone' => 'Europe/Copenhagen',
            'location_type' => 'venue', 'venue_name' => 'Vendelbohus',
            'venue_address' => 'Nørregade 22, 9800 Hjørring, Denmark', 'city' => 'Hjørring', 'country_code' => 'DK',
            'external_ticket_url' => $url, 'artwork_url' => $artwork];
    }

    private function guard(array $definition, string $url): void
    {
        if ($url !== self::URL || ($definition['country_code'] ?? $definition['default_country_code'] ?? null) !== 'DK'
            || ($definition['city'] ?? $definition['default_city'] ?? null) !== 'Hjørring'
            || ($definition['timezone'] ?? $definition['default_timezone'] ?? null) !== 'Europe/Copenhagen'
            || ($definition['verified_venue_identity']['name'] ?? null) !== 'Vendelbohus'
            || ($definition['allowed_hosts'] ?? []) !== ['vendelbohus.dk']) {
            throw new RuntimeException('The reviewed Danish venue identity changed.');
        }
    }

    private function note(string $message): void
    {
        if (count($this->issues) < 20) $this->issues[] = mb_substr($message, 0, 300);
    }
}
