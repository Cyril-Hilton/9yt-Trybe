<?php

namespace App\Services\EventSources;

use DateTimeImmutable;
use DOMDocument;
use DOMXPath;
use Illuminate\Support\Facades\Cache;
use InvalidArgumentException;
use RuntimeException;

/** Public index cards and their exact linked calendars; no customer API, JS execution, or inferred recurrence. */
final class EgoticketsPublicCalendar
{
    public const MAX_PAGES = 100;

    private const MULTI_MONTH_REVIEW = 'A multi-month listing does not establish individual event dates; exact occurrences require review.';

    private array $reviewIssues = [];

    private array $nextPageUrls = [];

    private int $reviewedExclusions = 0;

    public function reviewedExclusions(): int
    {
        return $this->reviewedExclusions;
    }

    public function reviewIssues(): array
    {
        return $this->reviewIssues;
    }

    public function nextPageUrls(): array
    {
        return $this->nextPageUrls;
    }

    public function canonicalIndex(string $url): string
    {
        $parts = parse_url($url);
        if (! is_array($parts) || ($parts['scheme'] ?? '') !== 'https' || ($parts['host'] ?? '') !== 'egotickets.com'
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment']) || isset($parts['port'])) {
            throw new InvalidArgumentException('The eGotickets adapter accepts only its fixed public Accra calendar.');
        }
        // The publisher's ENZO space is an explicit venue calendar. Keep its
        // fixed root separate from the city-wide cursor and reject all query
        // parameters so the source cannot drift to an unreviewed space.
        if (($parts['path'] ?? '') === '/enzoaccra' && ! isset($parts['query'])) {
            return 'https://egotickets.com/enzoaccra';
        }
        if (($parts['path'] ?? '') !== '/events') {
            throw new InvalidArgumentException('The public calendar path is outside the reviewed Accra scope.');
        }
        parse_str($parts['query'] ?? '', $query);
        if (array_diff(array_keys($query), ['city', 'country', 'startdate', 'last_day', 'page']) || ($query['city'] ?? null) !== 'accra'
            || ($query['country'] ?? null) !== 'gh' || (isset($query['startdate']) && $query['startdate'] !== 'this-month')) {
            throw new InvalidArgumentException('The public calendar query is outside the reviewed Accra scope.');
        }
        $canonical = ['city' => 'accra', 'country' => 'gh'];
        if (isset($query['startdate'])) {
            $canonical['startdate'] = $query['startdate'];
        }
        if (isset($query['last_day'])) {
            $date = is_string($query['last_day']) ? DateTimeImmutable::createFromFormat('!Y-m-d', $query['last_day']) : false;
            if (! $date || $date->format('Y-m-d') !== $query['last_day']) {
                throw new InvalidArgumentException('The calendar cursor date is invalid.');
            }
            $canonical['last_day'] = $query['last_day'];
        }
        if (isset($query['page'])) {
            if (! is_string($query['page']) || ! ctype_digit($query['page']) || (int) $query['page'] < 2 || (int) $query['page'] > self::MAX_PAGES) {
                throw new InvalidArgumentException('The public calendar exceeds its bounded page limit.');
            }
            $canonical['page'] = (string) (int) $query['page'];
        }

        return 'https://egotickets.com/events?'.http_build_query($canonical);
    }

