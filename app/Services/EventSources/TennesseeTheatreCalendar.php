<?php

namespace App\Services\EventSources;

use DateTimeImmutable;
use DateTimeZone;
use DOMDocument;
use DOMElement;
use DOMXPath;
use RuntimeException;
use Throwable;

/** Exact first-party Tennessee Theatre cards corroborated by their own show pages. */
final class TennesseeTheatreCalendar
{
    public const URL = 'https://www.tennesseetheatre.com/events/';
    private const ADDRESS = '604 South Gay Street, Knoxville, TN 37902, United States';
    private const MAX_DETAILS = 12;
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
        $index = $fetcher->fetch([...$source, 'format' => 'jsonld', '_timeout' => min(7.0, max(.1, $deadline - microtime(true) - 1))]);
        $cards = $this->cards($index);
        $details = [];
        foreach (array_slice($cards, 0, self::MAX_DETAILS) as $card) {
            if ($deadline - microtime(true) < 1.5) break;
            try {
                $details[$card['url']] = $fetcher->fetch([
                    'url' => $card['url'], 'format' => 'jsonld',
                    'allowed_hosts' => ['www.tennesseetheatre.com'],
                    '_timeout' => min(2.5, max(.1, $deadline - microtime(true) - .2)),
                ]);
            } catch (Throwable $error) {
                if ($error instanceof SourceProviderCooldown || preg_match('/Source returned HTTP (?:429|503)\b/', $error->getMessage())) throw $error;
                $this->issue('A Tennessee Theatre detail page could not be checked.');
            }
        }
        $rows = $this->fromPages($index, $details);
        if ($rows === []) throw new RuntimeException('No complete future Tennessee Theatre show survived review.');

