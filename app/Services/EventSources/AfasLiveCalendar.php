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

/** AFAS Live's own dated performances, joined to their current show pages. */
final class AfasLiveCalendar
{
    public const URL = 'https://www.afaslive.nl/agenda';
    public const ADDRESS_URL = 'https://www.afaslive.nl/route-parkeren';
    public const ADDRESS = 'Johan Cruijff Boulevard 590, 1101 DS Amsterdam, Netherlands';
    private const MAX_DETAILS = 8;
    private const MONTHS = ['januari' => 1, 'februari' => 2, 'maart' => 3, 'april' => 4,
        'mei' => 5, 'juni' => 6, 'juli' => 7, 'augustus' => 8, 'september' => 9,
        'oktober' => 10, 'november' => 11, 'december' => 12];
    private const WEEKDAYS = ['maandag' => 1, 'dinsdag' => 2, 'woensdag' => 3,
        'donderdag' => 4, 'vrijdag' => 5, 'zaterdag' => 6, 'zondag' => 7];
    private array $issues = [];

    public function reviewIssues(): array { return $this->issues; }

    public function fetch(array $definition, EventSourceFetcher $fetcher): string
    {
        $this->guard($definition);
        $deadline = microtime(true) + min(25.0, max(1.0, (float) ($definition['_timeout'] ?? 25)));
        $raw = fn (string $url, float $seconds) => $fetcher->fetch([
            'url' => $url, 'allowed_hosts' => ['www.afaslive.nl'], 'format' => 'jsonld',
            '_timeout' => $seconds,
        ]);
        $address = $raw(self::ADDRESS_URL, min(4.0, max(0.2, $deadline - microtime(true) - 1)));
        $index = $raw(self::URL, min(7.0, max(0.2, $deadline - microtime(true) - 1)));
        $this->address($address);
        $candidates = $this->index($index);
        $details = [];
        $attempts = 0;
        foreach ($candidates as $candidate) {
            $url = $candidate['source_url'];
            if (isset($details[$url])) continue;
            $key = 'events:afas-detail:v1:'.hash('sha256', $url);
            $cached = Cache::get($key);
            if (is_array($cached) && ($cached['checked_at'] ?? 0) > time() - 86400
                && is_string($cached['html'] ?? null)) {
                $details[$url] = $cached['html'];
                continue;
            }
            if ($attempts >= self::MAX_DETAILS || $deadline - microtime(true) < 1.5) continue;
            $attempts++;
            try {
                $details[$url] = $raw($url, min(3.0, max(0.2, $deadline - microtime(true) - 0.2)));
                if (! ($definition['_dry_run'] ?? false)) {
                    Cache::put($key, ['checked_at' => time(), 'html' => $details[$url]], now()->addDay());
                }
            } catch (Throwable $error) {
                if ($error instanceof SourceProviderCooldown || preg_match('/HTTP (?:429|503)\b/', $error->getMessage())) throw $error;
                $this->issue('AFAS show detail unavailable: '.$url);
            }
        }
        $rows = $this->fromPages($index, $address, $details);
        if ($rows === []) throw new RuntimeException('No reviewed timed AFAS performances are available in this bounded refresh.');

        return json_encode(['events' => $rows, 'review_issues' => $this->issues], JSON_THROW_ON_ERROR);
    }

    /** Pure join used by the fake-HTTP regression. */
    public function fromPages(string $index, string $address, array $details, ?DateTimeImmutable $reference = null): array
    {
        $this->issues = [];
        $this->address($address);
        $rows = [];
        foreach ($this->index($index, $reference) as $candidate) {
            $url = $candidate['source_url'];
            if (! is_string($details[$url] ?? null)) continue;
            if (! $this->detailMatches($details[$url], $candidate)) {
                $this->issue('AFAS index/detail title, performance or artwork mismatch: '.$url);
                continue;
            }
            $rows[$candidate['id']] = $candidate;
        }
        return array_values($rows);
    }