    public function fetch(array $definition, EventSourceFetcher $fetcher): string
    {
        $url = $this->canonicalIndex($definition['url']);
        $deadline = microtime(true) + min(20.0, max(0.1, (float) ($definition['_timeout'] ?? 20)));
        // A source-level retry can wait six hours, or a publisher's 429 can
        // request a full day. Keep the exact page/detail cursor across UTC
        // midnight and those bounded backoffs so one unavailable detail does
        // not force the same earlier announcements to be fetched repeatedly.
        $key = 'events:ego:public-page:v2:'.hash('sha256', $url);
        $dryRun = (bool) ($definition['_dry_run'] ?? false);
        $save = function (array $state) use ($key, $dryRun): void {
            if (! $dryRun) {
                Cache::put($key, $state, now()->addDays(2));
            }
        };
        $state = $dryRun ? null : Cache::get($key);
        if (! is_array($state) || ($state['version'] ?? null) !== 2 || ! is_array($state['candidates'] ?? null)
            || count($state['candidates']) > 20 || ! is_int($state['offset'] ?? null) || $state['offset'] < 0 || $state['offset'] > count($state['candidates'])) {
            $body = $fetcher->fetch(['url' => $url, 'format' => 'jsonld', 'allowed_hosts' => ['egotickets.com'], '_timeout' => max(0.1, $deadline - microtime(true))]);
            $state = $this->index($body, $url) + ['version' => 2, 'offset' => 0, 'rows' => [], 'failures' => []];
            $save($state);
        }
        if (($state['retry_at'] ?? 0) > now('UTC')->timestamp) {
            throw new SourcePagePending(true);
        }
        while ($state['offset'] < count($state['candidates'])) {
            if (microtime(true) >= $deadline - 0.3) {
                throw new SourcePagePending;
            }
            $candidate = $state['candidates'][$state['offset']];
            try {
                $ics = $fetcher->fetch(['url' => $candidate['source_url'], 'format' => 'ics', 'allowed_hosts' => ['egotickets.com'], '_timeout' => min(5.0, max(0.1, $deadline - microtime(true)))]);
                $candidate = $this->withCalendar($candidate, $ics);
                $finish = strlen($candidate['end_date']) === 10 ? $candidate['end_date'].'T23:59:59+00:00' : $candidate['end_date'];
                if (new DateTimeImmutable($finish) >= now('UTC') || $candidate['event_status'] === 'cancelled') {
                    $state['rows'][] = $candidate;
                }
            } catch (\Throwable $error) {
                if ($error instanceof SourceProviderCooldown || preg_match('/Source returned HTTP (?:429|503)\b/', $error->getMessage())) {
                    $state['retry_at'] = $error instanceof SourceProviderCooldown ? $error->retryAt : now('UTC')->addMinute()->timestamp;
                    $save($state);
                    throw new SourcePagePending(true);
                }
                if ($error instanceof InvalidArgumentException || ($error instanceof RuntimeException && ! $error instanceof SourceProviderCooldown && ! $error instanceof SourceRedirect
                    && (str_starts_with($error->getMessage(), 'ICS ') || $error->getMessage() === self::MULTI_MONTH_REVIEW))) {
                    $state['issues'][] = 'An eGotickets announcement was excluded because its public date, identity or location evidence conflicts.';
                } else {
                    $attempts = ($state['failures'][$state['offset']] ?? 0) + 1;
                    $state['failures'][$state['offset']] = $attempts;
                    $save($state);
                    if ($attempts < 3) {
                        throw new SourcePagePending(true);
                    }
                    $state['issues'][] = 'A public calendar detail remained unavailable after three bounded passes and needs review.';
                }
            }
            $state['offset']++;
            $save($state);
        }
        if (! $dryRun) {
            Cache::forget($key);
        }

        return json_encode(['events' => $state['rows'], '_next_pages' => $state['next_pages'], '_reviewed_exclusions' => count($state['issues']),
            '_review_issues' => array_slice(array_unique($state['issues']), 0, 20)], JSON_THROW_ON_ERROR);
    }

    public function parse(string $body, array $defaults): array
    {
        $this->reviewIssues = $this->nextPageUrls = [];
        $this->reviewedExclusions = 0;
        if (($defaults['timezone'] ?? '') !== 'Africa/Accra' || ($defaults['country_code'] ?? '') !== 'GH' || ($defaults['city'] ?? '') !== 'Accra') {
            throw new RuntimeException('The reviewed public calendar requires Accra, Ghana and its explicit timezone.');
        }
        $data = json_decode($body, true, 32, JSON_THROW_ON_ERROR);
        if (! is_array($data) || ! is_array($data['events'] ?? null) || ! array_is_list($data['events']) || count($data['events']) > 20
            || ! is_array($data['_next_pages'] ?? null) || count($data['_next_pages']) > 1 || ! is_array($data['_review_issues'] ?? null) || count($data['_review_issues']) > 20) {
            throw new RuntimeException('Invalid bounded public calendar projection.');
        }
        foreach ($data['_next_pages'] as $url) {
            $this->nextPageUrls[] = $this->canonicalIndex($url);
        }
        foreach ($data['_review_issues'] as $issue) {
            if (is_string($issue)) {
                $this->reviewIssues[] = mb_substr($issue, 0, 300);
            }
        }
        $count = $data['_reviewed_exclusions'] ?? count($this->reviewIssues);
        if (! is_int($count) || $count < count($this->reviewIssues) || $count > 200) {
            throw new RuntimeException('Invalid reviewed public exclusion count.');
        }
        $this->reviewedExclusions = $count;
        foreach ($data['events'] as $row) {
            if (! is_array($row) || ! preg_match('/^egotickets\.com-[1-9][0-9]{0,17}$/D', $row['id'] ?? '') || ($row['city'] ?? '') !== 'Accra' || ($row['country_code'] ?? '') !== 'GH') {
                throw new RuntimeException('The public calendar projection has an invalid stable identity or location.');
            }
        }

        return $data['events'];
    }