        return json_encode(['events' => $rows, 'review_issues' => $this->issues], JSON_THROW_ON_ERROR);
    }

    /** Pure page join for fixture tests. */
    public function fromPages(string $index, array $details, ?DateTimeImmutable $reference = null): array
    {
        $this->issues = [];
        $rows = [];
        foreach ($this->cards($index) as $card) {
            $detail = $details[$card['url']] ?? null;
            $row = is_string($detail) ? $this->show($card, $detail, $reference) : null;
            if ($row === null) {
                $this->issue('An undated, ambiguous, incomplete or uncorroborated Tennessee Theatre show was held.');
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
            || ! array_is_list($payload['events']) || count($payload['events']) < 1 || count($payload['events']) > 12
            || ! is_array($payload['review_issues'] ?? null)) {
            throw new RuntimeException('Tennessee Theatre projection changed.');
        }
        $this->issues = array_slice(array_values(array_filter($payload['review_issues'], 'is_string')), 0, 20);
        $seen = [];
        foreach ($payload['events'] as $row) {
            $url = $row['source_url'] ?? null;
            $image = $row['artwork_url'] ?? null;
            $start = is_string($row['start_date'] ?? null) ? DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:sP', $row['start_date']) : false;
            $local = $start ? $start->setTimezone(new DateTimeZone('America/New_York')) : null;
            if (! is_string($url) || ! preg_match('~^https://www\.tennesseetheatre\.com/events/detail/[a-z0-9_-]+$~D', $url)
                || ! is_string($image) || ! $this->image($image)
                || ! is_string($row['title'] ?? null) || trim($row['title']) === '' || mb_strlen($row['title']) > 191
                || ($row['id'] ?? null) !== 'tennessee-theatre-'.substr(hash('sha256', $url), 0, 32)
                || isset($seen[$row['id']]) || ($row['venue_name'] ?? null) !== 'Tennessee Theatre'
                || ($row['venue_address'] ?? null) !== self::ADDRESS || ($row['city'] ?? null) !== 'Knoxville'
                || ($row['region'] ?? null) !== 'Tennessee' || ($row['country_code'] ?? null) !== 'US'
                || ($row['timezone'] ?? null) !== 'America/New_York'
                || ! $local || $local->format(DATE_ATOM) !== $row['start_date']
                || ($row['end_date'] ?? null) !== $local->format('Y-m-d')
                || ($row['end_time_to_be_confirmed'] ?? null) !== true
                || ! in_array($row['external_ticket_url'] ?? null, [null, $url], true)) {
                throw new RuntimeException('A Tennessee Theatre projection lost its reviewed identity, clock, artwork or link.');
            }
            $seen[$row['id']] = true;
        }

        return $payload['events'];
    }

    private function cards(string $html): array
    {
        if (! $this->hasAddress($html)) throw new RuntimeException('Official Tennessee Theatre address disappeared from its calendar.');
        $xp = $this->xpath($html);
        $cards = [];
        foreach ($xp->query("//*[contains(concat(' ', normalize-space(@class), ' '), ' eventItem ') and contains(concat(' ', normalize-space(@class), ' '), ' entry ')]") as $node) {
            if (! $node instanceof DOMElement) continue;
            $url = trim((string) $xp->evaluate('string(.//h3[contains(@class,"title")]/a/@href)', $node));
            $title = trim((string) $xp->evaluate('string(.//h3[contains(@class,"title")]/a)', $node));
            $date = $xp->query('.//*[contains(@class,"date")]//*[contains(@class,"m-date__singleDate")]', $node);
            if (! preg_match('~^https://www\.tennesseetheatre\.com/events/detail/[a-z0-9_-]+$~D', $url)
                || $title === '' || count($date) !== 1 || preg_match('/cancel|postpon|resched/i', $title)) {
                $this->issue('A Tennessee Theatre range or changed-status calendar card was held.');
                continue;
            }
            $month = trim((string) $xp->evaluate('string(.//*[contains(@class,"m-date__month")])', $date->item(0)));
            $day = trim((string) $xp->evaluate('string(.//*[contains(@class,"m-date__day")])', $date->item(0)));
            $year = trim((string) $xp->evaluate('string(.//*[contains(@class,"m-date__year")])', $date->item(0)));
            if (! preg_match('/^[A-Z][a-z]{2}$/D', $month) || ! preg_match('/^\d{1,2}$/D', $day)
                || ! preg_match('/^,\s*20\d{2}$/D', $year)) continue;
            $yearNumber = ltrim($year, ', ');
            $dateValue = DateTimeImmutable::createFromFormat('!M j Y', "$month $day $yearNumber", new DateTimeZone('America/New_York'));
            if (! $dateValue || $dateValue->format('M j Y') !== "$month ".(int) $day.' '.$yearNumber) continue;
            $cards[$url] = ['url' => $url, 'title' => $title, 'date' => $dateValue->format('Y-m-d')];
        }

        return array_values($cards);
    }

    private function show(array $card, string $html, ?DateTimeImmutable $reference): ?array
    {
        if (! $this->hasAddress($html)) return null;
        $xp = $this->xpath($html);
        $title = trim((string) $xp->evaluate('string(//h1[contains(@class,"title")])'));
        $dateNode = $xp->query('//*[contains(@class,"sidebar_event_date")]//*[contains(@class,"m-date__singleDate")]');
        $time = trim((string) $xp->evaluate('string(//*[contains(@class,"sidebar_event_starts")]/span)'));
        $showings = $xp->query('//*[contains(@class,"event_showings")]//li[contains(@class,"listItem")]');
        $image = trim((string) $xp->evaluate('string(//meta[@property="og:image"]/@content)'));
        if ($title !== $card['title'] || count($dateNode) !== 1 || count($showings) !== 1
            || ! preg_match('/^(1[0-2]|[1-9]):[0-5]\d\s*[AP]M$/D', $time) || ! $this->image($image)
            || preg_match('/cancel|postpon|resched/i', $title)) return null;
        $date = $dateNode->item(0);
        $month = trim((string) $xp->evaluate('string(.//*[contains(@class,"m-date__month")])', $date));
        $day = trim((string) $xp->evaluate('string(.//*[contains(@class,"m-date__day")])', $date));
        $year = trim((string) $xp->evaluate('string(.//*[contains(@class,"m-date__year")])', $date));
        $showMonth = trim((string) $xp->evaluate('string(.//*[contains(@class,"m-date__month")])', $showings->item(0)));
        $showDay = trim((string) $xp->evaluate('string(.//*[contains(@class,"m-date__day")])', $showings->item(0)));
        $showTime = trim((string) $xp->evaluate('string(.//*[contains(@class,"time")])', $showings->item(0)));
        if (! preg_match('/^,\s*20\d{2}$/D', $year) || $showMonth !== $month || $showDay !== $day || $showTime !== $time
            || "$month ".(int) $day.' '.ltrim($year, ', ') !== (new DateTimeImmutable($card['date']))->format('M j Y')) return null;
        $start = DateTimeImmutable::createFromFormat('!Y-m-d g:i A', $card['date'].' '.preg_replace('/\s+/', ' ', $time), new DateTimeZone('America/New_York'));
        if (! $start || $start <= ($reference ?? new DateTimeImmutable('now', new DateTimeZone('America/New_York')))) return null;
        $ticket = trim((string) $xp->evaluate('string(//*[contains(@class,"event_showings")]//a[contains(@class,"tickets")]/@href)'));
        if ($ticket !== '' && ! preg_match('~^https://www\.ticketmaster\.com/[a-z0-9-]+/event/[A-Z0-9]+$~D', $ticket)) return null;
        $showingTicket = trim((string) $xp->evaluate('string(//*[contains(@class,"buttonWrapper")]//a[contains(@class,"tickets")]/@href)'));
        if ($showingTicket !== '' && $showingTicket !== $ticket) return null;

        return [
            'id' => 'tennessee-theatre-'.substr(hash('sha256', $card['url']), 0, 32),
            'source_url' => $card['url'], 'title' => $title,
            'summary' => 'At Tennessee Theatre in Knoxville, Tennessee.',
            'start_date' => $start->format(DATE_ATOM), 'end_date' => $start->format('Y-m-d'),
            'end_time_to_be_confirmed' => true, 'timezone' => 'America/New_York',
            'location_type' => 'venue', 'venue_name' => 'Tennessee Theatre',
            'venue_address' => self::ADDRESS, 'city' => 'Knoxville', 'region' => 'Tennessee', 'country_code' => 'US',
            'event_status' => 'scheduled', 'artwork_url' => $image,
            // Link to the first-party page, which contains the reviewed booking action.
            'external_ticket_url' => $ticket === '' ? null : $card['url'],
        ];
    }

    private function image(string $url): bool
    {
        return (bool) preg_match('~^https://(?:www\.tennesseetheatre\.com/assets/img/|s1\.ticketm\.net/dam/a/)[^?#]+\.(?:jpe?g|png|webp)$~iD', $url)
            && EventArtwork::isSpecific($url);
    }

    private function hasAddress(string $html): bool
    {
        return (bool) preg_match('~Tennessee Theatre</h3>\s*<p>604 South Gay Street<br\s*/?>\s*Knoxville, TN 37902~i', $html);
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
        if ($url !== self::URL || ($defaults['timezone'] ?? null) !== 'America/New_York'
            || ($defaults['country_code'] ?? null) !== 'US' || ($defaults['city'] ?? null) !== 'Knoxville'
            || ($defaults['venue_name'] ?? null) !== 'Tennessee Theatre') {
            throw new RuntimeException('Tennessee Theatre requires its reviewed official calendar and venue.');
        }
    }

    private function issue(string $message): void { if (count($this->issues) < 20) $this->issues[] = $message; }
}
