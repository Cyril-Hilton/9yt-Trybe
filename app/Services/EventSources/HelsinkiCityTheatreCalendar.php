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

/** Main-stage performances from the theatre's own programme and ticket API. */
final class HelsinkiCityTheatreCalendar
{
    public const URL = 'https://hkt.fi/esitykset/';

    private array $issues = [];

    public function reviewIssues(): array { return $this->issues; }

    public function fetch(array $definition, EventSourceFetcher $fetcher): string
    {
        $this->guard($definition, self::URL);
        $this->issues = [];
        $deadline = microtime(true) + min(20.0, max(.1, (float) ($definition['_timeout'] ?? 20.0)));
        $index = $fetcher->fetch([...$definition, 'format' => 'jsonld',
            '_timeout' => min(6.0, max(.1, $deadline - microtime(true)))]);
        $cards = $this->cards($index);
        $rows = [];
        foreach ($cards as $card) {
            if ($deadline - microtime(true) < 2.0) break;
            $key = 'events:hkt-main-stage:v1:'.hash('sha256', $card['url']);
            $saved = Cache::get($key);
            if (is_array($saved) && ($saved['checked_at'] ?? 0) > time() - 10800
                && is_array($saved['rows'] ?? null)) {
                array_push($rows, ...$saved['rows']);
                continue;
            }
            try {
                $detail = $fetcher->fetch(['url' => $card['url'], 'allowed_hosts' => ['hkt.fi'],
                    '_timeout' => min(3.5, max(.1, $deadline - microtime(true) - .2))]);
                $postId = $this->detailId($detail, $card);
                $tickets = $fetcher->fetch(['url' => 'https://hkt.fi/wp-json/hkt/ticket-list/'.$postId,
                    'allowed_hosts' => ['hkt.fi'], '_timeout' => min(3.5, max(.1, $deadline - microtime(true) - .2))]);
                $showRows = $this->ticketRows($tickets, $card, $postId);
                array_push($rows, ...$showRows);
                if (($definition['_dry_run'] ?? false) !== true) {
                    Cache::put($key, ['checked_at' => time(), 'rows' => $showRows], now()->addHours(4));
                }
            } catch (Throwable $error) {
                if ($error instanceof SourceProviderCooldown
                    || preg_match('/Source returned HTTP (?:429|503)\b/', $error->getMessage())) throw $error;
                if (count($this->issues) < 20) $this->issues[] = 'One main-stage show needs review: '.$error->getMessage();
            }
        }
        if ($rows === []) throw new RuntimeException('No complete upcoming main-stage performances were verified.');

        return json_encode(['events' => $rows, 'review_issues' => $this->issues], JSON_THROW_ON_ERROR);
    }

    public function parse(string $body, string $url, array $defaults): array
    {
        $this->guard($defaults, $url);
        $data = json_decode($body, true, 32, JSON_THROW_ON_ERROR);
        if (! is_array($data) || ! is_array($data['events'] ?? null) || ! array_is_list($data['events'])
            || count($data['events']) > 250 || ! is_array($data['review_issues'] ?? null)) {
            throw new RuntimeException('The official Helsinki programme projection changed.');
        }
        $this->issues = array_slice(array_filter($data['review_issues'], 'is_string'), 0, 20);
        $seen = [];
        foreach ($data['events'] as $row) {
            if (! is_array($row) || ! preg_match('/^hkt-[1-9][0-9]*-20[0-9]{6}-[0-9]{4}$/D', (string) ($row['id'] ?? ''))
                || isset($seen[$row['id']]) || ($row['country_code'] ?? null) !== 'FI'
                || ($row['city'] ?? null) !== 'Helsinki' || ($row['timezone'] ?? null) !== 'Europe/Helsinki'
                || ($row['venue_name'] ?? null) !== 'Helsinki City Theatre'
                || ! preg_match('~^https://hkt\.fi/esitykset/[a-z0-9-]+/$~D', (string) ($row['source_url'] ?? ''))
                || ! preg_match('~^https://hkt\.fi/wp-content/uploads/20[0-9]{2}/[01][0-9]/[^/?#]+\.(?:jpe?g|png|webp)$~iD', (string) ($row['artwork_url'] ?? ''))) {
                throw new RuntimeException('A performance lost its official main-stage identity.');
            }
            $seen[$row['id']] = true;
        }

        return $data['events'];
    }

