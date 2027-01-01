<?php

namespace App\Services\EventSources;

use DateTimeImmutable;
use DateTimeZone;
use RuntimeException;
use Throwable;

/** Bounded first-party GAM festival cards joined to their published Event data. */
final class GamSantiagoCalendar
{
    public const URL = 'https://gam.cl/es/teatro-a-mil-2027/';
    private const CURSOR = 'events:gam-santiago-fitam-2027:cursor:v1';
    private const MAX_DETAILS = 4;
    private const ADDRESS = "Av. Libertador Bernardo O'Higgins 227";

    private array $issues = [];

    public function reviewIssues(): array { return $this->issues; }

    public function fetch(array $definition, EventSourceFetcher $fetcher): string
    {
        $this->guard($definition);
        $this->issues = [];
        $deadline = microtime(true) + min(20.0, max(1.0, (float) ($definition['_timeout'] ?? 20)));
        $index = $fetcher->fetch(['url' => self::URL, 'allowed_hosts' => ['gam.cl'],
            'format' => 'jsonld', '_timeout' => min(7.0, max(.2, $deadline - microtime(true) - 1))]);
        $cards = $this->cards($index);
        $offset = ($definition['_dry_run'] ?? false) ? 0 : (int) app(SourceRefreshCheckpoint::class)->get(self::CURSOR, 0);
        $offset %= count($cards);
        $details = [];
        $attempted = 0;
        for ($i = 0; $i < min(self::MAX_DETAILS, count($cards)); $i++) {
            if ($deadline - microtime(true) < 1.5) break;
            $card = $cards[($offset + $i) % count($cards)];
            $attempted++;
            try {
                $details[$card['url']] = $fetcher->fetch(['url' => $card['url'],
                    'allowed_hosts' => ['gam.cl'], 'format' => 'jsonld',
                    '_timeout' => min(3.0, max(.2, $deadline - microtime(true) - .2))]);
            } catch (Throwable $error) {
                if ($error instanceof SourceProviderCooldown || preg_match('/HTTP (?:429|503)\b/', $error->getMessage())) throw $error;
                $this->issues[] = 'GAM show detail unavailable: '.$card['url'];
            }
        }
        if (! ($definition['_dry_run'] ?? false)) {
            app(SourceRefreshCheckpoint::class)->put(self::CURSOR,
                ($offset + max(1, $attempted)) % count($cards), now()->addDays(30)->timestamp);
        }
        $fetchIssues = $this->issues;
        $rows = $this->fromPages($index, $details);
        $this->issues = array_slice(array_merge($fetchIssues, $this->issues), 0, 20);
        if ($rows === []) $this->issues[] = 'No complete future GAM session in this bounded batch.';

        return json_encode(['events' => $rows, 'review_issues' => $this->issues], JSON_THROW_ON_ERROR);
    }

    /** A pure join used for no-write previews and fake-HTTP tests. */
    public function fromPages(string $index, array $details, ?DateTimeImmutable $reference = null): array
    {
        $this->issues = [];
        $now = $reference ?? new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $rows = [];
        foreach ($this->cards($index) as $card) {
            if (! isset($details[$card['url']])) continue;
            try {
                $row = $this->session($details[$card['url']], $card, $now);
                if ($row !== null) $rows[$row['id']] = $row;
            } catch (Throwable $error) {
                $this->issues[] = 'GAM card/detail lacks a complete on-site session: '.$card['url'];
            }
        }
        return array_values($rows);
    }