    /** Extract only actual structured events, their own card artwork, and one explicitly linked next page. */
    public function index(string $body, string $url): array
    {
        $url = $this->canonicalIndex($url);
        if (strlen($body) > EventSourceFetcher::MAX_BYTES) {
            throw new RuntimeException('Public index exceeds the size limit.');
        }
        $previous = libxml_use_internal_errors(true);
        try {
            $dom = new DOMDocument;
            if (! $dom->loadHTML('<?xml encoding="UTF-8">'.$body, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
                throw new RuntimeException('The public calendar index is unreadable.');
            }
            $xpath = new DOMXPath($dom);
            $images = [];
            $series = [];
            foreach ($xpath->query('//a[starts-with(@href,"/events/")]') as $anchor) {
                $path = $anchor->getAttribute('href');
                if (! preg_match('~^/events/[a-z0-9][a-z0-9-]{0,180}$~D', $path)) {
                    continue;
                }
                $image = $xpath->query('.//img[@src]', $anchor)->item(0)?->getAttribute('src');
                if (is_string($image) && parse_url($image, PHP_URL_HOST) === 'egotickets-core-cdn.s3.eu-north-1.amazonaws.com' && EventArtwork::isSpecific($image)) {
                    $images['https://egotickets.com'.$path] ??= $image;
                }
                $repeat = $xpath->query('.//*[@data-card-repeat]', $anchor)->item(0)?->textContent;
                if (is_string($repeat) && preg_match('/\b(?:weekly|monthly|daily)\b/i', $repeat)) {
                    $series['https://egotickets.com'.$path] = true;
                }
            }
            $events = [];
            $enzo = $url === 'https://egotickets.com/enzoaccra';
            if ($enzo && (! preg_match('/<h1[^>]*>\s*ENZO\s*<\/h1>/iu', $body) || ! str_contains($body, '@enzoaccra'))) {
                throw new RuntimeException('The ENZO venue identity is missing from its public calendar.');
            }
            foreach ($xpath->query('//script[@type="application/ld+json"]') as $script) {
                $document = json_decode($script->textContent, true, 32, JSON_THROW_ON_ERROR);
                if ($enzo && is_array($document) && array_is_list($document)) {
                    foreach ($document as $event) {
                        if (is_array($event) && ($event['@type'] ?? null) === 'Event') {
                            $events[] = $event;
                        }
                    }
                    continue;
                }
                if (($document['@type'] ?? null) !== 'ItemList') {
                    continue;
                }
                foreach ($document['itemListElement'] ?? [] as $entry) {
                    $event = $entry['item'] ?? null;
                    if (is_array($event) && ($event['@type'] ?? null) === 'Event') {
                        $events[] = $event;
                    }
                }
            }
            if (count($events) > 20) {
                throw new RuntimeException('The public index exceeds its bounded twenty-card page.');
            }
            if ($events === [] && ! str_contains($body, 'No events') && ! str_contains($body, 'Nothing found')) {
                throw new RuntimeException('No structured public event cards were found.');
            }
            $candidates = [];
            $seen = [];
            $issues = [];
            foreach ($events as $event) {
                $link = $event['url'] ?? null;
                if (! is_string($link) || ! preg_match('~^https://egotickets\.com/events/[a-z0-9][a-z0-9-]{0,180}$~D', $link) || isset($seen[$link])) {
                    continue;
                }
                $seen[$link] = true;
                $address = $event['location']['address'] ?? [];
                if (! is_array($address) || ! is_string($address['addressLocality'] ?? null) || ! is_string($address['addressCountry'] ?? null)
                    || strcasecmp($address['addressLocality'], 'Accra') !== 0 || ! in_array(strtoupper($address['addressCountry']), ['GH', 'GHANA'], true)) {
                    $issues[] = 'A public event was excluded because it does not explicitly identify Accra, Ghana.';

                    continue;
                }
                $title = $event['name'] ?? '';
                $venue = $event['location']['name'] ?? '';
                if (! is_string($title) || ! is_string($venue) || preg_match('/\b(?:test event|demo event|probe fund|call for vendors|vendors? space tickets|adventures of life calendar)\b/iu', $title)) {
                    $issues[] = 'A test, vendor-call or malformed event listing was excluded.';

                    continue;
                }
                if (preg_match('/\b(?:Tema|Kumasi|Aburi|Koforidua|Tamale|Takoradi|Cape Coast|Sunyani|Prampram|Ada Foah|Akosombo)\b/iu', $venue)) {
                    $issues[] = 'A stated venue conflicts with the index city and needs location review.';

                    continue;
                }
                if ($enzo && ! preg_match('/^Enzo(?: Accra)?$/iuD', trim($venue))) {
                    $issues[] = 'An event on the ENZO calendar does not name the verified venue.';

                    continue;
                }
                if (! isset($images[$link])) {
                    $issues[] = 'A public event has no specific same-card flyer on the reviewed publisher CDN.';

                    continue;
                }
                $candidates[] = ['id' => $link, 'source_url' => $link, 'title' => $title, 'start_date' => $event['startDate'] ?? null, 'timezone' => 'Africa/Accra', 'location_type' => preg_match('/^(?:TBA|to be announced)$/iD', trim($venue)) ? 'tba' : 'venue', 'venue_name' => $venue, 'country_code' => 'GH', 'city' => 'Accra', 'region' => 'Greater Accra', 'external_ticket_url' => $link, 'artwork_url' => $images[$link], '_announced_series' => $series[$link] ?? false];
            }
            parse_str(parse_url($url, PHP_URL_QUERY), $query);
            $page = (int) ($query['page'] ?? 1);
            $next = [];
            foreach ($xpath->query('//a[@href] | //link[@rel="next"][@href]') as $anchor) {
                try {
                    $href = $anchor->getAttribute('href');
                    $candidate = $this->canonicalIndex(str_starts_with($href, '/') ? 'https://egotickets.com'.$href : $href);
                } catch (InvalidArgumentException) {
                    continue;
                }
                parse_str(parse_url($candidate, PHP_URL_QUERY), $params);
                if ((int) ($params['page'] ?? 1) === $page + 1 && ($params['startdate'] ?? null) === ($query['startdate'] ?? null)) {
                    $next[] = $candidate;
                    break;
                }
            }

            return ['candidates' => $candidates, 'next_pages' => $next, 'issues' => $issues];
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    public function withCalendar(array $candidate, string $body): array
    {
        $parser = app(EventFeedParser::class);
        try {
            $rows = $parser->parse($body, 'ics', $candidate['source_url'], ['timezone' => 'Africa/Accra', 'country_code' => 'GH', 'city' => 'Accra']);
        } catch (\Throwable) {
            throw new RuntimeException('ICS announcement could not be validated.');
        }
        if (count($rows) !== 1 || ! preg_match('/^egotickets\.com-[1-9][0-9]{0,17}$/D', $rows[0]['id'] ?? '')) {
            throw new RuntimeException('ICS identity is missing or conflicts.');
        }
        $row = $rows[0];
        $name = fn ($value) => preg_replace('/[^\pL\pN]+/u', '', mb_strtolower(html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8')));
        if ($name($row['title']) !== $name($candidate['title'])) {
            throw new RuntimeException('ICS title conflicts with the same-card announcement.');
        }
        try {
            $same = (new DateTimeImmutable($row['start_date']))->getTimestamp() === (new DateTimeImmutable($candidate['start_date']))->getTimestamp();
        } catch (\Throwable) {
            $same = false;
        }
        if (! $same) {
            throw new RuntimeException('ICS announced start conflicts with the public index.');
        }
        $finish = strlen($row['end_date']) === 10 ? $row['end_date'].'T23:59:59+00:00' : $row['end_date'];
        if ((new DateTimeImmutable($finish))->getTimestamp() - (new DateTimeImmutable($row['start_date']))->getTimestamp() > 31 * 86400) {
            throw new RuntimeException(self::MULTI_MONTH_REVIEW);
        }
        if (($candidate['_announced_series'] ?? false) && (new DateTimeImmutable($finish))->getTimestamp() - (new DateTimeImmutable($row['start_date']))->getTimestamp() > 172800) {
            throw new RuntimeException('ICS recurring series has no single exact occurrence; no nights were generated from a badge.');
        }
        unset($candidate['_announced_series']);
        foreach (['id', 'start_date', 'end_date', 'end_time_to_be_confirmed', 'event_status'] as $field) {
            $candidate[$field] = $row[$field];
        }
        $candidate['time_to_be_confirmed'] = false;

        return $candidate;
    }
}