    private function cards(string $html): array
    {
        $xpath = $this->document($html);
        $nodes = $xpath->query('//article[contains(concat(" ", normalize-space(@class), " "), " show--list-item ")]');
        if (! $nodes || $nodes->length < 4 || $nodes->length > 60) {
            throw new RuntimeException('The official theatre programme card list changed.');
        }
        $cards = [];
        foreach ($nodes as $node) {
            $stage = self::text($xpath->evaluate('string(.//span[contains(concat(" ", normalize-space(@class), " "), " emphasis ")][1])', $node));
            if ($stage !== 'Suuri näyttämö – Eläintarhantie 5') continue;
            $link = $xpath->query('.//h2/a[@href]', $node)?->item(0);
            if (! $link instanceof DOMElement) continue;
            $url = $link->getAttribute('href');
            $title = self::text($link->textContent);
            $image = $xpath->query('.//a[contains(concat(" ", normalize-space(@class), " "), " show--list-item-image ")]/img[@src]', $node)?->item(0);
            $art = $image instanceof DOMElement ? $image->getAttribute('src') : '';
            $art = preg_replace('~^https://6e256680\.delivery\.rocketcdn\.me/~', 'https://hkt.fi/', $art);
            $art = preg_replace('/-360x248(?=\.(?:jpe?g|png|webp)$)/i', '-520x358', $art);
            if (! preg_match('~^https://hkt\.fi/esitykset/[a-z0-9-]+/$~D', $url)
                || $title === '' || mb_strlen($title) > 190
                || ! preg_match('~^https://hkt\.fi/wp-content/uploads/20[0-9]{2}/[01][0-9]/[^/?#]+\.(?:jpe?g|png|webp)$~iD', $art)
                || ! EventArtwork::isSpecific($art)) {
                if (count($this->issues) < 20) $this->issues[] = 'A main-stage programme card has no complete title, show link or specific artwork.';
                continue;
            }
            $cards[$url] = ['url' => $url, 'title' => $title, 'art' => $art];
        }
        if (count($cards) < 2 || count($cards) > 12) {
            throw new RuntimeException('The official programme has no bounded main-stage show list.');
        }

        return array_values($cards);
    }

    private function detailId(string $html, array $card): int
    {
        $xpath = $this->document($html);
        $heading = self::text($xpath->evaluate('string(//h1[1])'));
        $bodyClass = (string) $xpath->evaluate('string(//body/@class)');
        if (VerifiedVenueIdentity::name($heading) !== VerifiedVenueIdentity::name($card['title'])
            || ! preg_match('/\bpostid-([1-9][0-9]{1,9})\b/', $bodyClass, $match)
            || ! str_contains(self::text($xpath->evaluate('string(//body)')), 'Suuri näyttämö – Eläintarhantie 5')) {
            throw new RuntimeException('The show detail title, stage or stable ID disagrees with the official programme.');
        }

        return (int) $match[1];
    }

