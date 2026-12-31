<?php

namespace App\Services\EventSources;

use DateTimeImmutable;
use DateTimeZone;
use DOMDocument;
use DOMElement;
use DOMXPath;
use RuntimeException;
use Throwable;

/** First-party Carbonhouse cards, each checked against its own Alamodome detail. */
final class AlamodomeCalendar
{
    public const URL = 'https://www.alamodome.com/events';
    private const ZONE = 'America/Chicago';
    private const ADDRESS = '100 Montana Street, San Antonio, TX 78203, United States';
    private array $issues = [];

    public function reviewIssues(): array { return $this->issues; }

    public function fetch(array $source, EventSourceFetcher $fetcher): string
    {
        $this->guard($source['url'] ?? '', [
            'timezone' => $source['default_timezone'] ?? null,
            'country_code' => $source['default_country_code'] ?? null,
            'city' => $source['default_city'] ?? null,
            'venue_name' => $source['default_venue_name'] ?? null,
        ]);
        $deadline = microtime(true) + min(20.0, max(.1, (float) ($source['_timeout'] ?? 20)));
        $index = $fetcher->fetch([...$source, 'format' => 'jsonld', '_timeout' => min(6.0, max(.1, $deadline - microtime(true) - 1))]);
        $details = [];
        foreach (array_slice($this->cards($index), 0, 10) as $card) {
            if ($deadline - microtime(true) < 1.5) break;
            try {
                $details[$card['url']] = $fetcher->fetch([
                    'url' => $card['url'], 'format' => 'jsonld',
                    'allowed_hosts' => ['www.alamodome.com'],
                    '_timeout' => min(2.5, max(.1, $deadline - microtime(true) - .2)),
                ]);
            } catch (Throwable $error) {
                if ($error instanceof SourceProviderCooldown || preg_match('/Source returned HTTP (?:429|503)\b/', $error->getMessage())) throw $error;
                $this->issue('An official show detail could not be checked.');
            }
        }
        $rows = $this->fromPages($index, $details);
        if ($rows === []) throw new RuntimeException('No complete future Alamodome show survived review.');

        return json_encode(['events' => $rows, 'review_issues' => $this->issues], JSON_THROW_ON_ERROR);
    }

    public function fromPages(string $index, array $details, ?DateTimeImmutable $reference = null): array
    {
        $this->issues = [];
        $rows = [];
        foreach ($this->cards($index) as $card) {
            $row = isset($details[$card['url']]) && is_string($details[$card['url']])
                ? $this->show($card, $details[$card['url']], $reference) : null;
            if ($row === null) {
                $this->issue('An incomplete or conflicting official show was held.');
                continue;
            }
            $rows[] = $row;
        }

        return $rows;
    }

    public function parse(string $body, string $sourceUrl, array $defaults): array
    {
        $this->guard($sourceUrl, $defaults);
        $payload = json_decode($body, true, 16, JSON_THROW_ON_ERROR);
        if (! is_array($payload) || ! is_array($payload['events'] ?? null)
            || ! array_is_list($payload['events']) || count($payload['events']) < 1 || count($payload['events']) > 10
            || ! is_array($payload['review_issues'] ?? null)) {
            throw new RuntimeException('Alamodome projection changed.');
        }
        $this->issues = array_slice(array_values(array_filter($payload['review_issues'], 'is_string')), 0, 20);
        $seen = [];
        foreach ($payload['events'] as $row) {
            $url = $row['source_url'] ?? null;
            $start = is_string($row['start_date'] ?? null)
                ? DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:sP', $row['start_date']) : false;
            $local = $start ? $start->setTimezone(new DateTimeZone(self::ZONE)) : null;
            if (! is_string($url) || ! preg_match('~^https://www\.alamodome\.com/events/detail/[a-z0-9-]+-20\d{2}$~D', $url)
                || ! is_string($row['title'] ?? null) || trim($row['title']) === '' || mb_strlen($row['title']) > 191
                || ($row['id'] ?? null) !== 'alamodome-'.substr(hash('sha256', $url), 0, 32)
                || isset($seen[$row['id']]) || ($row['venue_name'] ?? null) !== 'Alamodome'
                || ($row['venue_address'] ?? null) !== self::ADDRESS || ($row['city'] ?? null) !== 'San Antonio'
                || ($row['country_code'] ?? null) !== 'US' || ($row['timezone'] ?? null) !== self::ZONE
                || ! $local || $local->format(DATE_ATOM) !== $row['start_date']
                || ($row['end_date'] ?? null) !== $local->format('Y-m-d')
                || ($row['end_time_to_be_confirmed'] ?? null) !== true
                || ! is_string($row['artwork_url'] ?? null) || ! $this->image($row['artwork_url'])
                || ! in_array($row['external_ticket_url'] ?? null, [null, $url], true)) {
                throw new RuntimeException('An Alamodome projection lost its reviewed facts.');
            }
            $seen[$row['id']] = true;
        }

        return $payload['events'];
    }

