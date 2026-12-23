<?php

namespace App\Services\EventSources;

use DateTimeImmutable;
use DateTimeZone;
use DOMDocument;
use DOMElement;
use DOMXPath;
use RuntimeException;
use Throwable;

/** Public Spektrix performances linked by a reviewed venue's own programme. */
final class VerifiedSpektrixVenueCalendar
{
    private const PROFILES = [
        'beaconartscentre' => [
            'host' => 'www.beaconartscentre.co.uk', 'url' => 'https://www.beaconartscentre.co.uk/whats-on/',
            'client' => 'beaconartscentre', 'venue_id' => '201AGBHDRLQHNHPHKKMPKLGPMDRDTDMVL',
            'venue_name' => 'Beacon Arts Centre', 'venue_address' => 'Custom House Quay, Greenock, PA15 1HJ',
            'city' => 'Greenock', 'region' => 'Scotland', 'country_code' => 'GB', 'timezone' => 'Europe/London',
        ],
        'citizenstheatre' => [
            'host' => 'citz.co.uk', 'url' => 'https://citz.co.uk/whats-on/',
            'client' => 'citizenstheatre', 'venue_id' => '1001ADGKSHLJDTDBJQTBMGLLJRLBJCMNN',
            'venue_name' => 'Citizens Theatre', 'venue_address' => '119 Gorbals Street, G5 9DS',
            'city' => 'Glasgow', 'region' => 'Scotland', 'country_code' => 'GB', 'timezone' => 'Europe/London',
        ],
    ];

    private array $issues = [];
    private int $excluded = 0;
    private array $nextPages = [];

    public function reviewIssues(): array { return $this->issues; }
    public function reviewedExclusions(): int { return $this->excluded; }
    public function nextPageUrls(): array { return $this->nextPages; }