    private function ticketRows(string $body, array $card, int $postId): array
    {
        $data = json_decode($body, true, 32, JSON_THROW_ON_ERROR);
        if (! is_array($data) || ! is_array($data['tickets'] ?? null) || ! array_is_list($data['tickets'])
            || count($data['tickets']) > 200) {
            throw new RuntimeException('The official performance feed changed shape.');
        }
        $zone = new DateTimeZone('Europe/Helsinki');
        $rows = [];
        foreach ($data['tickets'] as $ticket) {
            if (! is_array($ticket) || ($ticket['venue']['name'] ?? null) !== 'Suuri näyttämö'
                || ! in_array($ticket['event_availability'] ?? null, ['high', 'limited', 'low'], true)
                || (int) ($ticket['event_is_manually_sold_out'] ?? 0) !== 0) continue;
            $date = (string) ($ticket['date'] ?? '');
            $time = (string) ($ticket['time'] ?? '');
            $booking = (string) ($ticket['url'] ?? '');
            if (! preg_match('/^(?:[1-9]|[12][0-9]|3[01])\.(?:[1-9]|1[0-2])\.20[0-9]{2}$/D', $date)
                || ! preg_match('/^(?:[01][0-9]|2[0-3]):[0-5][0-9]$/D', $time)
                || ! preg_match('~^https://www\.lippu\.fi/event/[a-z0-9-]+/(?:\?[^#]*)?$~D', $booking)) {
                if (count($this->issues) < 20) $this->issues[] = 'A main-stage ticket lacks a complete date, time or vetted booking link.';
                continue;
            }
            $start = DateTimeImmutable::createFromFormat('!j.n.Y H:i', $date.' '.$time, $zone);
            if (! $start || $start->format('j.n.Y H:i') !== $date.' '.$time
                || $start->getTimestamp() <= time() || $start->getTimestamp() > time() + 1095 * 86400) continue;
            if (isset($ticket['weekday']) && (int) $ticket['weekday'] !== (int) $start->format('N')) {
                if (count($this->issues) < 20) $this->issues[] = 'A main-stage ticket weekday contradicts its date.';
                continue;
            }
            $wall = $start->format('Y-m-d H:i:s');
            $nominal = (new DateTimeImmutable($wall, new DateTimeZone('UTC')))->getTimestamp();
            $possible = [];
            foreach (array_unique(array_column($zone->getTransitions($nominal - 172800, $nominal + 172800), 'offset')) as $offset) {
                $candidate = (new DateTimeImmutable('@'.($nominal - $offset)))->setTimezone($zone);
                if ($candidate->format('Y-m-d H:i:s') === $wall) $possible[$candidate->getTimestamp()] = true;
            }
            if (count($possible) !== 1) continue;
            $id = 'hkt-'.$postId.'-'.$start->format('Ymd-Hi');
            $rows[$id] = [
                'id' => $id, 'source_url' => $card['url'], 'title' => $card['title'],
                'start_date' => $start->format(DATE_ATOM), 'end_date' => $start->format('Y-m-d'),
                'end_time_to_be_confirmed' => true, 'timezone' => 'Europe/Helsinki',
                'location_type' => 'venue', 'venue_name' => 'Helsinki City Theatre',
                'venue_address' => 'Suuri näyttämö, Eläintarhantie 5, 00530 Helsinki, Finland',
                'venue_latitude' => 60.18194444444444, 'venue_longitude' => 24.9425,
                'city' => 'Helsinki', 'country_code' => 'FI',
                'external_ticket_url' => $booking, 'artwork_url' => $card['art'],
            ];
        }

        return array_values($rows);
    }

    private function document(string $html): DOMXPath
    {
        if (strlen($html) > EventSourceFetcher::MAX_BYTES) throw new RuntimeException('The official theatre page is too large.');
        $prior = libxml_use_internal_errors(true);
        try {
            $dom = new DOMDocument;
            if (! $dom->loadHTML('<?xml encoding="UTF-8">'.$html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
                throw new RuntimeException('The official theatre page is unreadable.');
            }
            return new DOMXPath($dom);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($prior);
        }
    }

    private function guard(array $definition, string $url): void
    {
        if ($url !== self::URL || ($definition['allowed_hosts'] ?? null) !== ['hkt.fi']
            || ($definition['timezone'] ?? $definition['default_timezone'] ?? null) !== 'Europe/Helsinki'
            || ($definition['country_code'] ?? $definition['default_country_code'] ?? null) !== 'FI'
            || ($definition['verified_venue_identity']['name'] ?? null) !== 'Helsinki City Theatre') {
            throw new RuntimeException('The vetted Helsinki main-stage calendar identity changed.');
        }
    }

    private static function text(?string $value): string
    {
        return trim(preg_replace('/\s+/u', ' ', html_entity_decode((string) $value, ENT_QUOTES | ENT_HTML5, 'UTF-8')) ?? '');
    }
}
