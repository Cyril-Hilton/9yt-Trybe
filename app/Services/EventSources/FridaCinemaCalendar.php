<?php

namespace App\Services\EventSources;

use DateTimeImmutable;
use DateTimeZone;
use DOMDocument;
use DOMElement;
use DOMXPath;
use RuntimeException;

/** Dated, ticket-specific screenings from the cinema's own public calendar. */
final class FridaCinemaCalendar
{
    public const URL = 'https://thefridacinema.org/calendar/';
    private const HOST = 'thefridacinema.org';
    private const ZONE = 'America/Los_Angeles';
    private const VENUE = 'The Frida Cinema';
    private const ADDRESS = '305 E 4th Street, Santa Ana, CA 92701, United States';
    private array $issues = [];

    public function reviewIssues(): array { return $this->issues; }

    public function fetch(array $definition, EventSourceFetcher $fetcher): string
    {
        $this->guard($definition['url'] ?? '', [
            'timezone' => $definition['default_timezone'] ?? null,
            'country_code' => $definition['default_country_code'] ?? null,
            'city' => $definition['default_city'] ?? null,
            'venue_name' => $definition['default_venue_name'] ?? null,
            'allowed_hosts' => $definition['allowed_hosts'] ?? null,
            'verified_venue_identity' => $definition['verified_venue_identity'] ?? null,
        ]);
        $deadline = microtime(true) + min(20, max(.1, (float) ($definition['_timeout'] ?? 20)));
        $month = now(self::ZONE)->startOfMonth()->toDateTimeImmutable();
        $pages = [];
        foreach ([$month, $month->modify('+1 month')] as $date) {
            if ($deadline - microtime(true) < 1.5) break;
            $url = self::URL.$date->format('Y-m').'/';
            $pages[$url] = $fetcher->fetch([
                'url' => $url, 'format' => 'jsonld', 'allowed_hosts' => [self::HOST],
                '_timeout' => min(9.0, max(.1, $deadline - microtime(true) - .2)),
            ]);
        }
        $rows = $this->fromPages($pages, now(self::ZONE)->toDateTimeImmutable());
        if (count($rows) < 2) throw new RuntimeException('The official cinema calendar has fewer than two complete future screenings.');

        return json_encode(['events' => $rows, 'review_issues' => $this->issues], JSON_THROW_ON_ERROR);
    }

    /** Pure projection for fake-HTTP tests and no-write production previews. */
    public function fromPages(array $pages, ?DateTimeImmutable $reference = null): array
    {
        $this->issues = [];
        $now = ($reference ?? new DateTimeImmutable('now', new DateTimeZone(self::ZONE)))
            ->setTimezone(new DateTimeZone(self::ZONE));
        $month = $now->modify('first day of this month')->format('Y-m');
        $next = $now->modify('first day of next month')->format('Y-m');
        $rows = [];
        foreach ($pages as $url => $body) {
            if (! in_array($url, [self::URL.$month.'/', self::URL.$next.'/'], true)
                || ! is_string($body) || strlen($body) > EventSourceFetcher::MAX_BYTES) {
                throw new RuntimeException('The cinema calendar page is outside its reviewed origin, month or size.');
            }
            $xp = $this->xpath($body);
            $title = trim((string) $xp->evaluate('string(//title)'));
            if (! str_contains($title, 'The Frida Cinema')) {
                throw new RuntimeException('The official cinema identity disappeared from its calendar.');
            }
            $expectedMonth = basename(trim((string) parse_url($url, PHP_URL_PATH), '/'));
            foreach ($xp->query('//div[starts-with(@id,"calendar-day-")][@data-date]') as $day) {
                if (! $day instanceof DOMElement) continue;
                $date = $day->getAttribute('data-date');
                if (! preg_match('/^20\d{2}-(?:0[1-9]|1[0-2])-(?:0[1-9]|[12]\d|3[01])$/D', $date)
                    || substr($date, 0, 7) !== $expectedMonth || $day->getAttribute('id') !== 'calendar-day-'.$date) {
                    $this->issue('A calendar day did not match the official month.');
                    continue;
                }
                foreach ($xp->query('.//li[@data-show-card]', $day) as $card) {
                    if (! $card instanceof DOMElement) continue;
                    $this->card($card->getAttribute('data-show-card'), $date, $now, $rows);
                }
            }
        }
        usort($rows, static fn ($left, $right) => [$left['start_date'], $left['id']] <=> [$right['start_date'], $right['id']]);
        $rows = array_values(array_reduce($rows, static function (array $unique, array $row): array {
            $unique[$row['id']] ??= $row;
            return $unique;
        }, []));
        if (count($rows) > 200) {
            $this->issue('More than 200 complete future screenings were held for the next bounded refresh.');
            $rows = array_slice($rows, 0, 200);
        }

        return $rows;
    }