    public function parse(string $body, string $sourceUrl, array $defaults): array
    {
        $this->guard(['url' => $sourceUrl, ...$defaults]);
        $data = json_decode($body, true, 24, JSON_THROW_ON_ERROR);
        if (! is_array($data) || ! is_array($data['events'] ?? null) || ! array_is_list($data['events'])
            || count($data['events']) > 200 || ! is_array($data['review_issues'] ?? null)) {
            throw new RuntimeException('AFAS projection is malformed.');
        }
        $this->issues = array_slice(array_filter($data['review_issues'], 'is_string'), 0, 25);
        $seen = [];
        foreach ($data['events'] as $row) {
            $start = is_string($row['start_date'] ?? null) ? DateTimeImmutable::createFromFormat(DATE_ATOM, $row['start_date']) : false;
            $local = $start ? $start->setTimezone(new DateTimeZone('Europe/Amsterdam')) : null;
            $url = (string) ($row['source_url'] ?? '');
            $id = $local ? 'afas-'.substr(hash('sha256', $url.'|'.$local->format('Y-m-d H:i')), 0, 40) : '';
            if (! is_array($row) || ! $this->detailUrl($url) || ! $this->image((string) ($row['artwork_url'] ?? ''))
                || ($row['id'] ?? null) !== $id || isset($seen[$id]) || $local === null
                || $local->format(DATE_ATOM) !== $row['start_date']
                || ($row['venue_name'] ?? null) !== 'AFAS Live' || ($row['venue_address'] ?? null) !== self::ADDRESS
                || ($row['city'] ?? null) !== 'Amsterdam' || ($row['country_code'] ?? null) !== 'NL'
                || ($row['timezone'] ?? null) !== 'Europe/Amsterdam'
                || ($row['external_ticket_url'] ?? null) !== null) {
                throw new RuntimeException('AFAS projection lost a reviewed performance or official link.');
            }
            $seen[$id] = true;
        }
        return $data['events'];
    }

    private function index(string $html, ?DateTimeImmutable $reference = null): array
    {
        $xp = $this->document($html);
        $now = ($reference ?? new DateTimeImmutable('now', new DateTimeZone('Europe/Amsterdam')))
            ->setTimezone(new DateTimeZone('Europe/Amsterdam'));
        $rows = [];
        foreach ($xp->query('//article[starts-with(@id, "_agenda_")]') as $article) {
            $title = $this->plain($xp->evaluate('string(.//a[contains(@class,"rowMain")]/h4)', $article));
            $date = mb_strtolower($this->plain($xp->evaluate('string(.//a[contains(@class,"rowMain")]//span[contains(@class,"d")])', $article)));
            $url = $this->plain($xp->evaluate('string(.//a[contains(@class,"rowMain")]/@href)', $article));
            $image = $this->plain($xp->evaluate('string(.//a[contains(@class,"rowImg")]//img/@src)', $article));
            $alt = $this->plain($xp->evaluate('string(.//a[contains(@class,"rowImg")]//img/@alt)', $article));
            if (! preg_match('/^(maandag|dinsdag|woensdag|donderdag|vrijdag|zaterdag|zondag)\s+(\d{1,2})\s+([a-z]+)\s+(20\d{2})$/uD', $date, $d)
                || ! isset(self::MONTHS[$d[3]]) || ! $this->detailUrl($url) || ! $this->image($image)) {
                $this->issue('AFAS card lacks an exact date, detail or specific official artwork.');
                continue;
            }
            // The venue prints a clock in the card title only for scheduled performances.
            if (! preg_match('/^(.+?)\s+(\d{1,2}):(\d{2})$/uD', $title, $parts)
                || (int) $parts[2] > 23 || (int) $parts[3] > 59) {
                $this->issue('AFAS performance has no confirmed clock time: '.$url);
                continue;
            }
            $name = trim($parts[1]);
            $wall = sprintf('%04d-%02d-%02d %02d:%02d', $d[4], self::MONTHS[$d[3]], $d[2], $parts[2], $parts[3]);
            $start = DateTimeImmutable::createFromFormat('!Y-m-d H:i', $wall, new DateTimeZone('Europe/Amsterdam'));
            if (! $start || $start->format('Y-m-d H:i') !== $wall || $start->format('N') != self::WEEKDAYS[$d[1]]
                || $start < $now || $start > $now->modify('+730 days')
                || $name === '' || mb_strlen($name) > 191 || $alt !== $name.' | AFAS Live') {
                $this->issue('AFAS card has a contradictory date, time, title or artwork label.');
                continue;
            }
            $rows[] = ['id' => 'afas-'.substr(hash('sha256', $url.'|'.$wall), 0, 40),
                'source_url' => $url, 'title' => $name, 'start_date' => $start->format(DATE_ATOM),
                'end_date' => $start->format('Y-m-d'), 'end_time_to_be_confirmed' => true,
                'timezone' => 'Europe/Amsterdam', 'location_type' => 'venue',
                'venue_name' => 'AFAS Live', 'venue_address' => self::ADDRESS,
                'city' => 'Amsterdam', 'country_code' => 'NL', 'event_status' => 'scheduled',
                'artwork_url' => $image, 'external_ticket_url' => null,
                'summary' => $name.' at AFAS Live.'];
        }
        return array_slice($rows, 0, 200);
    }

