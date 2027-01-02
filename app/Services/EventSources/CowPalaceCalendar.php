<?php

namespace App\Services\EventSources;

use DateTimeImmutable;
use DateTimeZone;
use DOMDocument;
use DOMXPath;
use RuntimeException;
use Throwable;

/** First-party Cow Palace calendar, corroborated by each venue event page. */
final class CowPalaceCalendar
{
    public const URL = 'https://www.cowpalace.com/cow-palace-arena-event-center/upcoming-events/';
    private const ADDRESS = '2600 Geneva Ave, Daly City, CA 94014, United States';
    private array $issues = [];

    public function reviewIssues(): array { return $this->issues; }

    public function fetch(array $source, EventSourceFetcher $fetcher): string
    {
        $this->guard($source['url'] ?? '', $source);
        $deadline = microtime(true) + min(19.0, max(.1, (float) ($source['_timeout'] ?? 20)));
        $index = $fetcher->fetch([...$source, 'format' => 'jsonld', '_timeout' => min(7.0, max(.1, $deadline - microtime(true) - 1))]);
        $cards = $this->cards($index);
        $details = [];
        foreach (array_slice($cards, 0, 8) as $card) {
            if ($deadline - microtime(true) < 1.5) break;
            try {
                $details[$card['url']] = $fetcher->fetch([
                    'url' => $card['url'], 'format' => 'jsonld',
                    'allowed_hosts' => ['www.cowpalace.com'],
                    '_timeout' => min(2.5, max(.1, $deadline - microtime(true) - .2)),
                ]);
            } catch (Throwable $error) {
                if ($error instanceof SourceProviderCooldown || preg_match('/Source returned HTTP (?:429|503)\b/', $error->getMessage())) throw $error;
                $this->issue('A Cow Palace detail page could not be checked.');
            }
        }
        $rows = $this->fromPages($index, $details);
        if ($rows === []) throw new RuntimeException('No complete future Cow Palace show survived review.');

        return json_encode(['events' => $rows, 'review_issues' => $this->issues], JSON_THROW_ON_ERROR);
    }

