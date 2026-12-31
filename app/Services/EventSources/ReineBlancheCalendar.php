<?php

namespace App\Services\EventSources;

use DateTimeImmutable;
use DateTimeZone;
use DOMDocument;
use DOMXPath;
use Illuminate\Support\Facades\Cache;
use RuntimeException;
use Throwable;

/** Official Paris theatre index plus its individually dated performance pages. */
final class ReineBlancheCalendar
{
    public const URL = 'https://www.reineblanche.com/index';
    private const ADDRESS_URL = 'https://www.reineblanche.com/informations';
    private const HOST = 'www.reineblanche.com';
    private const ADDRESS = '2 bis passage Ruelle, 75018 Paris, France';
    private const ZONE = 'Europe/Paris';
    private const MONTHS = ['janvier' => 1, 'janv.' => 1, 'fevrier' => 2, 'fevr.' => 2,
        'mars' => 3, 'avril' => 4, 'avr.' => 4, 'mai' => 5, 'juin' => 6,
        'juillet' => 7, 'juil.' => 7, 'aout' => 8, 'septembre' => 9, 'sept.' => 9,
        'octobre' => 10, 'oct.' => 10, 'novembre' => 11, 'nov.' => 11,
        'decembre' => 12, 'dec.' => 12];
    private const WEEKDAYS = ['lundi' => 1, 'mardi' => 2, 'mercredi' => 3, 'jeudi' => 4,
        'vendredi' => 5, 'samedi' => 6, 'dimanche' => 7];

    private array $issues = [];

    public function __construct(private SourceUrlPolicy $urls) {}

    public function reviewIssues(): array { return array_values(array_unique($this->issues)); }

    public function fetch(array $definition, EventSourceFetcher $fetcher): string
    {
        $this->guard($definition['url'] ?? null, [
            'timezone' => $definition['default_timezone'] ?? null,
            'country_code' => $definition['default_country_code'] ?? null,
            'city' => $definition['default_city'] ?? null,
            'venue_name' => $definition['default_venue_name'] ?? null,
            'allowed_hosts' => $definition['allowed_hosts'] ?? null,
            'verified_venue_identity' => $definition['verified_venue_identity'] ?? null,
        ]);
        $deadline = microtime(true) + min(20, max(.1, (float) ($definition['_timeout'] ?? 20)));
        $index = $fetcher->fetch(['url' => self::URL, 'allowed_hosts' => [self::HOST],
            '_timeout' => min(6, max(.1, $deadline - microtime(true)))]);
        $address = $fetcher->fetch(['url' => self::ADDRESS_URL, 'allowed_hosts' => [self::HOST],
            '_timeout' => min(4, max(.1, $deadline - microtime(true)))]);
        $this->address($address);
        $shows = $this->index($index);
        $ranked = [];
        foreach ($shows as $show) {
            $key = 'events:reine-blanche:v1:'.hash('sha256', $show['url']);
            $saved = Cache::get($key);
            $ranked[] = [...$show, 'cache_key' => $key, 'saved' => $saved,
                'checked_at' => is_array($saved) ? (int) ($saved['checked_at'] ?? 0) : 0];
        }
        usort($ranked, static fn ($a, $b) => [$a['checked_at'], $a['index_order']] <=> [$b['checked_at'], $b['index_order']]);
        $rows = [];
        $attempted = 0;
        foreach ($ranked as $show) {
            if (is_array($show['saved']) && $show['checked_at'] > time() - 86400
                && is_array($show['saved']['rows'] ?? null)) {
                array_push($rows, ...$show['saved']['rows']);
                continue;
            }
            if ($attempted >= 8 || $deadline - microtime(true) < 2.5) continue;
            $attempted++;
            try {
                $body = $fetcher->fetch(['url' => $show['url'], 'allowed_hosts' => [self::HOST],
                    '_timeout' => min(3.5, max(.1, $deadline - microtime(true) - .2))]);
                $found = $this->detailRows($body, $show);
                array_push($rows, ...$found);
                if (($definition['_dry_run'] ?? false) !== true) {
                    Cache::put($show['cache_key'], ['checked_at' => time(), 'rows' => $found], now()->addDays(2));
                }
            } catch (Throwable $error) {
                if ($error instanceof SourceProviderCooldown
                    || preg_match('/Source returned HTTP (?:429|503)\b/', $error->getMessage())) throw $error;
                $this->issue('An official Paris performance needs review: '.$error->getMessage());
            }
        }
        $unique = [];
        foreach ($rows as $row) $unique[$row['id']] = $row;
        if (count($unique) < 2) throw new RuntimeException('The official theatre has fewer than two verified future performances.');
        $unique = array_values($unique);
        usort($unique, static fn ($a, $b) => [$a['start_date'], $a['id']] <=> [$b['start_date'], $b['id']]);
        if (count($unique) > 500) {
            $this->issue('Later dated theatre performances exceeded this bounded cycle and need review.');
            $unique = array_slice($unique, 0, 500);
        }

        return json_encode(['events' => $unique, 'review_issues' => $this->reviewIssues()], JSON_THROW_ON_ERROR);
    }