    public function fetch(array $definition, EventSourceFetcher $fetcher): string
    {
        $profile = $this->profile($definition['spektrix_client'] ?? null);
        $pageUrl = (string) ($definition['url'] ?? '');
        $this->guard($profile, $definition, $pageUrl, true);
        $batchIndex = $this->batchIndex($profile, $pageUrl);
        $deadline = microtime(true) + min(20.0, max(1.0, (float) ($definition['_timeout'] ?? 20)));
        // A fragment is an internal batch cursor, never sent to the publisher.
        $programmeUrl = $profile['client'] === 'citizenstheatre' ? $profile['url'] : $pageUrl;
        $page = $this->request($fetcher, $programmeUrl, [$profile['host']], $deadline);
        [$links, $siteClient] = $this->links($page, $profile);
        if ($siteClient !== $profile['client'] || $links === []) {
            throw new RuntimeException('The venue programme no longer links its reviewed Spektrix account and detail cards.');
        }
        $base = 'https://system.spektrix.com/'.$profile['client'];
        $today = (new DateTimeImmutable('now', new DateTimeZone($profile['timezone'])))->format('Y-m-d');
        $to = (new DateTimeImmutable('now', new DateTimeZone($profile['timezone'])))->modify('+'.AnnouncedEventHorizon::days().' days')->format('Y-m-d');
        $events = $this->json($this->request($fetcher, $base.'/api/v3/events?start_from='.$today.'&start_to='.$to,
            ['system.spektrix.com'], $deadline));
        if (! array_is_list($events) || count($events) > 2000) {
            throw new RuntimeException('The reviewed Spektrix account returned an unbounded event list.');
        }
        $eligible = [];
        foreach ($events as $event) {
            if (! is_array($event) || ! is_string($event['id'] ?? null) || ! is_string($event['name'] ?? null)
                || ! $this->image($event['imageUrl'] ?? null, $profile['client'])
                || ! is_string($event['lastInstanceDateTime'] ?? null)
                || $event['lastInstanceDateTime'] < $today) {
                continue;
            }
            $detail = $this->detail($event, $links, $profile);
            if ($detail !== null) {
                $eligible[] = ['event' => $event, 'detail' => $detail];
            }
        }
        // Deterministic until import completion can be tracked by the refresh command.
        // A failed parse or import must retry the same candidates on the next pass.
        if ($profile['client'] === 'citizenstheatre') {
            usort($eligible, static fn (array $a, array $b) => strcmp($a['event']['id'], $b['event']['id']));
        }
        $batch = array_slice($eligible, $batchIndex * 6, 6);
        if ($batchIndex === 19 && count($eligible) > 120) {
            throw new RuntimeException('The reviewed Spektrix programme exceeds its bounded batch capacity.');
        }
        $nextPage = $profile['client'] === 'citizenstheatre' && count($eligible) > ($batchIndex + 1) * 6
            ? $profile['url'].'#spektrix-batch-'.($batchIndex + 2) : null;
        $venue = $this->json($this->request($fetcher,
            $base.'/api/v3/venues/'.$profile['venue_id'], ['system.spektrix.com'], $deadline));
        if (! is_array($venue) || ($venue['name'] ?? null) !== $profile['venue_name']
            || ($venue['address'] ?? null) !== $profile['venue_address']) {
            throw new RuntimeException('The Spektrix account did not confirm the reviewed physical venue and address.');
        }
        $planCache = [];
        $records = [];
        $held = 0;
        foreach ($batch as $candidate) {
            if ($deadline - microtime(true) < 2.5) break;
            $event = $candidate['event'];
            try {
                $instances = $this->json($this->request($fetcher, $base.'/api/v3/events/'.$event['id'].'/instances?start_from='.$today.'&start_to='.$to,
                    ['system.spektrix.com'], $deadline));
                if (! is_array($instances) || ! array_is_list($instances) || count($instances) > 200) {
                    throw new RuntimeException('Unbounded performance instances.');
                }
                $selected = 0;
                foreach ($instances as $instance) {
                    if ($selected >= 12 || $deadline - microtime(true) < 1.5) break;
                    if (! is_array($instance) || ! $this->instanceTime($instance, $profile['timezone'])) {
                        $held++;
                        continue;
                    }
                    $planId = $instance['planId'] ?? null;
                    if (! is_string($planId) || ! preg_match('/^[A-Z0-9]{20,40}$/D', $planId)) {
                        $held++;
                        continue;
                    }
                    if (! isset($planCache[$planId])) {
                        if (count($planCache) >= 6) { $held++; continue; }
                        $planCache[$planId] = $this->json($this->request($fetcher,
                            $base.'/api/v3/plans/'.$planId, ['system.spektrix.com'], $deadline));
                    }
                    $plan = $planCache[$planId];
                    if (! is_array($plan) || ($plan['venue']['id'] ?? null) !== $profile['venue_id']) {
                        $held++;
                        continue;
                    }
                    // Project only corroborating fields. Spektrix descriptions and
                    // seat maps can be large, and repeating them for every session
                    // would exceed the shared 2 MB parser limit.
                    $records[] = [
                        'event' => ['id' => $event['id'], 'name' => $event['name'], 'imageUrl' => $event['imageUrl']],
                        'instance' => ['id' => $instance['id'] ?? null, 'event' => ['id' => $instance['event']['id'] ?? null],
                            'planId' => $planId, 'start' => $instance['start'] ?? null,
                            'startUtc' => $instance['startUtc'] ?? null, 'cancelled' => $instance['cancelled'] ?? null,
                            'isOnSale' => $instance['isOnSale'] ?? null],
                        'plan' => ['venue' => ['id' => $plan['venue']['id']]],
                        'venue' => ['id' => $venue['id'], 'name' => $venue['name'], 'address' => $venue['address']],
                        'detail' => $candidate['detail'],
                    ];
                    $selected++;
                }
            } catch (Throwable) {
                $held++;
            }
        }
        if ($records === []) {
            throw new RuntimeException('No exact illustrated performances at the reviewed venue survived this calendar page.');
        }
        return json_encode(['client' => $profile['client'], 'page' => $pageUrl, 'site_client' => $siteClient,
            'venue_id' => $profile['venue_id'], 'records' => $records, 'held' => $held,
            'next_page' => $nextPage], JSON_THROW_ON_ERROR);
    }