    public function parse(string $body, string $sourceUrl, array $defaults): array
    {
        $this->guard([...$defaults, 'url' => $sourceUrl, 'format' => 'gam-santiago-public']);
        $data = json_decode($body, true, 32, JSON_THROW_ON_ERROR);
        if (! is_array($data) || ! is_array($data['events'] ?? null) || ! array_is_list($data['events'])
            || count($data['events']) > self::MAX_DETAILS || ! is_array($data['review_issues'] ?? null)) {
            throw new RuntimeException('GAM projection is malformed.');
        }
        $this->issues = array_slice(array_filter($data['review_issues'], 'is_string'), 0, 20);
        $seen = [];
        foreach ($data['events'] as $row) {
            if (! is_array($row)) throw new RuntimeException('GAM projection has a malformed row.');
            $url = $row['source_url'] ?? '';
            $start = $this->utc($row['start_date'] ?? '');
            $end = $this->utc($row['end_date'] ?? '');
            $id = 'gam-'.substr(hash('sha256', $url.'|'.$start?->format('Y-m-d\TH:i:s\Z')), 0, 40);
            if (! $this->detailUrl($url) || ! $this->image($row['artwork_url'] ?? '')
                || $start === null || $end === null || $end <= $start || $end > $start->modify('+5 hours')
                || ($row['id'] ?? null) !== $id || isset($seen[$id])
                || ! is_string($row['title'] ?? null) || trim($row['title']) === '' || mb_strlen($row['title']) > 191
                || ! str_starts_with((string) ($row['venue_name'] ?? ''), 'Centro Gabriela Mistral - GAM - ')
                || ($row['venue_address'] ?? null) !== self::ADDRESS
                || ($row['city'] ?? null) !== 'Santiago' || ($row['country_code'] ?? null) !== 'CL'
                || ($row['timezone'] ?? null) !== 'America/Santiago'
                || ($row['event_status'] ?? null) !== 'scheduled'
                || ($row['external_ticket_url'] ?? null) !== null) {
                throw new RuntimeException('GAM projection lost its corroborated timed session.');
            }
            $seen[$id] = true;
        }
        return $data['events'];
    }

