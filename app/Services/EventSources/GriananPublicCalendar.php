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

/** Strict same-publisher event guide and show-time corroboration for An Grianán Theatre. */
final class GriananPublicCalendar
{
    public const URL = 'https://angrianan.com/events/';

    private array $issues = [];

    public function __construct(private SourceUrlPolicy $urls) {}

    public function reviewIssues(): array { return array_values(array_unique($this->issues)); }

    public function fetch(array $definition, EventSourceFetcher $fetcher): string
    {
        $this->guard($definition, self::URL);
        $deadline = microtime(true) + min(20.0, max(0.1, (float) ($definition['_timeout'] ?? 20.0)));
        $html = $fetcher->fetch([...$definition, 'format' => 'jsonld', '_timeout' => min(6.0, max(0.1, $deadline - microtime(true)))]);
        $cards = $this->cards($html);
        $rows = [];
        $attempted = 0;
        foreach ($cards as $card) {
            $cacheKey = 'events:grianan-show:v1:'.hash('sha256', $card['url']);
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
                $detail = $fetcher->fetch(['url' => $card['url'], 'allowed_hosts' => ['angrianan.com'],
                    '_timeout' => min(2.5, max(0.1, $deadline - microtime(true) - .2))]);
                $show = $this->detailRows($detail, $card);
                array_push($rows, ...$show);
                if (($definition['_dry_run'] ?? false) !== true) {
                    Cache::put($cacheKey, ['checked_at' => time(), 'rows' => $show], now()->addDays(2));
                }
            } catch (Throwable $exception) {
                if ($exception instanceof SourceProviderCooldown
                    || preg_match('/Source returned HTTP (?:429|503)\\b/', $exception->getMessage())) {
                    throw $exception;
                }
                if (count($this->issues) < 20) {
                    $this->issues[] = 'One official show detail needs review: '.$exception->getMessage();
                }
            }
        }
        if ($rows === []) {
            throw new RuntimeException('The official event guide has no corroborated future show times yet.');
        }

