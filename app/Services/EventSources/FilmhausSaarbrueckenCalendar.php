<?php

namespace App\Services\EventSources;

use DateTimeImmutable;
use DateTimeZone;
use DOMDocument;
use DOMXPath;
use Illuminate\Support\Facades\Cache;
use RuntimeException;
use Throwable;

/** Official timed screenings joined to each film's specific artwork. */
final class FilmhausSaarbrueckenCalendar
{
    public const URL = 'https://filmhaus-sb.de/programm';
    private const CONTACT = 'https://filmhaus-sb.de/mehr/anfahrt-kontakt';
    private const HOST = 'filmhaus-sb.de';
    private const ZONE = 'Europe/Berlin';
    private const VENUE = 'Filmhaus Saarbrücken';
    private const ADDRESS = 'Mainzer Straße 8, 66111 Saarbrücken, Germany';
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
        $deadline = microtime(true) + min(20.0, max(.1, (float) ($definition['_timeout'] ?? 20)));
        $contact = $fetcher->fetch(['url' => self::CONTACT, 'format' => 'jsonld',
            'allowed_hosts' => [self::HOST], '_timeout' => min(5.0, max(.1, $deadline - microtime(true) - 1))]);
        $this->checkContact($contact);
        $index = $fetcher->fetch(['url' => self::URL, 'format' => 'jsonld',
            'allowed_hosts' => [self::HOST], '_timeout' => min(6.0, max(.1, $deadline - microtime(true) - 1))]);
        $films = $this->filmLinks($index);
        $ranked = [];
        foreach ($films as $url => $title) {
            $key = 'events:filmhaus-sb:poster:v1:'.hash('sha256', $url);
            $saved = Cache::get($key);
            $ranked[] = ['url' => $url, 'title' => $title, 'key' => $key,
                'saved' => is_array($saved) ? $saved : [], 'checked_at' => (int) ($saved['checked_at'] ?? 0)];
        }
        usort($ranked, static fn ($a, $b) => [$a['checked_at'], $a['url']] <=> [$b['checked_at'], $b['url']]);
        $images = [];
        $attempted = 0;
        foreach ($ranked as $film) {
            $saved = $film['saved'];
            $savedImage = $this->image($saved['image'] ?? null) ? $saved['image'] : null;
            if ($film['checked_at'] > time() - ($savedImage ? 86400 : 21600)) {
                if ($savedImage) $images[$film['url']] = $savedImage;
                continue;
            }
            if ($attempted >= 8 || $deadline - microtime(true) < 2.2) {
                if ($savedImage) $images[$film['url']] = $savedImage;
                continue;
            }
            $attempted++;
            try {
                $detail = $fetcher->fetch(['url' => $film['url'], 'format' => 'jsonld',
                    'allowed_hosts' => [self::HOST],
                    '_timeout' => min(3.5, max(.1, $deadline - microtime(true) - .2))]);
                $image = $this->detailImage($film['url'], $film['title'], $detail);
                if ($image !== null) $images[$film['url']] = $image;
                if (($definition['_dry_run'] ?? false) !== true) {
                    Cache::put($film['key'], ['image' => $image, 'checked_at' => time()], now()->addDays(2));
                }
            } catch (Throwable $error) {
                if ($error instanceof SourceProviderCooldown
                    || preg_match('/Source returned HTTP (?:429|503)\b/', $error->getMessage())) throw $error;
                if ($savedImage) $images[$film['url']] = $savedImage;
                elseif (($definition['_dry_run'] ?? false) !== true) {
                    Cache::put($film['key'], ['image' => null, 'checked_at' => time()], now()->addHours(6));
                }
                $this->issue('An official film page or its artwork needs review.');
            }
        }
        $fetchIssues = $this->issues;
        $rows = $this->fromPages($contact, $index, $images);
        $this->issues = array_slice(array_values(array_unique([...$fetchIssues, ...$this->issues])), 0, 20);
        if (count($rows) < 2) throw new RuntimeException('The Filmhaus calendar has fewer than two corroborated future screenings.');