    private function cards(string $html): array
    {
        if (strlen($html) > EventSourceFetcher::MAX_BYTES
            || ! preg_match('~<title>(?:Festival Internacional Teatro a Mil 2027(?: \| GAM)?|GAM \| Festival Internacional Teatro a Mil 2027)</title>~', $html)
            || ! preg_match_all('~<article class="g-card g-card--box">(.*?)</article>~s', $html, $matches)) {
            throw new RuntimeException('GAM official festival index changed.');
        }
        if (count($matches[1]) > 120) throw new RuntimeException('GAM festival index exceeded its reviewed bound.');
        $cards = [];
        foreach ($matches[1] as $card) {
            if (! preg_match('~<h3 class="g-card__title"><a href="([^"]+)">(.*?)</a></h3>~s', $card, $title)
                || ! preg_match('~<img src="([^"]+)"~', $card, $image)
                || ! preg_match('~<div class="g-card__meta">(.*?)</div>~s', $card, $meta)) continue;
            $url = html_entity_decode($title[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $name = trim(html_entity_decode(strip_tags($title[2]), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            $imagePath = html_entity_decode($image[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
            // Adjacent date and weekday spans need a boundary; strip_tags()
            // alone turns "2027</span><span>Mi" into "2027Mi".
            $dateText = trim(preg_replace('/\s+/u', ' ', html_entity_decode(
                preg_replace('~<[^>]+>~', ' ', $meta[1]), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
            if (! $this->detailUrl($url) || ! $this->image('https://gam.cl'.$imagePath)
                || $name === '' || mb_strlen($name) > 191
                || ! preg_match('/^\s*(\d{1,2})\b.*\bEne\s+2027\b/iu', $dateText, $date)
                || (int) $date[1] < 1 || (int) $date[1] > 31) {
                $this->issues[] = 'GAM index card lacks a corroborated January 2027 date: '.$url;
                continue;
            }
            $cards[$url] = ['url' => $url, 'title' => $name,
                'image_path' => $imagePath, 'first_day' => (int) $date[1]];
        }
        if ($cards === []) throw new RuntimeException('No first-party GAM festival cards were corroborated.');
        return array_values($cards);
    }

    private function session(string $html, array $card, DateTimeImmutable $now): ?array
    {
        if (strlen($html) > EventSourceFetcher::MAX_BYTES
            || ! preg_match('~<link rel="canonical" href="([^"]+)"~', $html, $canonical)
            || $canonical[1] !== $card['url']
            || ! preg_match('~<meta property="og:image" content="([^"]+)"~', $html, $ogImage)
            || ! preg_match('~<h1[^>]*>(.*?)</h1>~s', $html, $heading)
            || ! preg_match('~<script type="application/ld\+json">(.*?)</script>~s', $html, $script)) {
            throw new RuntimeException('GAM show identity changed.');
        }
        $title = trim(html_entity_decode(strip_tags($heading[1]), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        if ($title === '' || mb_strlen($title) > 191
            || ! str_starts_with(mb_strtolower($card['title']), mb_strtolower($title))) {
            throw new RuntimeException('The GAM index and show title differ.');
        }
        $data = json_decode($script[1], true, 32, JSON_THROW_ON_ERROR);
        $image = $data['image'][0] ?? null;
        $location = $data['location'] ?? [];
        $address = $location['address'] ?? [];
        $venue = trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags((string) ($location['name'] ?? '')), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
        if (($data['@type'] ?? null) !== 'Event'
            || ! str_starts_with(mb_strtolower((string) ($data['name'] ?? '')), mb_strtolower($title))
            || ($data['organizer']['name'] ?? null) !== 'Centro Gabriela Mistral - GAM'
            || ($data['eventStatus'] ?? null) !== 'https://schema.org/EventScheduled'
            || ($data['eventAttendanceMode'] ?? null) !== 'https://schema.org/OfflineEventAttendanceMode'
            || ! str_starts_with($venue, 'Centro Gabriela Mistral - GAM - ')
            || mb_strlen($venue) > 191
            || ($address['streetAddress'] ?? null) !== self::ADDRESS
            || ($address['addressLocality'] ?? null) !== 'Santiago'
            || ($address['addressCountry'] ?? null) !== 'CL'
            || ! $this->image($image)
            || $ogImage[1] !== $image) {
            throw new RuntimeException('GAM show venue or artwork differs from its official card.');
        }
        $start = $this->local($data['startDate'] ?? '');
        $last = $this->local($data['endDate'] ?? '');
        if ($start === null || $last === null || $last < $start || $last > $start->modify('+366 days')) {
            throw new RuntimeException('GAM show has no bounded published start and run end.');
        }
        if ($start->format('Y-m') !== '2027-01' || (int) $start->format('j') !== $card['first_day']) {
            throw new RuntimeException('GAM card and show disagree on the first performance date.');
        }
        if ($start <= $now || $start > $now->modify('+730 days')) return null;
        if (! preg_match('~<div class="g-aside__block g-aside__rich g-aside__box">(.*?)</div>~s', $html, $durationBox)) {
            throw new RuntimeException('GAM show lacks its visible performance details.');
        }
        $plain = html_entity_decode(preg_replace('~<[^>]+>~', ' ', $durationBox[1]), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        if (! preg_match('/Duraci[oó]n\s*:?\s*(\d{2,3})\s*min\b/iu', $plain, $duration)
            || (int) $duration[1] < 30 || (int) $duration[1] > 300) {
            throw new RuntimeException('GAM show has no explicit bounded duration.');
        }
        $end = $start->modify('+'.(int) $duration[1].' minutes');
        $startUtc = $start->setTimezone(new DateTimeZone('UTC'));
        $endUtc = $end->setTimezone(new DateTimeZone('UTC'));
        $id = 'gam-'.substr(hash('sha256', $card['url'].'|'.$startUtc->format('Y-m-d\TH:i:s\Z')), 0, 40);
        return ['id' => $id, 'source_url' => $card['url'], 'title' => $title,
            'start_date' => $startUtc->format('Y-m-d\TH:i:s\Z'),
            'end_date' => $endUtc->format('Y-m-d\TH:i:s\Z'),
            'timezone' => 'America/Santiago', 'location_type' => 'venue',
            'venue_name' => $venue, 'venue_address' => self::ADDRESS,
            'city' => 'Santiago', 'country_code' => 'CL', 'event_status' => 'scheduled',
            'artwork_url' => $image, 'external_ticket_url' => null,
            'summary' => $title.' at '.$venue.'.'];
    }

    private function local(mixed $value): ?DateTimeImmutable
    {
        if (! is_string($value) || ! preg_match('/^202[67]-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}$/D', $value)) return null;
        $date = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s', $value, new DateTimeZone('America/Santiago'));
        return $date && $date->format('Y-m-d\TH:i:s') === $value ? $date : null;
    }

    private function utc(mixed $value): ?DateTimeImmutable
    {
        if (! is_string($value) || ! preg_match('/^20\d{2}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/D', $value)) return null;
        try { $date = new DateTimeImmutable($value); } catch (Throwable) { return null; }
        return $date->format('Y-m-d\TH:i:s\Z') === $value ? $date : null;
    }

    private function detailUrl(mixed $url): bool
    {
        return is_string($url) && preg_match('~^https://gam\.cl/es/que-hacer-en-gam/[a-z0-9-]+/[a-z0-9-]+/$~D', $url) === 1;
    }

    private function image(mixed $url): bool
    {
        return is_string($url) && preg_match('~^https://gam\.cl/media/images/[a-z0-9_./-]+\.(?:jpe?g|png|webp)$~iD', $url) === 1;
    }

    private function guard(array $definition): void
    {
        if (($definition['url'] ?? null) !== self::URL || ($definition['format'] ?? null) !== 'gam-santiago-public') {
            throw new RuntimeException('GAM reader accepts only its reviewed official festival index.');
        }
    }
}