    public function parse(string $body, string $sourceUrl, array $defaults): array
    {
        $this->guard($sourceUrl, $defaults);
        $data = json_decode($body, true, 24, JSON_THROW_ON_ERROR);
        if (! is_array($data) || ! is_array($data['events'] ?? null) || ! array_is_list($data['events'])
            || count($data['events']) < 2 || count($data['events']) > 500 || ! is_array($data['review_issues'] ?? null)) {
            throw new RuntimeException('The Reine Blanche projection changed.');
        }
        $this->issues = array_slice(array_values(array_filter($data['review_issues'], 'is_string')), 0, 20);
        foreach ($data['events'] as $row) {
            $url = $row['source_url'] ?? null;
            $image = $row['artwork_url'] ?? null;
            $start = is_string($row['start_date'] ?? null)
                ? DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:sP', $row['start_date']) : false;
            $local = $start ? $start->setTimezone(new DateTimeZone(self::ZONE)) : null;
            if (! is_string($url) || ! preg_match('~^https://www\.reineblanche\.com/calendrier/theatre/[a-z0-9-]+$~D', $url)
                || ! is_string($image) || ! preg_match('~^https://www\.reineblanche\.com/thumbs/calendrier/theatre/[^?#]+\.(?:jpe?g|png|webp)$~iD', $image)
                || ! EventArtwork::isSpecific($image) || ! $local || $local->format(DATE_ATOM) !== $row['start_date']
                || ($row['end_date'] ?? null) !== $local->format('Y-m-d')
                || ($row['id'] ?? null) !== 'reine-blanche-'.substr(hash('sha256', $url.'|'.$row['start_date']), 0, 32)
                || ! is_string($row['title'] ?? null) || trim($row['title']) === '' || mb_strlen($row['title']) > 190
                || ($row['country_code'] ?? null) !== 'FR' || ($row['city'] ?? null) !== 'Paris'
                || ($row['timezone'] ?? null) !== self::ZONE || ($row['venue_name'] ?? null) !== 'Théâtre La Reine Blanche'
                || ($row['venue_address'] ?? null) !== self::ADDRESS || ($row['external_ticket_url'] ?? null) !== $url) {
                throw new RuntimeException('A Paris theatre show lost its verified date, venue or specific art.');
            }
            $this->urls->validate($url, [self::HOST]);
            $this->urls->validate($image, [self::HOST]);
        }

        return $data['events'];
    }

    private function address(string $html): void
    {
        $xp = $this->xpath($html);
        $title = trim((string) $xp->evaluate('string(//title[1])'));
        $text = preg_replace('/\s+/u', ' ', str_replace("\u{00A0}", ' ', $xp->evaluate('string(//body)')));
        if (! str_contains($title, 'Reine Blanche')
            || ! preg_match('/Théâtre La Reine Blanche.{0,100}2\s*bis\s+passage\s+Ruelle,?\s*75018\s+Paris/iu', $text)) {
            throw new RuntimeException('The official Paris theatre address changed.');
        }
    }

    private function index(string $html): array
    {
        $xp = $this->xpath($html);
        if (! str_contains((string) $xp->evaluate('string(//title[1])'), 'Reine Blanche')) {
            throw new RuntimeException('The official theatre programme identity changed.');
        }
        $shows = [];
        foreach ($xp->query('//div[contains(concat(" ", normalize-space(@class), " "), " pages-grid--item ")]') ?: [] as $card) {
            $url = trim((string) $xp->evaluate('string(.//a[contains(concat(" ", normalize-space(@class), " "), " db ")][1]/@href)', $card));
            $title = trim(preg_replace('/\s+/u', ' ', (string) $xp->evaluate('string(.//div[contains(concat(" ", normalize-space(@class), " "), " item-title ")][1])', $card)));
            if (! preg_match('~^https://www\.reineblanche\.com/calendrier/theatre/[a-z0-9-]+$~D', $url)
                || $title === '' || mb_strlen($title) > 190) continue;
            $this->urls->validate($url, [self::HOST]);
            $shows[$url] = ['url' => $url, 'title' => $title, 'index_order' => count($shows)];
        }
        if (count($shows) < 2 || count($shows) > 80) throw new RuntimeException('The official Paris theatre index changed.');

        return array_values($shows);
    }