    public function parse(string $body, string $pageUrl, array $defaults): array
    {
        $this->issues = []; $this->excluded = 0; $this->nextPages = [];
        $profile = $this->profile($defaults['spektrix_client'] ?? null);
        $this->guard($profile, $defaults, $pageUrl, false);
        $payload = $this->json($body);
        $records = $payload['records'] ?? null;
        if (! is_array($payload) || ($payload['client'] ?? null) !== $profile['client']
            || ($payload['site_client'] ?? null) !== $profile['client'] || ($payload['page'] ?? null) !== $pageUrl
            || ($payload['venue_id'] ?? null) !== $profile['venue_id']
            || ! is_array($records) || ! array_is_list($records) || count($records) < 1 || count($records) > 72) {
            throw new RuntimeException('The official Spektrix venue payload is incomplete or unbounded.');
        }
        $batchIndex = $this->batchIndex($profile, $pageUrl);
        $expectedNext = $profile['client'] === 'citizenstheatre' && $batchIndex < 19
            ? $profile['url'].'#spektrix-batch-'.($batchIndex + 2) : null;
        $nextPage = $payload['next_page'] ?? null;
        if ($nextPage !== null) {
            if ($nextPage !== $expectedNext) {
                throw new RuntimeException('The Spektrix batch cursor is not the next reviewed page.');
            }
            $this->nextPages = [$nextPage];
        }
        $this->excluded = max(0, min(200, (int) ($payload['held'] ?? 0)));
        if ($this->excluded) $this->issues[] = $this->excluded.' incomplete Spektrix performances were held.';
        $rows = [];
        foreach ($records as $record) {
            $row = is_array($record) ? $this->row($record, $profile, $pageUrl) : null;
            if ($row === null) {
                $this->excluded++;
                if (count($this->issues) < 20) $this->issues[] = 'A performance lacked exact venue, date, first-party image or official detail proof.';
                continue;
            }
            if (isset($rows[$row['id']]) && $rows[$row['id']] !== $row) {
                unset($rows[$row['id']]);
                $this->excluded++;
                continue;
            }
            $rows[$row['id']] = $row;
        }
        if ($rows === []) throw new RuntimeException('No complete upcoming venue-bound Spektrix performance survived review.');
        return array_values($rows);
    }

    private function row(array $record, array $profile, string $pageUrl): ?array
    {
        $event = $record['event'] ?? null; $instance = $record['instance'] ?? null;
        $plan = $record['plan'] ?? null; $venue = $record['venue'] ?? null;
        if (! is_array($event) || ! is_array($instance) || ! is_array($plan) || ! is_array($venue)
            || ($venue['id'] ?? null) !== $profile['venue_id']
            || ($venue['name'] ?? null) !== $profile['venue_name']
            || ($venue['address'] ?? null) !== $profile['venue_address']
            || ($plan['venue']['id'] ?? null) !== $profile['venue_id']
            || ($instance['event']['id'] ?? null) !== ($event['id'] ?? null)
            || ($instance['cancelled'] ?? null) !== false || ! is_bool($instance['isOnSale'] ?? null)
            || ! is_string($instance['id'] ?? null) || ! preg_match('/^[A-Z0-9]{20,40}$/D', $instance['id'])
            || ! is_string($event['name'] ?? null) || trim($event['name']) === ''
            || mb_strlen($event['name']) > 191 || ! is_string($event['id'] ?? null)
            || ! preg_match('/^[A-Z0-9]{20,40}$/D', $event['id'])
            || ! $this->image($event['imageUrl'] ?? null, $profile['client'])
            || $this->detail($event, [(string) ($record['detail'] ?? '')], $profile) === null) return null;
        $start = $this->instanceTime($instance, $profile['timezone']);
        if ($start === null) return null;
        $detail = $record['detail'];
        return [
            'id' => 'spektrix-'.$profile['client'].'-'.$instance['id'], 'source_url' => $detail,
            'title' => trim($event['name']), 'start_date' => $start->format(DATE_ATOM),
            'end_date' => $start->format('Y-m-d'), 'end_time_to_be_confirmed' => true,
            'timezone' => $profile['timezone'], 'location_type' => 'venue',
            'venue_name' => $profile['venue_name'],
            'venue_address' => $profile['venue_address'].', '.$profile['city'].', United Kingdom',
            'city' => $profile['city'], 'region' => $profile['region'], 'country_code' => $profile['country_code'],
            'event_status' => 'scheduled', 'artwork_url' => $event['imageUrl'],
            'external_ticket_url' => $instance['isOnSale'] ? $detail : null,
        ];
    }