    private function cards(string $html): array
    {
        if (! $this->addressVisible($html)) throw new RuntimeException('The official venue address disappeared.');
        $xp = $this->xpath($html);
        $cards = [];
        foreach ($xp->query("//*[@id='eventsList']//*[contains(concat(' ',normalize-space(@class),' '),' entry ')]") as $node) {
            if (! $node instanceof DOMElement) continue;
            $url = trim((string) $xp->evaluate('string(.//h3[contains(@class,"event_title")]/a/@href)', $node));
            $title = trim((string) $xp->evaluate('string(.//h3[contains(@class,"event_title")]/a)', $node));
            $date = $xp->query('.//*[contains(@class,"event_date")]//*[contains(@class,"m-date__singleDate")]', $node);
            $time = trim((string) $xp->evaluate('string(.//div[contains(@class,"info")]//span[contains(@class,"time")])', $node));
            if (! preg_match('~^https://www\.alamodome\.com/events/detail/[a-z0-9-]+-(20\d{2})$~D', $url, $year)
                || $title === '' || count($date) !== 1 || preg_match('/cancel|postpon|resched/i', $title)
                || ! preg_match('/\bTime:\s*((?:1[0-2]|[1-9]):[0-5]\d\s*[AP]M)\b/i', $time, $clock)) continue;
            $month = trim((string) $xp->evaluate('string(.//*[contains(@class,"m-date__month")])', $date->item(0)));
            $day = trim((string) $xp->evaluate('string(.//*[contains(@class,"m-date__day")])', $date->item(0)));
            $shortMonth = ucfirst(strtolower(substr($month, 0, 3)));
            $dateValue = DateTimeImmutable::createFromFormat('!M j Y', "$shortMonth $day $year[1]", new DateTimeZone(self::ZONE));
            if (! $dateValue || $dateValue->format('M j Y') !== "$shortMonth ".(int) $day.' '.$year[1]) continue;
            $cards[$url] = ['url' => $url, 'title' => $title, 'date' => $dateValue->format('Y-m-d'),
                'clock' => strtoupper(preg_replace('/\s+/', '', $clock[1]))];
        }

        return array_values($cards);
    }

    private function show(array $card, string $html, ?DateTimeImmutable $reference): ?array
    {
        if (! $this->addressVisible($html)) return null;
        $xp = $this->xpath($html);
        $title = trim((string) $xp->evaluate('string(//h1[contains(@class,"summary")])'));
        $month = trim((string) $xp->evaluate('string(//div[contains(@class,"event_detail")]//div[contains(@class,"event_date")]//*[contains(@class,"m-date__month")])'));
        $day = trim((string) $xp->evaluate('string(//div[contains(@class,"event_detail")]//div[contains(@class,"event_date")]//*[contains(@class,"m-date__day")])'));
        $time = strtoupper(preg_replace('/\s+/', '', trim((string) $xp->evaluate('string(//div[contains(@class,"event_detail")]//p[contains(@class,"time")])'))));
        $image = trim((string) $xp->evaluate('string(//meta[@property="og:image"]/@content)'));
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $card['date'], new DateTimeZone(self::ZONE));
        $description = trim((string) $xp->evaluate('string(//div[contains(@class,"event_detail")]//div[contains(@class,"description")])'));
        if ($title !== $card['title'] || ! $date || ucfirst(strtolower(substr($month, 0, 3))) !== $date->format('M') || (int) $day !== (int) $date->format('j')
            || $time === '' || $time !== $card['clock'] || ! $this->image($image)
            || ! preg_match('/\b(?:'.preg_quote($date->format('M'), '/').'|'.preg_quote($date->format('F'), '/').')\s+0?'.(int) $day.'\s*,\s*'.$date->format('Y').'\b/i', $description)
            || preg_match('/cancel|postpon|resched/i', $title)) return null;
        $start = DateTimeImmutable::createFromFormat('!Y-m-d g:iA', $card['date'].' '.$time, new DateTimeZone(self::ZONE));
        if (! $start || $start <= ($reference ?? new DateTimeImmutable('now', new DateTimeZone(self::ZONE)))) return null;

        return [
            'id' => 'alamodome-'.substr(hash('sha256', $card['url']), 0, 32),
            'source_url' => $card['url'], 'title' => $title,
            'summary' => 'At Alamodome in San Antonio, Texas.',
            'start_date' => $start->format(DATE_ATOM), 'end_date' => $start->format('Y-m-d'),
            'end_time_to_be_confirmed' => true, 'timezone' => self::ZONE,
            'location_type' => 'venue', 'venue_name' => 'Alamodome',
            'venue_address' => self::ADDRESS, 'city' => 'San Antonio', 'region' => 'Texas', 'country_code' => 'US',
            'event_status' => 'scheduled', 'artwork_url' => $image, 'external_ticket_url' => $card['url'],
        ];
    }

    private function image(string $url): bool
    {
        return (bool) preg_match('~^https://www\.alamodome\.com/assets/img/[^?#]+\.(?:jpe?g|png|webp)$~iD', $url)
            && EventArtwork::isSpecific($url);
    }

    private function addressVisible(string $html): bool
    {
        return (bool) preg_match('~<address>\s*100 Montana St\s*,\s*<br\s*/?>\s*San Antonio, TX 78203\b~i', $html);
    }

    private function xpath(string $html): DOMXPath
    {
        $dom = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        try { $dom->loadHTML($html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING); }
        finally { libxml_clear_errors(); libxml_use_internal_errors($previous); }
        return new DOMXPath($dom);
    }

    private function guard(string $url, array $defaults): void
    {
        if ($url !== self::URL || ($defaults['timezone'] ?? null) !== self::ZONE
            || ($defaults['country_code'] ?? null) !== 'US' || ($defaults['city'] ?? null) !== 'San Antonio'
            || ($defaults['venue_name'] ?? null) !== 'Alamodome') {
            throw new RuntimeException('Alamodome requires its reviewed official calendar and venue.');
        }
    }

    private function issue(string $message): void { if (count($this->issues) < 20) $this->issues[] = $message; }
}