    private function detailRows(string $html, array $show): array
    {
        $xp = $this->xpath($html);
        $title = trim(preg_replace('/\s+/u', ' ', (string) $xp->evaluate('string(//div[contains(concat(" ", normalize-space(@class), " "), " event-title ")][1])')));
        if (VerifiedVenueIdentity::name($title) !== VerifiedVenueIdentity::name($show['title'])) return [];
        $range = trim((string) $xp->evaluate('string(//div[contains(concat(" ", normalize-space(@class), " "), " event-date ")][1])'));
        if (! preg_match('/\b(20\d{2})\b/u', $range, $years) || ! preg_match('/([a-zéûôî\.]+)\s+20\d{2}\b/iu', $range, $endMonthText)) return [];
        $year = (int) $years[1];
        $endMonth = self::MONTHS[$this->fold($endMonthText[1])] ?? null;
        if (! $endMonth) return [];
        $image = trim((string) $xp->evaluate('string(//meta[@property="og:image"][1]/@content)'));
        if (! preg_match('~^https://www\.reineblanche\.com/thumbs/calendrier/theatre/[^?#]+\.(?:jpe?g|png|webp)$~iD', $image)
            || ! EventArtwork::isSpecific($image)) return [];
        $this->urls->validate($image, [self::HOST]);
        $room = $this->fold((string) $xp->evaluate('string(//div[contains(concat(" ", normalize-space(@class), " "), " event-infospratiques ")][1])'));
        if (! str_contains($room, 'salle marie curie') && ! str_contains($room, 'grande salle')) return [];
        $representations = $xp->query('//div[contains(concat(" ", normalize-space(@class), " "), " event-representations ")]//div[contains(concat(" ", normalize-space(@class), " "), " bb ")]');
        $zone = new DateTimeZone(self::ZONE);
        $now = new DateTimeImmutable('now', $zone);
        $rows = [];
        foreach ($representations ?: [] as $node) {
            $line = $this->fold($node->textContent);
            if (! preg_match('/\b(lundi|mardi|mercredi|jeudi|vendredi|samedi|dimanche)\s+(\d{1,2})\s+([a-z]+)\s*(?:→|->)\s*(\d{1,2})h(\d{2})\b/u', $line, $parts)) continue;
            $month = self::MONTHS[$parts[3]] ?? null;
            if (! $month || $month > $endMonth || ! checkdate($month, (int) $parts[2], $year)
                || (int) $parts[4] > 23 || (int) $parts[5] > 59) continue;
            $start = DateTimeImmutable::createFromFormat('!Y-m-d H:i', sprintf('%04d-%02d-%02d %02d:%02d',
                $year, $month, $parts[2], $parts[4], $parts[5]), $zone);
            if (! $start || (int) $start->format('N') !== self::WEEKDAYS[$parts[1]]
                || $start <= $now || $start > $now->modify('+365 days')) continue;
            $dateText = $start->format(DATE_ATOM);
            $id = 'reine-blanche-'.substr(hash('sha256', $show['url'].'|'.$dateText), 0, 32);
            $rows[$id] = [
                'id' => $id, 'source_url' => $show['url'], 'title' => $title,
                'summary' => 'Live theatre at La Reine Blanche in Paris.',
                'start_date' => $dateText, 'end_date' => $start->format('Y-m-d'),
                'end_time_to_be_confirmed' => true, 'timezone' => self::ZONE,
                'location_type' => 'venue', 'venue_name' => 'Théâtre La Reine Blanche',
                'venue_address' => self::ADDRESS, 'city' => 'Paris', 'country_code' => 'FR',
                'venue_latitude' => 48.8867743, 'venue_longitude' => 2.3589877,
                'event_status' => 'scheduled', 'artwork_url' => $image,
                'external_ticket_url' => $show['url'],
            ];
        }

        return array_values($rows);
    }

    private function guard(mixed $url, array $defaults): void
    {
        $identity = $defaults['verified_venue_identity'] ?? null;
        if ($url !== self::URL || ($defaults['timezone'] ?? null) !== self::ZONE
            || ($defaults['country_code'] ?? null) !== 'FR' || ($defaults['city'] ?? null) !== 'Paris'
            || ($defaults['venue_name'] ?? null) !== 'Théâtre La Reine Blanche'
            || ($defaults['allowed_hosts'] ?? null) !== [self::HOST]
            || ! is_array($identity) || ($identity['name'] ?? null) !== 'Théâtre La Reine Blanche'
            || ($identity['venue_address'] ?? null) !== self::ADDRESS
            || ($identity['latitude'] ?? null) !== 48.8867743 || ($identity['longitude'] ?? null) !== 2.3589877) {
            throw new RuntimeException('The official Paris theatre identity changed.');
        }
    }

    private function xpath(string $html): DOMXPath
    {
        if (strlen($html) > EventSourceFetcher::MAX_BYTES) throw new RuntimeException('The official theatre page is too large.');
        $old = libxml_use_internal_errors(true);
        try {
            $dom = new DOMDocument;
            if (! $dom->loadHTML('<?xml encoding="UTF-8"?>'.$html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING))
                throw new RuntimeException('The official theatre page is unreadable.');
            return new DOMXPath($dom);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($old);
        }
    }

    private function fold(string $text): string
    {
        return strtr(mb_strtolower(trim(preg_replace('/\s+/u', ' ', $text))),
            ['é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e', 'à' => 'a', 'â' => 'a', 'û' => 'u', 'ù' => 'u', 'ô' => 'o', 'î' => 'i', 'ï' => 'i']);
    }

    private function issue(string $message): void
    {
        if (count($this->issues) < 20) $this->issues[] = $message;
    }
}