    private function instanceTime(array $instance, string $timezone): ?DateTimeImmutable
    {
        $local = $instance['start'] ?? null; $utc = $instance['startUtc'] ?? null;
        if (! is_string($local) || ! preg_match('/^20\d\d-\d\d-\d\dT\d\d:\d\d:\d\d$/D', $local)
            || ! is_string($utc) || ! preg_match('/^20\d\d-\d\d-\d\dT\d\d:\d\d:\d\dZ?$/D', $utc)) return null;
        $time = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s', $local, new DateTimeZone($timezone));
        if (! $time || $time->format('Y-m-d\TH:i:s') !== $local
            || $time->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s') !== rtrim($utc, 'Z')
            || $time <= new DateTimeImmutable('now', new DateTimeZone($timezone))
            || $time > (new DateTimeImmutable('now', new DateTimeZone($timezone)))->modify('+'.AnnouncedEventHorizon::days().' days')) return null;
        return $time;
    }

    private function detail(array $event, array $links, array $profile): ?string
    {
        $id = $event['id'] ?? null; $name = $event['name'] ?? null;
        if (! is_string($id) || ! preg_match('/^[A-Z0-9]{20,40}$/D', $id)
            || ! is_string($name) || trim($name) === '') return null;
        $nameKey = $this->nameKey($name);
        $found = [];
        foreach ($links as $link) {
            if (! is_string($link) || ! str_starts_with($link, 'https://'.$profile['host'].'/')) continue;
            $path = (string) parse_url($link, PHP_URL_PATH);
            if ($profile['client'] === 'beaconartscentre') {
                if (! preg_match('~^/event/[a-z0-9-]+-'.preg_quote(substr($id, 0, 6), '~').'/~D', $path)) continue;
            } elseif (! preg_match('~^/whats-on/[a-z0-9-]+/~D', $path)
                || $this->nameKey(basename(rtrim($path, '/'))) !== $nameKey) continue;
            $found[$link] = true;
        }
        return count($found) === 1 ? array_key_first($found) : null;
    }