    private function detailMatches(string $html, array $candidate): bool
    {
        $xp = $this->document($html);
        $heading = $this->plain($xp->evaluate('string(//h2[1])'));
        $image = $this->plain($xp->evaluate('string(//img[contains(@alt,"| AFAS Live")][1]/@src)'));
        $local = (new DateTimeImmutable($candidate['start_date']))->setTimezone(new DateTimeZone('Europe/Amsterdam'));
        $date = $local->format('j').' '.array_search((int) $local->format('n'), self::MONTHS, true).' '.$local->format('Y');
        $visible = $this->plain(strip_tags(str_replace('<', ' <', $html)));
        return $image === $candidate['artwork_url']
            && str_starts_with(VerifiedVenueIdentity::foldedName($heading), VerifiedVenueIdentity::foldedName($candidate['title']))
            && preg_match('/\b0?'.preg_quote($date, '/').'\s*-\s*'.preg_quote($local->format('H:i'), '/').'\b/u', $visible) === 1;
    }

    private function address(string $html): void
    {
        $plain = $this->plain(strip_tags(str_replace('<', ' <', $html)));
        if (! str_contains($plain, 'Bezoekadres Hoofdentree') || ! str_contains($plain, 'Johan Cruijff Boulevard 590')
            || ! str_contains($plain, '1101 DS Amsterdam')) {
            throw new RuntimeException('AFAS official venue address could not be corroborated.');
        }
    }

    private function guard(array $definition): void
    {
        if (($definition['url'] ?? null) !== self::URL
            || (isset($definition['default_country_code']) && $definition['default_country_code'] !== 'NL')
            || (isset($definition['default_city']) && $definition['default_city'] !== 'Amsterdam')) {
            throw new RuntimeException('AFAS source identity changed.');
        }
    }

    private function detailUrl(string $url): bool { return preg_match('~^https://www\.afaslive\.nl/agenda/[a-z0-9-]+$~D', $url) === 1; }
    private function image(string $url): bool { return preg_match('~^https://www\.afaslive\.nl/files/Agenda/20\d{2}/[^?#]+\.(?:jpe?g|png|webp)$~iD', $url) === 1; }
    private function plain(?string $text): string { return trim(preg_replace('/\s+/u', ' ', html_entity_decode((string) $text, ENT_QUOTES | ENT_HTML5, 'UTF-8')) ?? ''); }
    private function issue(string $text): void { if (count($this->issues) < 25) $this->issues[] = $text; }
    private function document(string $html): DOMXPath
    {
        if (strlen($html) > 3000000) throw new RuntimeException('AFAS page exceeded its size bound.');
        $dom = new DOMDocument();
        $before = libxml_use_internal_errors(true);
        try { $dom->loadHTML($html, LIBXML_NONET | LIBXML_NOWARNING | LIBXML_NOERROR); }
        finally { libxml_clear_errors(); libxml_use_internal_errors($before); }
        return new DOMXPath($dom);
    }
}