    public function parse(string $body, string $sourceUrl, array $defaults): array
    {
        $this->guard($sourceUrl, $defaults);
        $data = json_decode($body, true, 24, JSON_THROW_ON_ERROR);
        if (! is_array($data) || ! is_array($data['events'] ?? null) || ! array_is_list($data['events'])
            || count($data['events']) < 2 || count($data['events']) > 200
            || ! is_array($data['review_issues'] ?? null)) {
            throw new RuntimeException('The official cinema projection changed.');
        }
        $this->issues = array_slice(array_values(array_filter($data['review_issues'], 'is_string')), 0, 20);
        $seen = [];
        foreach ($data['events'] as $row) {
            $id = $row['id'] ?? null;
            $start = is_string($row['start_date'] ?? null)
                ? DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:sP', $row['start_date']) : false;
            $local = $start ? $start->setTimezone(new DateTimeZone(self::ZONE)) : null;
            $number = is_string($id) && preg_match('/^frida-([1-9]\d{1,12})$/D', $id, $match) ? $match[1] : null;
            if ($number === null || isset($seen[$id]) || ! $local
                || $local->format(DATE_ATOM) !== $row['start_date']
                || ($row['end_date'] ?? null) !== $local->format('Y-m-d')
                || ($row['end_time_to_be_confirmed'] ?? null) !== true
                || ($row['timezone'] ?? null) !== self::ZONE
                || ! is_string($row['title'] ?? null) || trim($row['title']) === '' || mb_strlen($row['title']) > 191
                || ! is_string($row['source_url'] ?? null)
                || ! preg_match('~^https://thefridacinema\.org/movies/[a-z0-9-]+/$~D', $row['source_url'])
                || ($row['external_ticket_url'] ?? null) !== 'https://'.self::HOST.'/purchase/'.$number.'/'
                || ! $this->image($row['artwork_url'] ?? null)
                || ($row['venue_name'] ?? null) !== self::VENUE
                || ($row['venue_address'] ?? null) !== self::ADDRESS
                || ($row['city'] ?? null) !== 'Santa Ana' || ($row['country_code'] ?? null) !== 'US'
                || ($row['venue_latitude'] ?? null) !== 33.748084
                || ($row['venue_longitude'] ?? null) !== -117.864606) {
                throw new RuntimeException('A cinema showing lost its reviewed title, time, image, booking or venue.');
            }
            $seen[$id] = true;
        }

        return $data['events'];
    }