    private function links(string $html, array $profile): array
    {
        $previous = libxml_use_internal_errors(true);
        try {
            $dom = new DOMDocument;
            if (! $dom->loadHTML('<?xml encoding="UTF-8"?>'.$html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) return [[], null];
            $xpath = new DOMXPath($dom);
            $clientNodes = $xpath->query('//*[@client-name="'.$profile['client'].'"]');
            $client = $clientNodes && $clientNodes->length > 0 ? $profile['client'] : null;
            $links = [];
            $selector = $profile['client'] === 'beaconartscentre'
                ? '//div[contains(concat(" ", normalize-space(@class), " "), " card ")]//a[@href]'
                : '//a[contains(concat(" ", normalize-space(@class), " "), " c-event-card__permalink ")][@href]';
            foreach ($xpath->query($selector) ?: [] as $node) {
                if (! $node instanceof DOMElement) continue;
                $href = trim($node->getAttribute('href'));
                if (str_starts_with($href, 'https://'.$profile['host'].'/')) $links[$href] = true;
            }
            return [array_keys($links), $client];
        } finally { libxml_clear_errors(); libxml_use_internal_errors($previous); }
    }

    private function profile(mixed $client): array
    {
        if (! is_string($client) || ! isset(self::PROFILES[$client])) throw new RuntimeException('Unreviewed Spektrix venue account.');
        return self::PROFILES[$client];
    }

    private function guard(array $profile, array $source, string $url, bool $definition): void
    {
        $pages = [$profile['url']];
        if ($profile['client'] === 'beaconartscentre') for ($n = 2; $n <= 5; $n++) $pages[] = $profile['url'].'page/'.$n.'/';
        if ($profile['client'] === 'citizenstheatre') for ($n = 2; $n <= 20; $n++) $pages[] = $profile['url'].'#spektrix-batch-'.$n;
        $expected = $definition ? [
            'default_timezone' => $profile['timezone'], 'default_country_code' => $profile['country_code'],
            'default_city' => $profile['city'], 'default_venue_name' => $profile['venue_name'],
        ] : [
            'timezone' => $profile['timezone'], 'country_code' => $profile['country_code'],
            'city' => $profile['city'], 'venue_name' => $profile['venue_name'],
        ];
        foreach ($expected as $key => $value) if (($source[$key] ?? null) !== $value) {
            throw new RuntimeException('Spektrix venue definition differs from its reviewed identity.');
        }
        if (! in_array($url, $pages, true) || ($source['spektrix_client'] ?? null) !== $profile['client']
            || ($source['spektrix_venue_id'] ?? null) !== $profile['venue_id']
            || ($source['spektrix_venue_address'] ?? null) !== $profile['venue_address']) {
            throw new RuntimeException('Unreviewed Spektrix programme URL.');
        }
    }

    private function batchIndex(array $profile, string $url): int
    {
        if ($url === $profile['url']) return 0;
        if ($profile['client'] === 'beaconartscentre'
            && preg_match('~^'.preg_quote($profile['url'], '~').'page/[2-5]/$~D', $url)) return 0;
        if ($profile['client'] === 'citizenstheatre'
            && preg_match('~^'.preg_quote($profile['url'], '~').'#spektrix-batch-(?:[2-9]|1[0-9]|20)$~D', $url)
            && ($index = (int) substr($url, strrpos($url, '-') + 1)) >= 2) return $index - 1;
        throw new RuntimeException('Unreviewed Spektrix batch cursor.');
    }

    private function request(EventSourceFetcher $fetcher, string $url, array $hosts, float $deadline): string
    {
        $left = $deadline - microtime(true);
        if ($left < 1.2) throw new RuntimeException('The verified Spektrix refresh reached its request budget.');
        return $fetcher->fetch(['url' => $url, 'format' => 'jsonld', 'allowed_hosts' => $hosts,
            '_timeout' => min(5.0, $left - .2)]);
    }

    private function json(string $body): array
    {
        $data = json_decode($body, true, 32, JSON_THROW_ON_ERROR);
        if (! is_array($data)) throw new RuntimeException('Spektrix did not return a documented JSON object or list.');
        return $data;
    }

    private function image(mixed $url, string $client): bool
    {
        return is_string($url) && preg_match('~^https://system\.spektrix\.com/'.preg_quote($client, '~').'/files/[a-f0-9-]{36}\.(?:jpe?g|png|webp)$~iD', $url) === 1;
    }

    private function nameKey(string $text): string
    {
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        return trim(preg_replace('/[^\p{L}\p{N}]+/u', ' ', mb_strtolower($text)) ?? '');
    }
}
