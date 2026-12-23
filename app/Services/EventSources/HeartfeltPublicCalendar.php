<?php

namespace App\Services\EventSources;

use DateTimeImmutable;
use DateTimeZone;
use DOMDocument;
use DOMXPath;
use RuntimeException;
use Throwable;

/** Reviewed, bounded public calendar from the venue's own website. */
final class HeartfeltPublicCalendar
{
    public const INDEX = 'https://www.heartfeltarena.co.za/events';

    private const HOST = 'www.heartfeltarena.co.za';

    private const MAX_DETAILS = 20;

    private array $issues = [];

    public function __construct(private SourceUrlPolicy $urls) {}

    public function fetch(array $definition, EventSourceFetcher $fetcher): string
    {
        if (($definition['url'] ?? null) !== self::INDEX || ($definition['allowed_hosts'] ?? null) !== [self::HOST]) {
            throw new RuntimeException('The reviewed venue adapter accepts only its official calendar.');
        }
        $deadline = microtime(true) + min(20.0, max(0.1, (float) ($definition['_timeout'] ?? 20)));
        $index = $fetcher->fetch(['url' => self::INDEX, 'format' => 'jsonld', 'allowed_hosts' => [self::HOST],
            '_timeout' => max(0.1, min(8.0, $deadline - microtime(true)))]);
        $links = $this->links($index);
        if ($links === []) {
            if ($this->explicitlyEmpty($index)) {
                // The venue has published an explicit empty state. Keep polling
                // for new announcements without treating this as a broken feed.
                // Coverage metrics require an upcoming approved event, so an
                // empty calendar cannot count toward the source goal.
                return json_encode(['events' => [], '_review_issues' => [
                    'The official venue calendar currently lists no events.',
                ]], JSON_THROW_ON_ERROR);
            }
            throw new RuntimeException('The official venue calendar has no linked announcements.');
        }
        $rows = [];
        $issues = [];
        foreach ($links as $link) {
            if ($deadline - microtime(true) < 1.0) {
                throw new RuntimeException('The official venue calendar detail budget was exhausted.');
            }
            try {
                $body = $fetcher->fetch(['url' => $link, 'format' => 'jsonld', 'allowed_hosts' => [self::HOST],
                    '_timeout' => min(5.0, max(0.1, $deadline - microtime(true)))]);
                $rows[] = $this->detail($body, $link);
            } catch (SourceProviderCooldown $error) {
                throw $error;
            } catch (Throwable) {
                $issues[] = 'An official event detail needs date, time, venue or artwork review.';
            }
        }
        if ($rows === []) {
            throw new RuntimeException('No complete current event was verified from the official venue calendar.');
        }

        return json_encode(['events' => $rows, '_review_issues' => $issues], JSON_THROW_ON_ERROR);
    }

    public function parse(string $body, array $defaults): array
    {
        $this->issues = [];
        if (($defaults['timezone'] ?? null) !== 'Africa/Johannesburg'
            || ($defaults['country_code'] ?? null) !== 'ZA' || ($defaults['city'] ?? null) !== 'Pretoria') {
            throw new RuntimeException('The reviewed calendar requires its verified location and timezone.');
        }
        $document = json_decode($body, true, 16, JSON_THROW_ON_ERROR);
        if (! is_array($document) || ! is_array($document['events'] ?? null) || ! array_is_list($document['events'])
            || count($document['events']) > self::MAX_DETAILS || ! is_array($document['_review_issues'] ?? null)) {
            throw new RuntimeException('Invalid bounded venue calendar projection.');
        }
        $this->issues = array_slice(array_values(array_filter($document['_review_issues'], 'is_string')), 0, self::MAX_DETAILS);

        return $document['events'];
    }

    public function reviewIssues(): array
    {
        return $this->issues;
    }

    public function reviewedExclusions(): int
    {
        return count($this->issues);
    }

    private function links(string $body): array
    {
        $xpath = $this->document($body);
        $links = [];
        foreach ($xpath->query("//div[@data-w-tab='All Events']//div[@role='listitem']//a[@href]") as $anchor) {
            $href = $anchor->getAttribute('href');
            if (! preg_match('~^/events/[a-z0-9][a-z0-9-]{0,180}$~D', $href)) {
                continue;
            }
            $url = $this->urls->validate('https://'.self::HOST.$href, [self::HOST]);
            $links[$url] = true;
            if (count($links) >= self::MAX_DETAILS) {
                break;
            }
        }

        return array_keys($links);
    }

