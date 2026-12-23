<?php

namespace App\Services\EventSources;

use Carbon\CarbonImmutable;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/** Bounded discovery from a Wikidata-claimed official website to its own ICS. */
class OfficialOrganizerIcsDiscovery
{
    public function __construct(private EventSourceFetcher $fetcher, private EventFeedParser $parser,
        private AnnouncedEventNormalizer $normalizer, private SourceUrlPolicy $urls,
        private DiscoveredSourceTrust $trust, private AnnouncedEventImporter $importer,
        private SourceHostCoverage $hostCoverage) {}

    public function run(int $limit = 2, int $seconds = 35): array
    {
        $limit = max(1, min(4, $limit));
        $deadline = microtime(true) + max(5, min(60, $seconds));
        $report = ['attempted' => 0, 'verified' => 0, 'events_imported' => 0, 'held' => 0,
            'hold_reasons' => [], 'held_sites' => []];
        $retryQueue = (array) Cache::get('events:organizer-ics:transient-queue', []);
        $dueIds = array_slice(array_keys(array_filter($retryQueue,
            static fn ($at) => is_numeric($at) && (int) $at <= now()->timestamp)), 0, 4);
        $retryRows = $dueIds === [] ? collect() : DB::table('venue_calendar_candidates')
            ->where('status', 'needs_review')->whereIn('id', $dueIds)->get();
        $retryIds = array_fill_keys($dueIds, true);
        $knownHosts = $this->hostCoverage->reservedHosts();
        $cursor = (int) Cache::get('events:organizer-ics:cursor', PHP_INT_MAX);
        $scanRows = DB::table('venue_calendar_candidates')->where('status', 'needs_review')
            ->where('id', '<', $cursor)
            ->where(function ($q) {
                $q->where('review_reason', 'like', 'Structured venue name, country and coordinates%')
                    ->orWhere('review_reason', 'No complete, upcoming venue-bound Event announcements were verified.');
            })->orderByDesc('id')->limit(100)->get();
        if ($scanRows->isEmpty()) {
            Cache::forever('events:organizer-ics:cursor', PHP_INT_MAX);
        }
        $rows = $retryRows->concat($scanRows);
        foreach ($rows as $candidate) {
            if ($report['attempted'] >= $limit || microtime(true) >= $deadline - 2) {
                break;
            }
            if (! isset($retryIds[$candidate->id])) {
                Cache::forever('events:organizer-ics:cursor', (int) $candidate->id);
            }
            $retryKey = 'events:organizer-ics:attempt:'.$candidate->id;
            if (Cache::has($retryKey)) {
                continue;
            }
            $venue = json_decode((string) $candidate->provider_evidence, true);
            if (! is_array($venue) || ! preg_match('/^Q\d+$/D', (string) ($venue['id'] ?? ''))
                || ! preg_match('/^[A-Z]{2}$/D', (string) ($venue['country_code'] ?? ''))
                || ! is_numeric($venue['latitude'] ?? null) || ! is_numeric($venue['longitude'] ?? null)
                || ! is_string($venue['website'] ?? null)
                || strtolower((string) parse_url($venue['website'], PHP_URL_HOST)) !== strtolower((string) parse_url($candidate->official_url, PHP_URL_HOST))) {
                continue;
            }
            $host = strtolower((string) parse_url($venue['website'], PHP_URL_HOST));
            if (isset($knownHosts[preg_replace('/^www\./', '', $host)])) {
                continue;
            }
            Cache::put($retryKey, true, now()->addDays(14));
            $report['attempted']++;
            try {
                $result = $this->verify($venue, min($deadline, microtime(true) + 20));
                $definition = $result['definition'];
                $evidence = $result['evidence'];
                $key = 'organizer-'.strtolower($venue['id']).'-'.substr(hash('sha256', $definition['url']), 0, 8);
                if (is_array(config('event_sources.sources.'.$key)) || DB::table('event_sources')->where('key', $key)->exists()) {
                    throw new RuntimeException('The official calendar is already registered.');
                }
                DB::transaction(function () use ($key, $definition, $evidence) {
                    DB::table('event_sources')->insert(['key' => $key, 'name' => $definition['name'], 'url' => $definition['url'],
                        'format' => 'ics', 'enabled' => true, 'is_official' => true, 'auto_publish' => true,
                        'verified_at' => now(), 'discovery_status' => 'verified',
                        'discovery_definition' => json_encode($definition, JSON_THROW_ON_ERROR),
                        'verification_evidence' => json_encode($evidence, JSON_THROW_ON_ERROR),
                        'discovery_signature' => $this->trust->signature($definition, $evidence),
                        'created_at' => now(), 'updated_at' => now()]);
                });
                $import = $this->importer->import($key, $result['rows']);
                if (($import['created'] + $import['updated'] + $import['duplicates']) === 0) {
                    DB::table('event_sources')->where('key', $key)->update(['enabled' => false,
                        'auto_publish' => false, 'discovery_status' => 'needs_review', 'updated_at' => now()]);
                    throw new RuntimeException('Official organizer feed had no importable announcement.');
                }
                $report['verified']++;
                $report['events_imported'] += $import['created'];
                unset($retryQueue[$candidate->id]);
            } catch (Throwable $exception) {
                $reason = match (true) {
                    str_contains($exception->getMessage(), 'No explicit same-host iCalendar link') => 'no_official_ics_link',
                    str_contains($exception->getMessage(), 'Linked official iCalendar') => 'linked_feed_without_verified_events',
                    str_contains($exception->getMessage(), 'already registered') => 'already_registered',
                    str_contains($exception->getMessage(), 'no importable announcement') => 'no_importable_announcement',
                    preg_match('/(?:HTTP (?:429|503)|timed out|timeout|budget exhausted|cURL error 28)/i', $exception->getMessage()) => 'temporary_fetch_failure',
                    default => 'site_or_feed_unavailable',
                };
                $report['hold_reasons'][$reason] = ($report['hold_reasons'][$reason] ?? 0) + 1;
                $report['held_sites'][] = ['host' => $host, 'reason' => $reason];
                if (preg_match('/(?:HTTP (?:429|503)|timed out|timeout|budget exhausted|cURL error 28|database write)/i', $exception->getMessage())) {
                    Cache::put($retryKey, true, now()->addHour());
                    $retryQueue[$candidate->id] = now()->addHour()->timestamp;
                } else {
                    unset($retryQueue[$candidate->id]);
                }
                $report['held']++;
            }
        }
        asort($retryQueue);
        Cache::forever('events:organizer-ics:transient-queue', array_slice($retryQueue, 0, 100, true));
        Cache::put('events:organizer-ics:health', $report, now()->addDay());

        return $report;
    }