    public function fromPages(string $index, array $details, ?DateTimeImmutable $reference = null): array
    {
        $this->issues = [];
        $rows = [];
        foreach ($this->cards($index) as $card) {
            $detail = $details[$card['url']] ?? null;
            $row = is_string($detail) ? $this->show($card, $detail, $reference) : null;
            if ($row === null) {
                $this->issue('An incomplete or uncorroborated Cow Palace show was held.');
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
            || ! array_is_list($payload['events']) || count($payload['events']) < 1 || count($payload['events']) > 8
            || ! is_array($payload['review_issues'] ?? null)) {
            throw new RuntimeException('Cow Palace projection changed.');
        }
        $this->issues = array_slice(array_values(array_filter($payload['review_issues'], 'is_string')), 0, 20);
        $seen = [];
        foreach ($payload['events'] as $row) {
            $url = $row['source_url'] ?? null;
            $image = $row['artwork_url'] ?? null;
            $start = is_string($row['start_date'] ?? null) ? DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:sP', $row['start_date']) : false;
            $local = $start ? $start->setTimezone(new DateTimeZone('America/Los_Angeles')) : null;
            if (! is_string($url) || ! $this->eventUrl($url)
                || ! is_string($image) || ! $this->image($image)
                || ! is_string($row['title'] ?? null) || trim($row['title']) === '' || mb_strlen($row['title']) > 191
                || ($row['id'] ?? null) !== 'cow-palace-'.substr(hash('sha256', $url), 0, 32)
                || isset($seen[$row['id']]) || ($row['venue_name'] ?? null) !== 'Cow Palace'
                || ($row['venue_address'] ?? null) !== self::ADDRESS || ($row['city'] ?? null) !== 'Daly City'
                || ($row['region'] ?? null) !== 'California' || ($row['country_code'] ?? null) !== 'US'
                || ($row['timezone'] ?? null) !== 'America/Los_Angeles'
                || ! $local || $local->format(DATE_ATOM) !== $row['start_date']
                || ($row['end_date'] ?? null) !== $local->format('Y-m-d')
                || ($row['end_time_to_be_confirmed'] ?? null) !== true
                || ($row['external_ticket_url'] ?? null) !== $url) {
                throw new RuntimeException('A Cow Palace projection lost its reviewed identity, clock, artwork or link.');
            }
            $seen[$row['id']] = true;
        }

        return $payload['events'];
    }

    private function cards(string $html): array
    {
        if (! $this->hasAddress($html)) throw new RuntimeException('Official Cow Palace address disappeared from its calendar.');
        $cards = [];
        foreach ($this->events($html) as $event) {
            $url = $event['url'] ?? null;
            $title = trim((string) ($event['name'] ?? ''));
            $image = $event['image'] ?? null;
            $start = $event['startDate'] ?? null;
            if (! is_string($url) || ! $this->eventUrl($url) || ! is_string($image) || ! $this->image($image)
                || $title === '' || mb_strlen($title) > 191 || ! is_string($start)
                || ! preg_match('/^20\d\d-\d\d-\d\dT\d\d:\d\d:\d\d[+-]\d\d:\d\d$/D', $start)
                || ($event['eventStatus'] ?? null) !== 'https://schema.org/EventScheduled'
                || preg_match('/cancel|postpon|resched/i', $title)) {
                $this->issue('A changed-status or incomplete Cow Palace calendar item was held.');
                continue;
            }
            $cards[$url] = ['url' => $url, 'title' => $title, 'image' => $image, 'start' => $start];
        }

        return array_values($cards);
    }

    private function show(array $card, string $html, ?DateTimeImmutable $reference): ?array
    {
        if (! $this->hasAddress($html) || ! str_contains($html, 'tribe_events_cat-venue-event')) return null;
        $xp = $this->xpath($html);
        $image = trim((string) $xp->evaluate('string(//meta[@property="og:image"]/@content)'));
        if ($image !== $card['image']) return null;
        $matching = array_values(array_filter($this->events($html), static fn ($event) =>
            ($event['url'] ?? null) === $card['url'] && ($event['name'] ?? null) === $card['title']
            && ($event['startDate'] ?? null) === $card['start']
            && ($event['eventStatus'] ?? null) === 'https://schema.org/EventScheduled'));
        if (count($matching) !== 1) return null;
        try { $start = new DateTimeImmutable($card['start']); } catch (Throwable) { return null; }
        $local = $start->setTimezone(new DateTimeZone('America/Los_Angeles'));
        if ($local->format(DATE_ATOM) !== $card['start']
            || $start <= ($reference ?? new DateTimeImmutable('now'))
            || ($matching[0]['endDate'] ?? null) !== $card['start']) return null;
        $visibleDate = trim((string) $xp->evaluate('string(//abbr[contains(@class,"tribe-events-start-date")]/@title)'));
        if ($visibleDate !== $local->format('Y-m-d')) return null;

        return [
            'id' => 'cow-palace-'.substr(hash('sha256', $card['url']), 0, 32),
            'source_url' => $card['url'], 'title' => $card['title'],
            'summary' => 'At Cow Palace in Daly City, California.',
            'start_date' => $start->format(DATE_ATOM), 'end_date' => $local->format('Y-m-d'),
            'end_time_to_be_confirmed' => true, 'timezone' => 'America/Los_Angeles',
            'location_type' => 'venue', 'venue_name' => 'Cow Palace',
            'venue_address' => self::ADDRESS, 'city' => 'Daly City', 'region' => 'California', 'country_code' => 'US',
            'event_status' => 'scheduled', 'artwork_url' => $image,
            'external_ticket_url' => $card['url'],
        ];
    }

    private function events(string $html): array
    {
        $xp = $this->xpath($html);
        $events = [];
        foreach ($xp->query('//script[@type="application/ld+json"]') as $script) {
            $data = json_decode($script->textContent, true);
            if (! is_array($data)) continue;
            $nodes = array_is_list($data) ? $data : ($data['@graph'] ?? [$data]);
            foreach ($nodes as $node) {
                if (is_array($node) && ($node['@type'] ?? null) === 'Event') $events[] = $node;
            }
        }
        return $events;
    }

    private function xpath(string $html): DOMXPath
    {
        $dom = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        try { $dom->loadHTML($html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING); }
        finally { libxml_clear_errors(); libxml_use_internal_errors($previous); }
        return new DOMXPath($dom);
    }

    private function hasAddress(string $html): bool
    {
        $text = preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($html)));
        return (bool) preg_match('/2600 Geneva Ave(?:nue)?[,. ]+Daly City[,. ]+CA 94014/i', $text);
    }

    private function eventUrl(string $url): bool
    {
        return (bool) preg_match('~^https://www\.cowpalace\.com/event/[a-z0-9-]+/$~D', $url);
    }

    private function image(string $url): bool
    {
        return (bool) preg_match('~^https://www\.cowpalace\.com/wp-content/uploads/20\d\d/\d\d/[^?#]+\.(?:jpe?g|png|webp)$~iD', $url)
            && EventArtwork::isSpecific($url);
    }

    private function guard(string $url, array $defaults): void
    {
        if ($url !== self::URL || ($defaults['timezone'] ?? $defaults['default_timezone'] ?? null) !== 'America/Los_Angeles'
            || ($defaults['country_code'] ?? $defaults['default_country_code'] ?? null) !== 'US'
            || ($defaults['city'] ?? $defaults['default_city'] ?? null) !== 'Daly City'
            || ($defaults['venue_name'] ?? $defaults['default_venue_name'] ?? null) !== 'Cow Palace') {
            throw new RuntimeException('Cow Palace requires its reviewed official calendar and venue.');
        }
    }

    private function issue(string $message): void { if (count($this->issues) < 20) $this->issues[] = $message; }
}