        return json_encode(['events' => $rows, 'review_issues' => $this->reviewIssues()], JSON_THROW_ON_ERROR);
    }

    public function parse(string $body, string $sourceUrl, array $defaults): array
    {
        $this->issues = [];
        $this->guard($defaults, $sourceUrl);
        $data = json_decode($body, true, 32, JSON_THROW_ON_ERROR);
        if (! is_array($data) || ! is_array($data['events'] ?? null) || ! array_is_list($data['events'])
            || count($data['events']) > 200 || ! is_array($data['review_issues'] ?? null)) {
            throw new RuntimeException('The official show projection changed its bounded structure.');
        }
        $this->issues = array_slice(array_filter($data['review_issues'], 'is_string'), 0, 20);
        $seen = [];
        $rows = [];
        foreach ($data['events'] as $row) {
            if (! is_array($row) || ! is_string($row['id'] ?? null) || isset($seen[$row['id']])
                || ! preg_match('~^https://angrianan\.com/event/[a-z0-9-]+/?$~iD', (string) ($row['source_url'] ?? ''))
                || ($row['country_code'] ?? null) !== 'IE' || ($row['city'] ?? null) !== 'Letterkenny'
                || ($row['timezone'] ?? null) !== 'Europe/Dublin') {
                throw new RuntimeException('An official show lost its identity or physical location.');
            }
            $this->urls->validate($row['artwork_url'] ?? '', ['angrianan.com']);
            $seen[$row['id']] = true;
            $rows[] = $row;
        }

        return $rows;
    }

    private function guard(array $definition, string $url): void
    {
        if ($url !== self::URL || ($definition['country_code'] ?? $definition['default_country_code'] ?? null) !== 'IE'
            || ($definition['city'] ?? $definition['default_city'] ?? null) !== 'Letterkenny'
            || ($definition['timezone'] ?? $definition['default_timezone'] ?? null) !== 'Europe/Dublin'
            || ($definition['verified_venue_identity']['name'] ?? null) !== 'An Grianán Theatre'
            || ($definition['allowed_hosts'] ?? []) !== ['angrianan.com']) {
            throw new RuntimeException('The reviewed Irish theatre calendar identity changed.');
        }
    }

    private function cards(string $html): array
    {
        if (strlen($html) > EventSourceFetcher::MAX_BYTES || ! class_exists(DOMDocument::class)) {
            throw new RuntimeException('The official event guide is too large or cannot be parsed.');
        }
        $xpath = $this->document($html);
        $nodes = $xpath->query('//div[contains(concat(" ", normalize-space(@class), " "), " jet-listing-grid__item ")][@data-post-id]');
        if ($nodes === false || $nodes->length < 2 || $nodes->length > 100) {
            throw new RuntimeException('The official event guide has no bounded, repeatable show list.');
        }
        $cards = [];
        foreach ($nodes as $node) {
            $link = $xpath->query('.//h3/a[@href]', $node)?->item(0);
            if (! $link instanceof DOMElement) {
                continue;
            }
            $url = $link->getAttribute('href');
            $title = trim($link->textContent);
            $terms = $xpath->query('.//span[contains(concat(" ", normalize-space(@class), " "), " jet-listing-dynamic-terms__link ")]', $node);
            $labels = [];
            if ($terms) {
                foreach ($terms as $term) $labels[] = trim($term->textContent);
            }
            if (! preg_match('~^https://angrianan\.com/event/[a-z0-9-]+/?$~iD', $url)
                || $title === '' || mb_strlen($title) > 190
                || isset($cards[$url]) || ! in_array('Live Event', $labels, true)
                || in_array('Online', $labels, true)) {
                continue;
            }
            $this->urls->validate($url, ['angrianan.com']);
            $cards[$url] = ['url' => $url, 'title' => $title];
        }
        if (count($cards) < 2) {
            throw new RuntimeException('The official event guide has fewer than two distinct live shows.');
        }

        return array_values($cards);
    }

    private function detailRows(string $html, array $card): array
    {
        $xpath = $this->document($html);
        $heading = $xpath->query('//h1')?->item(0);
        if (! $heading || VerifiedVenueIdentity::name(trim($heading->textContent)) !== VerifiedVenueIdentity::name($card['title'])) {
            throw new RuntimeException('The indexed title and show detail disagree.');
        }
        $dateHeading = $xpath->query('//h1/following::div[contains(concat(" ", normalize-space(@class), " "), " jet-listing-dynamic-field__content ")][1]')?->item(0);
        $startClaim = $this->dayClaim(trim((string) $dateHeading?->textContent), true);
        if ($startClaim === null) {
            throw new RuntimeException('The show detail has no explicit year and starting day.');
        }
        $timeHeading = $xpath->query('//h5[contains(normalize-space(.), "Show Date") and contains(normalize-space(.), "Time")]')?->item(0);
        if (! $timeHeading) {
            throw new RuntimeException('The show detail has no labelled start time.');
        }
        $timeClaims = [];
        $following = $xpath->query('following::*', $timeHeading);
        if ($following) {
            foreach ($following as $element) {
                if ($element->nodeName === 'h5' && str_contains($element->textContent, 'Ticket Price')) break;
                $classes = ' '.preg_replace('/\s+/', ' ', (string) $element->attributes?->getNamedItem('class')?->nodeValue).' ';
                if (str_contains($classes, ' jet-listing-dynamic-field__content ') && $timeClaims === []) {
                    $timeClaims[] = trim($element->textContent);
                } elseif (str_contains($classes, ' jet-listing-dynamic-repeater__item ')) {
                    if (count($timeClaims) >= 20) break;
                    $value = trim($element->textContent);
                    if ($this->dayClaim($value, false) !== null) $timeClaims[] = $value;
                }
            }
        }
        if ($timeClaims === [] || $this->dayClaim($timeClaims[0], false) === null) {
            throw new RuntimeException('The show detail has no first performance time.');
        }
        $image = $this->meta($html, 'og:image');
        if (! is_string($image) || ! preg_match('~^https://angrianan\.com/wp-content/uploads/[^?#]+\.(?:jpe?g|png|webp)(?:\?[^#]*)?$~iD', $image)
            || ! EventArtwork::isSpecific($image)) {
            throw new RuntimeException('The show has no specific official artwork.');
        }
        $this->urls->validate($image, ['angrianan.com']);
        $zone = new DateTimeZone('Europe/Dublin');
        $rows = [];
        foreach ($timeClaims as $claim) {
            $parts = $this->dayClaim($claim, false);
            if ($parts === null) continue;
            [$weekday, $month, $day, $hour, $minute] = $parts;
            $year = $startClaim[3] + ($month < $startClaim[1] ? 1 : 0);
            $local = DateTimeImmutable::createFromFormat('!F j Y H:i',
                date('F', mktime(0, 0, 0, $month, 1)).' '.$day.' '.$year.' '.sprintf('%02d:%02d', $hour, $minute), $zone);
            if (! $local || (int) $local->format('j') !== $day || (int) $local->format('n') !== $month
                || strcasecmp($local->format('l'), $weekday) !== 0 || $local->getTimestamp() <= time()
                || $local->getTimestamp() > time() + 1095 * 86400) {
                continue;
            }
            $rows[] = ['id' => 'grianan-'.hash('sha256', $card['url']."\n".$local->format('c')),
                'source_url' => $card['url'], 'title' => $card['title'],
                'start_date' => $local->format('Y-m-d\TH:i:sP'),
                'end_date' => $local->format('Y-m-d'), 'end_time_to_be_confirmed' => true,
                'timezone' => 'Europe/Dublin', 'location_type' => 'venue',
                'venue_name' => 'An Grianán Theatre',
                'venue_address' => 'Port Rd, Letterkenny, Co. Donegal F92 RV1F, Ireland',
                'city' => 'Letterkenny', 'country_code' => 'IE',
                'external_ticket_url' => $card['url'], 'artwork_url' => $image];
        }
        if ($rows === []) {
            throw new RuntimeException('The show has no corroborated future performance date and time.');
        }

        return $rows;
    }

    private function dayClaim(string $text, bool $withYear): ?array
    {
        $pattern = $withYear
            ? '/\b(Monday|Tuesday|Wednesday|Thursday|Friday|Saturday|Sunday)\s+(January|February|March|April|May|June|July|August|September|October|November|December)\s+(\d{1,2}),\s*(20\d{2})\b/i'
            : '/\b(Monday|Tuesday|Wednesday|Thursday|Friday|Saturday|Sunday)\s+(January|February|March|April|May|June|July|August|September|October|November|December)\s+(\d{1,2}),\s*(\d{1,2})(?::(\d{2}))?\s*([ap])m\b/i';
        if (! preg_match($pattern, $text, $m)) return null;
        $month = (int) date('n', strtotime($m[2].' 1 2000'));
        if ($month < 1 || (int) $m[3] < 1 || (int) $m[3] > 31) return null;
        if ($withYear) return [$m[1], $month, (int) $m[3], (int) $m[4]];
        $hour = (int) $m[4];
        $minute = (int) ($m[5] !== '' ? $m[5] : 0);
        if ($hour < 1 || $hour > 12 || $minute > 59) return null;

        return [$m[1], $month, (int) $m[3], $hour % 12 + (strtolower($m[6]) === 'p' ? 12 : 0), $minute];
    }

    private function document(string $html): DOMXPath
    {
        if (strlen($html) > EventSourceFetcher::MAX_BYTES || ! class_exists(DOMDocument::class)) {
            throw new RuntimeException('A show page exceeds its safe parse budget.');
        }
        $document = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        try {
            if (! $document->loadHTML($html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
                throw new RuntimeException('The official show page is invalid HTML.');
            }
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }

        return new DOMXPath($document);
    }

    private function meta(string $html, string $property): ?string
    {
        preg_match_all('~<meta\b[^>]*>~i', $html, $tags);
        foreach ($tags[0] as $tag) {
            if (preg_match('~\bproperty=["\']'.preg_quote($property, '~').'["\']~i', $tag)
                && preg_match('~\bcontent=["\']([^"\']+)["\']~i', $tag, $match)) {
                return html_entity_decode($match[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
            }
        }

        return null;
    }
}