    private function card(string $markup, string $date, DateTimeImmutable $now, array &$rows): void
    {
        if (strlen($markup) > 16000) {
            $this->issue('An oversized cinema card was held.');
            return;
        }
        $xp = $this->xpath($markup);
        $title = trim((string) $xp->evaluate('string(//div[contains(concat(" ",normalize-space(@class)," ")," show ")]//h2)'));
        $url = trim((string) $xp->evaluate('string(//div[contains(concat(" ",normalize-space(@class)," ")," show ")]//a/@href)'));
        $style = trim((string) $xp->evaluate('string(//div[contains(concat(" ",normalize-space(@class)," ")," show ")]/@style)'));
        $image = preg_match('~--show-background-image:\s*url\((https://s3\.amazonaws\.com/nightjarprod/content/uploads/sites/344/[^)]+)\)~', $style, $match)
            ? $match[1] : null;
        if ($title === '' || mb_strlen($title) > 191
            || ! preg_match('~^https://thefridacinema\.org/movies/[a-z0-9-]+/$~D', $url)
            || ! $this->image($image) || preg_match('/cancel|postpon|resched/i', $title)) {
            $this->issue('An incomplete or cancelled cinema card was held.');
            return;
        }
        foreach ($xp->query('//*[@data-showtime_id]') as $show) {
            if (! $show instanceof DOMElement) continue;
            $number = $show->getAttribute('data-showtime_id');
            $ticket = $show->getAttribute('href');
            $clock = strtolower(trim(preg_replace('/\s+/u', ' ', $show->textContent)));
            $start = preg_match('/^[1-9]\d{0,12}$/D', $number)
                && $ticket === 'https://'.self::HOST.'/purchase/'.$number.'/'
                && preg_match('/^(?:1[0-2]|[1-9]):[0-5]\d [ap]m$/D', $clock)
                ? DateTimeImmutable::createFromFormat('!Y-m-d g:i a', $date.' '.$clock, new DateTimeZone(self::ZONE)) : false;
            if (! $start || $start->format('Y-m-d g:i a') !== $date.' '.$clock || $start <= $now) {
                continue;
            }
            $rows[] = [
                'id' => 'frida-'.$number, 'source_url' => $url, 'title' => $title,
                'summary' => 'Screening at The Frida Cinema in Santa Ana.',
                'start_date' => $start->format(DATE_ATOM), 'end_date' => $start->format('Y-m-d'),
                'end_time_to_be_confirmed' => true, 'timezone' => self::ZONE,
                'location_type' => 'venue', 'venue_name' => self::VENUE, 'venue_address' => self::ADDRESS,
                'city' => 'Santa Ana', 'country_code' => 'US',
                'venue_latitude' => 33.748084, 'venue_longitude' => -117.864606,
                'event_status' => 'scheduled', 'artwork_url' => $image,
                'external_ticket_url' => $ticket,
            ];
        }
    }

    private function image(?string $url): bool
    {
        return is_string($url)
            && (bool) preg_match('~^https://s3\.amazonaws\.com/nightjarprod/content/uploads/sites/344/20\d{2}/(?:0[1-9]|1[0-2])/\d{8}/[A-Za-z0-9_-]+(?:-scaled)?\.(?:jpe?g|png|webp)$~iD', $url)
            && EventArtwork::isSpecific($url);
    }

    private function guard(string $url, array $defaults): void
    {
        $identity = $defaults['verified_venue_identity'] ?? null;
        if ($url !== self::URL || ($defaults['timezone'] ?? null) !== self::ZONE
            || ($defaults['country_code'] ?? null) !== 'US' || ($defaults['city'] ?? null) !== 'Santa Ana'
            || ($defaults['venue_name'] ?? null) !== self::VENUE
            || ($defaults['allowed_hosts'] ?? null) !== [self::HOST]
            || ! is_array($identity) || ($identity['country_code'] ?? null) !== 'US'
            || ($identity['name'] ?? null) !== self::VENUE
            || ($identity['latitude'] ?? null) !== 33.748084
            || ($identity['longitude'] ?? null) !== -117.864606
            || ($identity['venue_address'] ?? null) !== self::ADDRESS) {
            throw new RuntimeException('The Frida Cinema requires its reviewed official origin and venue.');
        }
    }

    private function issue(string $message): void
    {
        if (count($this->issues) < 20) $this->issues[] = $message;
    }

    private function xpath(string $html): DOMXPath
    {
        $dom = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        try {
            if (! $dom->loadHTML('<?xml encoding="UTF-8">'.$html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
                throw new RuntimeException('The official cinema calendar HTML could not be read.');
            }
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }

        return new DOMXPath($dom);
    }
}