        return json_encode(['events' => $rows, 'review_issues' => $this->issues], JSON_THROW_ON_ERROR);
    }

    /** Pure projection used by fake-HTTP tests and no-write previews. */
    public function fromPages(string $contact, string $index, array $images, ?DateTimeImmutable $reference = null): array
    {
        $this->issues = [];
        $this->checkContact($contact);
        $this->filmLinks($index); // Also verifies that this is the official programme.
        $now = ($reference ?? new DateTimeImmutable('now', new DateTimeZone(self::ZONE)))
            ->setTimezone(new DateTimeZone(self::ZONE));
        $rows = [];
        foreach ($this->jsonLd($index) as $node) {
            if (! is_array($node) || ($node['@type'] ?? null) !== 'ScreeningEvent'
                || ($node['eventStatus'] ?? null) !== 'https://schema.org/EventScheduled'
                || ($node['offers']['availability'] ?? null) !== 'https://schema.org/InStock'
                || ($node['location']['@type'] ?? null) !== 'MovieTheater'
                || ($node['location']['name'] ?? null) !== self::VENUE) continue;
            $title = $node['name'] ?? null;
            $filmTitle = $node['workPresented']['name'] ?? null;
            $url = $node['offers']['url'] ?? null;
            $dateText = $node['startDate'] ?? null;
            if (! is_string($title) || trim($title) === '' || mb_strlen($title) > 191
                || ! is_string($filmTitle)
                || VerifiedVenueIdentity::name($title) !== VerifiedVenueIdentity::name($filmTitle)
                || ! $this->filmUrl($url) || ! $this->image($images[$url] ?? null)
                || ! is_string($dateText)) continue;
            $start = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:sP', $dateText);
            $local = $start ? $start->setTimezone(new DateTimeZone(self::ZONE)) : null;
            if (! $local || $local->format(DATE_ATOM) !== $dateText || $local <= $now) continue;
            $id = 'filmhaus-sb-'.substr(hash('sha256', $url.'|'.$dateText), 0, 32);
            $rows[$id] = [
                'id' => $id, 'source_url' => $url, 'title' => $title,
                'summary' => 'Film screening at Filmhaus Saarbrücken.',
                'start_date' => $dateText, 'end_date' => $local->format('Y-m-d'),
                'end_time_to_be_confirmed' => true, 'timezone' => self::ZONE,
                'location_type' => 'venue', 'venue_name' => self::VENUE,
                'venue_address' => self::ADDRESS, 'city' => 'Saarbrücken', 'country_code' => 'DE',
                'venue_latitude' => 49.23208, 'venue_longitude' => 6.99989,
                'event_status' => 'scheduled', 'artwork_url' => $images[$url],
                'external_ticket_url' => $url,
            ];
        }
        $rows = array_values($rows);
        usort($rows, static fn ($a, $b) => [$a['start_date'], $a['id']] <=> [$b['start_date'], $b['id']]);
        if (count($rows) > 200) {
            $this->issue('Screenings after the first 200 were held for a later refresh.');
            $rows = array_slice($rows, 0, 200);
        }
        if (count($rows) < count($this->jsonLd($index))) $this->issue('Incomplete or unillustrated screenings were held.');

        return $rows;
    }

    public function parse(string $body, string $sourceUrl, array $defaults): array
    {
        $this->guard($sourceUrl, $defaults);
        $data = json_decode($body, true, 24, JSON_THROW_ON_ERROR);
        if (! is_array($data) || ! is_array($data['events'] ?? null) || ! array_is_list($data['events'])
            || count($data['events']) < 2 || count($data['events']) > 200
            || ! is_array($data['review_issues'] ?? null)) {
            throw new RuntimeException('The Filmhaus screening projection changed.');
        }
        $this->issues = array_slice(array_values(array_filter($data['review_issues'], 'is_string')), 0, 20);
        $seen = [];
        foreach ($data['events'] as $row) {
            $id = $row['id'] ?? null;
            $url = $row['source_url'] ?? null;
            $dateText = $row['start_date'] ?? null;
            $start = is_string($dateText) ? DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:sP', $dateText) : false;
            $local = $start ? $start->setTimezone(new DateTimeZone(self::ZONE)) : null;
            if (! is_string($id) || isset($seen[$id]) || ! $this->filmUrl($url)
                || ! is_string($dateText) || $id !== 'filmhaus-sb-'.substr(hash('sha256', $url.'|'.$dateText), 0, 32)
                || ! $local || $local->format(DATE_ATOM) !== $dateText
                || ($row['end_date'] ?? null) !== $local->format('Y-m-d')
                || ($row['end_time_to_be_confirmed'] ?? null) !== true
                || ! is_string($row['title'] ?? null) || trim($row['title']) === '' || mb_strlen($row['title']) > 191
                || ($row['timezone'] ?? null) !== self::ZONE || ($row['city'] ?? null) !== 'Saarbrücken'
                || ($row['country_code'] ?? null) !== 'DE' || ($row['venue_name'] ?? null) !== self::VENUE
                || ($row['venue_address'] ?? null) !== self::ADDRESS
                || ($row['venue_latitude'] ?? null) !== 49.23208
                || ($row['venue_longitude'] ?? null) !== 6.99989
                || ($row['external_ticket_url'] ?? null) !== $url
                || ! $this->image($row['artwork_url'] ?? null)) {
                throw new RuntimeException('A Filmhaus showing lost its reviewed date, identity or artwork.');
            }
            $seen[$id] = true;
        }

        return $data['events'];
    }

    private function checkContact(string $html): void
    {
        $text = preg_replace('/\s+/u', ' ', (string) $this->xpath($html)->evaluate('string(/html)'));
        if (! str_contains($text, 'Filmhaus') || ! str_contains($text, 'Mainzer Straße 8')
            || ! str_contains($text, '66111 Saarbrücken')) {
            throw new RuntimeException('The Filmhaus official address changed.');
        }
    }

    private function filmLinks(string $index): array
    {
        $title = $this->xpath($index)->evaluate('string(//title)');
        if (! str_contains($title, 'Filmhaus Saarbrücken')) {
            throw new RuntimeException('The official Filmhaus programme identity changed.');
        }
        $films = [];
        foreach ($this->jsonLd($index) as $node) {
            if (! is_array($node) || ($node['@type'] ?? null) !== 'ScreeningEvent'
                || ($node['location']['name'] ?? null) !== self::VENUE
                || ! $this->filmUrl($node['offers']['url'] ?? null)
                || ! is_string($node['name'] ?? null)) continue;
            $url = $node['offers']['url'];
            if (isset($films[$url]) && VerifiedVenueIdentity::name($films[$url]) !== VerifiedVenueIdentity::name($node['name'])) {
                throw new RuntimeException('A film link points to conflicting official titles.');
            }
            $films[$url] = $node['name'];
        }
        if (count($films) < 2) throw new RuntimeException('The official Filmhaus programme has fewer than two films.');

        return $films;
    }

    private function detailImage(string $url, string $title, string $html): ?string
    {
        if (! $this->filmUrl($url)) return null;
        $xp = $this->xpath($html);
        $heading = trim((string) $xp->evaluate('string(//h1)'));
        $image = trim((string) $xp->evaluate('string(//div[contains(concat(" ",normalize-space(@class)," ")," movie-stage__picture ")]/img/@src)'));
        if (VerifiedVenueIdentity::name($heading) !== VerifiedVenueIdentity::name($title) || ! $this->image($image)) return null;

        return $image;
    }

    private function filmUrl(mixed $url): bool
    {
        return is_string($url) && (bool) preg_match('~^https://filmhaus-sb\.de/programm/film/[a-z0-9-]+$~D', $url);
    }

    private function image(mixed $url): bool
    {
        return is_string($url) && (bool) preg_match('~^https://cdn\.cineweb\.de/media/(?:filmbilder/1600/\d+/\d+|kinofilmbilder/solar/landscape/1600/\d+_\d+)\.jpe?g$~iD', $url)
            && EventArtwork::isSpecific($url);
    }

    private function guard(string $url, array $defaults): void
    {
        $identity = $defaults['verified_venue_identity'] ?? null;
        if ($url !== self::URL || ($defaults['timezone'] ?? null) !== self::ZONE
            || ($defaults['country_code'] ?? null) !== 'DE' || ($defaults['city'] ?? null) !== 'Saarbrücken'
            || ($defaults['venue_name'] ?? null) !== self::VENUE
            || ($defaults['allowed_hosts'] ?? null) !== [self::HOST]
            || ! is_array($identity) || ($identity['name'] ?? null) !== self::VENUE
            || ($identity['venue_address'] ?? null) !== self::ADDRESS
            || ($identity['latitude'] ?? null) !== 49.23208
            || ($identity['longitude'] ?? null) !== 6.99989) {
            throw new RuntimeException('Filmhaus requires the reviewed official programme and venue identity.');
        }
    }

    private function jsonLd(string $html): array
    {
        preg_match_all('~<script\b[^>]*\btype\s*=\s*[\'\"]application/ld\+json[\'\"][^>]*>(.*?)</script\s*>~is', $html, $matches);
        $rows = [];
        foreach ($matches[1] as $json) {
            $data = json_decode($json, true);
            if (is_array($data) && array_is_list($data)) array_push($rows, ...$data);
            elseif (is_array($data) && is_array($data['@graph'] ?? null)) array_push($rows, ...$data['@graph']);
        }

        return $rows;
    }

    private function xpath(string $html): DOMXPath
    {
        $dom = new DOMDocument;
        $old = libxml_use_internal_errors(true);
        try {
            if (! $dom->loadHTML('<?xml encoding="UTF-8">'.$html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
                throw new RuntimeException('The official Filmhaus page could not be read.');
            }
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($old);
        }

        return new DOMXPath($dom);
    }

    private function issue(string $message): void
    {
        if (count($this->issues) < 20 && ! in_array($message, $this->issues, true)) $this->issues[] = $message;
    }
}