    public function verify(array $venue, float $deadline): array
    {
        $website = preg_replace('~^http://~i', 'https://', (string) ($venue['website'] ?? ''));
        $host = strtolower((string) parse_url($website, PHP_URL_HOST));
        $root = preg_replace('/^www\./', '', $host);
        $hosts = array_values(array_unique([$root, 'www.'.$root]));
        $this->urls->validate($website, $hosts);
        $queue = [$website];
        $seen = [];
        $feeds = [];
        for ($pages = 0; $pages < 3 && $queue !== [] && microtime(true) < $deadline - 3; $pages++) {
            $page = array_shift($queue);
            if (isset($seen[$page])) {
                continue;
            }
            $seen[$page] = true;
            [$body, $page] = $this->fetchPage($page, $hosts, $deadline);
            preg_match_all('~<(?:a|link)\b[^>]*>~is', $body, $tags);
            foreach ($tags[0] as $tag) {
                if (! preg_match('~\bhref\s*=\s*[\'\"]([^\'\"]+)[\'\"]~i', $tag, $match)) {
                    continue;
                }
                $href = html_entity_decode($match[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
                $href = preg_replace('~^webcal://~i', 'https://', $href);
                try {
                    $url = (string) UriResolver::resolve(new Uri($page), new Uri($href));
                    $this->urls->validate($url, $hosts);
                } catch (Throwable) {
                    continue;
                }
                if (preg_match('~\.ics(?:\?|$)|[?&](?:ics|ical|kszz_ics)=~i', $url)
                    || preg_match('~\btype\s*=\s*[\'\"]text/calendar[\'\"]~i', $tag)) {
                    $feeds[$url] = ['page' => $page, 'sha' => hash('sha256', $body)];
                } elseif (count($queue) < 8 && preg_match('~/\b(?:events?|eventsandshows|events-and-shows|calendar|concerts?|whats-on|gigs?|programme|program)(?:/|\?|$)~i', $url)
                    && ! isset($seen[$url]) && ! in_array($url, $queue, true)) {
                    $queue[] = $url;
                }
            }
            if (count($feeds) >= 3) {
                break;
            }
        }
        foreach (array_slice($feeds, 0, 3, true) as $feed => $pageEvidence) {
            if (microtime(true) >= $deadline - 2) {
                break;
            }
            try {
                $body = $this->fetcher->fetch(['url' => $feed, 'allowed_hosts' => $hosts,
                    '_timeout' => min(7, $deadline - microtime(true))]);
                preg_match_all('/^DT(?:START|END);TZID=([^;:\r\n]+):/m', $body, $timezones);
                $zones = array_values(array_unique($timezones[1]));
                if (count($zones) > 1 || ($zones !== [] && ! in_array($zones[0], \DateTimeZone::listIdentifiers(), true))) {
                    continue;
                }
                $timezone = $zones[0] ?? 'UTC';
                $definition = ['enabled' => true, 'fetch_enabled' => true, 'name' => $venue['name'],
                    'url' => $feed, 'format' => 'ics', 'official' => true, 'auto_publish' => true,
                    'verified_at' => now()->toIso8601String(), 'organizer_calendar' => true,
                    'allowed_hosts' => $hosts, 'ticket_hosts' => $hosts, 'artwork_hosts' => $hosts,
                    'default_timezone' => $timezone, 'default_country_code' => $venue['country_code'],
                    'organizer_geo_anchor' => ['latitude' => (float) $venue['latitude'], 'longitude' => (float) $venue['longitude']],
                    'verified_organizer_identity' => ['provider_item' => $venue['id'], 'official_url' => $website]];
                $rows = $this->parser->parse($body, 'ics', $feed, ['timezone' => $timezone,
                    'country_code' => $venue['country_code'], 'organizer_calendar' => true, 'allowed_hosts' => $hosts,
                    'organizer_geo_anchor' => $definition['organizer_geo_anchor']]);
                $valid = [];
                foreach ($rows as $row) {
                    try {
                        $facts = $this->normalizer->normalize([...$row, 'external_ticket_url' => null, 'artwork_url' => null], $definition);
                        if (CarbonImmutable::parse($facts['end_date'])->lte(now()) || $facts['cancelled']) {
                            continue;
                        }
                        $valid[] = $row;
                    } catch (Throwable) {
                    }
                }
                if ($valid === []) {
                    continue;
                }
                return ['definition' => $definition, 'rows' => $valid,
                    'evidence' => ['authority' => 'official-organizer-ics-v1', 'provider_item' => $venue['id'],
                        'official_site' => $website, 'official_page' => $pageEvidence['page'],
                        'official_page_sha256' => $pageEvidence['sha'], 'feed_url' => $feed,
                        'feed_sha256' => hash('sha256', $body), 'allowed_hosts' => $hosts,
                        'organizer_geo_anchor' => $definition['organizer_geo_anchor'],
                        'country_code' => $venue['country_code'], 'verified_at' => now()->toIso8601String()]];
            } catch (Throwable) {
                continue;
            }
        }
        throw new RuntimeException($feeds === []
            ? 'No explicit same-host iCalendar link was found on the official pages.'
            : 'Linked official iCalendar had no complete upcoming physical event.');
    }

    private function fetchPage(string $url, array $hosts, float $deadline): array
    {
        for ($hop = 0; $hop <= 2; $hop++) {
            $this->urls->validate($url, $hosts);
            try {
                return [$this->fetcher->fetch(['url' => $url, 'allowed_hosts' => $hosts,
                    '_timeout' => min(6, $deadline - microtime(true))]), $url];
            } catch (SourceRedirect $redirect) {
                if ($hop === 2 || strlen($redirect->location) > 2048
                    || preg_match('/[\x00-\x20\x7F]/', $redirect->location)) {
                    throw new RuntimeException('Organizer page exceeded bounded redirects.');
                }
                $url = (string) UriResolver::resolve(new Uri($url), new Uri($redirect->location));
            }
        }
        throw new RuntimeException('Organizer page could not be fetched.');
    }
}