    private function explicitlyEmpty(string $body): bool
    {
        $xpath = $this->document($body);
        foreach ($xpath->query("//div[@data-w-tab='All Events']//div[contains(concat(' ',normalize-space(@class),' '),' w-dyn-empty ')]") as $empty) {
            if (trim($empty->textContent) === 'No items found.') {
                return true;
            }
        }

        return false;
    }

    private function detail(string $body, string $url): array
    {
        $xpath = $this->document($body);
        $title = trim((string) $xpath->query("//h1[contains(concat(' ',normalize-space(@class),' '),' event-title ')]")->item(0)?->textContent);
        $image = $xpath->query("//img[contains(concat(' ',normalize-space(@class),' '),' event-thumbnail ')]")->item(0)?->getAttribute('src');
        $venue = trim((string) $xpath->query("//div[contains(concat(' ',normalize-space(@class),' '),' event-tag-div ')]/p[contains(concat(' ',normalize-space(@class),' '),' event-tag-text ')]")->item(0)?->textContent);
        if ($title === '' || mb_strlen($title) > 191 || ! in_array($venue, ['Main Arena', 'Theatre', 'Supporting Venues'], true)
            || ! is_string($image) || ! EventArtwork::isSpecific($image)) {
            throw new RuntimeException('Official event title, venue or specific artwork is missing.');
        }
        $image = $this->urls->validate($image, ['cdn.prod.website-files.com']);
        $dates = [];
        foreach ($xpath->query("//div[contains(concat(' ',normalize-space(@class),' '),' event-info-div ')]") as $block) {
            $label = trim((string) $xpath->query("./p[contains(concat(' ',normalize-space(@class),' '),' bold ')]", $block)->item(0)?->textContent);
            if (! in_array($label, ['Start Date:', 'End Date:'], true)) {
                continue;
            }
            $parts = [];
            foreach ($xpath->query("./div[contains(concat(' ',normalize-space(@class),' '),' date-div ')]/p", $block) as $part) {
                $parts[] = trim($part->textContent);
            }
            if (count($parts) !== 4 || strtolower($parts[2]) !== 'at') {
                throw new RuntimeException('Official event time is incomplete.');
            }
            $raw = $parts[0].' '.$parts[1].' '.$parts[3];
            $date = DateTimeImmutable::createFromFormat('!j F Y g:i a', $raw, new DateTimeZone('Africa/Johannesburg'));
            if (! $date || $date->format('j F Y g:i a') !== $raw) {
                throw new RuntimeException('Official event time is invalid.');
            }
            $dates[$label] = $date;
        }
        $start = $dates['Start Date:'] ?? null;
        $end = $dates['End Date:'] ?? null;
        if (! $start || ! $end || $end <= $start || $end > $start->modify('+7 days') || $end < new DateTimeImmutable('now', new DateTimeZone('Africa/Johannesburg'))) {
            throw new RuntimeException('Official event timing is incomplete or past.');
        }
        $booking = $xpath->query("//div[contains(concat(' ',normalize-space(@class),' '),' event-ticket-div ')]/a[@href]")->item(0)?->getAttribute('href');
        $booking = is_string($booking) && $booking !== '' ? $this->urls->validate($booking, ['www.howler.co.za']) : null;
        $description = trim((string) $xpath->query("//div[contains(concat(' ',normalize-space(@class),' '),' event-rich-text ')]")->item(0)?->textContent);

        return ['id' => 'heartfelt-'.substr(hash('sha256', $url), 0, 32), 'source_url' => $url,
            'title' => $title, 'start_date' => $start->format(DATE_ATOM), 'end_date' => $end->format(DATE_ATOM),
            'timezone' => 'Africa/Johannesburg', 'country_code' => 'ZA', 'city' => 'Pretoria', 'region' => 'Gauteng',
            'venue_name' => 'Heartfelt Arena', 'description' => mb_substr($description, 0, 1500),
            'artwork_url' => $image, 'external_ticket_url' => $booking];
    }

    private function document(string $body): DOMXPath
    {
        if (strlen($body) > EventSourceFetcher::MAX_BYTES) {
            throw new RuntimeException('Official venue page exceeds the source size limit.');
        }
        $dom = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        try {
            if (! $dom->loadHTML('<?xml encoding="UTF-8">'.$body, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
                throw new RuntimeException('Official venue page is unreadable.');
            }
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }

        return new DOMXPath($dom);
    }
}
