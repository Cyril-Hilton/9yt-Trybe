<?php

namespace App\Services\EventSources;

use App\Services\Discovery\WorldLocationCatalog;
use Carbon\CarbonImmutable;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;
use RuntimeException;
use Throwable;

class VenueCalendarVerifier
{
    private const INDEX_PATH = '~^/(?:[a-z]{2}/)?(?:venues/[^/]+/)?(?:events?|free-events|eventsandshows|events-and-shows|evenements|calendar|whats-on|gigs?|programme|programm|program|shows?|agenda|coming-soon|coming-events|evenemang|spielplan|repertoar|programmazione(?:/tutto)?|repertuar|kalendarium|spektakle|wydarzenia|programmation|spectacles|pieces|programacion|cartelera|programacao|espetaculos|veranstaltungen|konzerte|termine|voorstellingen)/?$~iD';

    private array $publicHosts = [];

    private array $canonicalHosts = [];

    private int $canonicalHops = 0;

    private ?string $claimedWebsite = null;

    private ?array $officialHostMove = null;

    private ?array $canonicalHostVariantMove = null;

    public function __construct(private EventSourceFetcher $fetcher, private EventFeedParser $parser,
        private SourceUrlPolicy $urls, private PublicHostResolver $resolver, private AnnouncedEventNormalizer $normalizer,
        private VenueCalendarIndex $index, private VerifiedTribeRestUpgrade $restUpgrade) {}

    public function verify(array $venue, float $deadline, bool $requireRepeatable = false): array
    {
        $this->publicHosts = [];
        $website = preg_replace('~^http://~i', 'https://', $venue['website']);
        $host = strtolower((string) parse_url($website, PHP_URL_HOST));
        $this->urls->validate($website, [$host]);
        $this->canonicalHosts = array_values(array_unique([$host, str_starts_with($host, 'www.') ? substr($host, 4) : 'www.'.$host]));
        $this->canonicalHops = 0;
        $this->claimedWebsite = $website;
        $this->officialHostMove = null;
        $this->canonicalHostVariantMove = null;
        $queue = [$website];
        $seen = [];
        $identity = null;
        $indexPage = null;
        $indexDetails = [];
        $indexHash = null;
        $reasons = [];
        $addressRejections = [];
        $format = 'jsonld';
        $restTried = false;
        $restHinted = false;
        $aegLink = null;
        $aegAttempted = false;
        for ($probe = 0; $probe < 5 && $queue !== [] && microtime(true) < $deadline - .3; $probe++) {
            $page = array_shift($queue);
            if (isset($seen[$page])) {
                continue;
            }
            $seen[$page] = true;
            try {
                [$body, $page] = $this->canonicalPage($page, $deadline);
            } catch (Throwable $exception) {
                if ($probe === 0 && preg_match('/Source returned HTTP (?:404|410)\b/', $exception->getMessage())
                    && ! in_array((string) parse_url($page, PHP_URL_PATH), ['', '/'], true)) {
                    $queue[] = 'https://'.$host.'/';
                    continue;
                }
                if ($probe === 0) {
                    throw $exception;
                }
                // An optional same-host calendar path can disappear. Try the
                // remaining links; no failed page supplies verification facts.
                $reasons[] = $exception->getMessage();
                continue;
            }
            $host = strtolower((string) parse_url($page, PHP_URL_HOST));
            $seen[$page] = true;
            $linkedAegFeed = AegOfficialCalendar::linkedFeed($body);
            if ($linkedAegFeed !== null && $aegLink === null) {
                $aegLink = ['page' => $page, 'body' => $body, 'feed' => $linkedAegFeed];
            }
            $restHinted = $restHinted || preg_match('~(?:tribe[-_]events|wp-json/tribe/events/v1)~i', $body) === 1;
            $pageIdentity = $this->identity($body, $venue, $page);
            if ($identity === null) {
                $identity = $pageIdentity;
            } elseif ($pageIdentity !== null && $pageIdentity['country_code'] === $identity['country_code']
                && VerifiedVenueIdentity::distance($identity['latitude'], $identity['longitude'],
                    $pageIdentity['latitude'], $pageIdentity['longitude']) <= 2) {
                // The venue's address page may use a short public name while
                // its own event pages name the same hall in full. Preserve
                // the first address proof and add only a second independently
                // verified, same-location publisher name for event binding.
                $identity['names'] = array_values(array_unique([
                    ...$identity['names'], VerifiedVenueIdentity::name($pageIdentity['name']),
                ]));
            }
            if ($identity === null || (($aegLink !== null || $this->officialHostMove !== null)
                && ! isset($identity['verified_address']))
                || ($this->isGeoapifyLead($venue) && ! $this->geoapifyLeadAddressVerified($venue, $identity))) {
                try {
                    $addressVerifier = app(VerifiedVenueAddress::class);
                    $addressIdentity = $addressVerifier->resolve($body, $venue, $page, $deadline);
                    if ($addressIdentity !== null) {
                        $identity = $addressIdentity;
                    } else {
                        $addressRejections[] = $addressVerifier->lastRejectionReason();
                    }
                } catch (Throwable $exception) {
                    $reasons[] = 'Independent address verification was unavailable: '.$exception->getMessage();
                }
            }
            if ($aegLink !== null && ! $aegAttempted && isset($identity['verified_address'])
                && ! $this->isGeoapifyLead($venue)) {
                $aegAttempted = true;
                try {
                    $verified = app(AegVenueDiscovery::class)->verify($venue, $identity,
                        $aegLink['page'], $aegLink['body'], $aegLink['feed'], $deadline);
                    if ($this->officialHostMove !== null) {
                        $verified['evidence']['official_host_move'] = $this->officialHostMove;
                    }

                    return $verified;
                } catch (Throwable $exception) {
                    $reasons[] = 'The official AEG calendar did not pass independent venue and event checks: '.$exception->getMessage();
                }
            }
            $format = str_contains(ltrim($body), 'BEGIN:VCALENDAR') ? 'ics' : 'jsonld';
            $verifiedTimezone = null;
            $localWallTimesVerified = false;
            $localIcsTimes = $identity && $format === 'ics' && $this->calendarHasLocalTimes($body);
            if ($localIcsTimes) {
                try {
                    $verifiedTimezone = app(VerifiedVenueTimezone::class)->resolve(
                        $identity['latitude'], $identity['longitude'], $deadline);
                } catch (Throwable $exception) {
                    $reasons[] = $exception->getMessage();
                }
            }
            try {
                $rows = $this->parser->parse($body, $format, $page, $identity ? [
                    'venue_name' => $identity['name'],
                    'country_code' => $identity['country_code'],
                    'city' => $identity['city'],
                    'timezone' => $verifiedTimezone['name'] ?? 'UTC',
                    'only_source_url' => $indexPage !== null && in_array($page, $indexDetails, true) ? $page : null,
                ] : []);
            } catch (Throwable) {
                $rows = [];
            }
            // A partly UTC-readable feed must not be admitted while its local
            // occurrences lack an independently corroborated venue timezone.
            if ($localIcsTimes && ($verifiedTimezone === null || collect($this->parser->reviewIssues())
                ->contains(fn ($issue) => str_contains($issue, 'timezone differs from the vetted source timezone.')))) {
                $rows = [];
            }
            // Some official calendars state exact local wall times without an
            // offset. Only an already corroborated physical venue may obtain a
            // timezone, and an unavailable or ambiguous lookup remains a hold.
            if ($identity && $format === 'jsonld' && $rows === []
                && collect($this->parser->reviewIssues())->contains(fn ($issue) => str_contains($issue, 'An explicit timestamp with an offset is required.'))
                && microtime(true) < $deadline - 3.0) {
                try {
                    $verifiedTimezone = app(VerifiedVenueTimezone::class)->resolve(
                        $identity['latitude'], $identity['longitude'], $deadline);
                    $rows = $this->parser->parse($body, $format, $page, [
                        'venue_name' => $identity['name'],
                        'country_code' => $identity['country_code'],
                        'city' => $identity['city'],
                        'timezone' => $verifiedTimezone['name'],
                        'allow_local_datetime' => true,
                        'match_wall_timezone' => true,
                        'only_source_url' => $indexPage !== null && in_array($page, $indexDetails, true) ? $page : null,
                    ]);
                    $localWallTimesVerified = $rows !== [];
                } catch (Throwable $exception) {
                    $reasons[] = $exception->getMessage();
                    $rows = [];
                    $verifiedTimezone = null;
                }
            }
            // Structured publishers often express a local physical show as
            // an exact UTC instant. Verify the venue's IANA timezone before
            // presenting its wall time; a failed lookup keeps it on hold.
            if ($identity && $format === 'jsonld' && $rows !== [] && $verifiedTimezone === null
                && collect($rows)->contains(fn ($row) => ($row['location_type'] ?? 'venue') === 'venue'
                    && ($row['timezone'] ?? 'UTC') === 'UTC'
                    && $this->explicitUtcInstant($row['start_date'] ?? null))) {
                try {
                    $verifiedTimezone = app(VerifiedVenueTimezone::class)->resolve(
                        $identity['latitude'], $identity['longitude'], $deadline);
                    foreach ($rows as &$row) {
                        if (($row['location_type'] ?? 'venue') === 'venue' && ($row['timezone'] ?? 'UTC') === 'UTC'
                            && $this->explicitUtcInstant($row['start_date'] ?? null)) {
                            $row['timezone'] = $verifiedTimezone['name'];
                        }
                    }
                    unset($row);
                } catch (Throwable $exception) {
                    $reasons[] = 'Physical event timezone needs verification: '.$exception->getMessage();
                    $rows = [];
                }
            }
            // The Events Calendar often exposes complete official event data
            // through its public REST endpoint while its HTML omits Event
            // JSON-LD. Probe only when the fetched page identifies that
            // plugin and this venue's physical identity is already verified.
            if (! $restTried && $identity && $this->hostMoveAddressVerified($identity)
                && $this->geoapifyLeadAddressVerified($venue, $identity)
                && $format === 'jsonld' && $restHinted
                && $deadline - microtime(true) >= 3.0) {
                $restTried = true;
                try {
                    $verified = $this->restCalendar($venue, $identity, $host, $deadline);
                    if ($this->officialHostMove !== null) {
                        $verified['evidence']['official_host_move'] = $this->officialHostMove;
                    }

                    return $verified;
                } catch (Throwable $exception) {
                    $reasons[] = 'The official REST calendar did not pass venue and event checks: '.$exception->getMessage();
                }
            }
            $links = $this->calendarLinks($body, $page, $host);
            if ($identity === null || (($aegLink !== null || $this->officialHostMove !== null)
                && ! isset($identity['verified_address']))) {
                $links = [...$this->identityLinks($body, $page, $host, $venue), ...$links];
            }
            foreach ($links as $link) {
                if (! isset($seen[$link]) && ! in_array($link, $queue, true)) {
                    $queue[] = $link;
                }
            }
            if ($queue === [] && ($probe === 0 || (string) parse_url($page, PHP_URL_PATH) === '/')) {
                $localPaths = match ($venue['country_code']) {
                    'SE' => ['/evenemang/', '/repertoar/'],
                    'AT', 'DE' => ['/spielplan/', '/programm/'],
                    'IT' => ['/programmazione/tutto/'],
                    'PL' => ['/repertuar/', '/kalendarium/', '/wydarzenia/'],
                    'FR' => ['/evenements/', '/programmation/', '/spectacles/'],
                    'ES' => ['/programacion/', '/cartelera/'],
                    'PT', 'BR' => ['/programacao/'],
                    default => [],
                };
                foreach ([...$localPaths, '/events/', '/events', '/calendar', '/agenda', '/gigs', '/whats-on', '/shows', '/coming-soon', '/coming-events/'] as $fallbackPath) {
                    $fallbackUrl = 'https://'.$host.$fallbackPath;
                    if (! isset($seen[$fallbackUrl])) {
                        $queue[] = $fallbackUrl;
                    }
                }
            }
            // An official website claim commonly omits the trailing slash.
            // Its empty URL path is the same homepage as "/" for calendar
            // evidence and bounded detail prioritization.
            $pagePath = (string) (parse_url($page, PHP_URL_PATH) ?: '/');
            if ($format === 'jsonld' && ($pagePath === '/'
                || preg_match(self::INDEX_PATH, $pagePath)
                || preg_match('~^/[^/]*events?/list/?$~iD', $pagePath))) {
                $details = $this->index->details($body, $page, $host);
                if ($details !== []) {
                    $indexPage = $page;
                    $indexDetails = $details;
                    $indexHash = hash('sha256', $body);
                    $hasGigsHub = collect($links)->contains(static fn ($link) => rtrim((string) parse_url($link, PHP_URL_PATH), '/') === '/gigs');
                    if (preg_match(self::INDEX_PATH, $pagePath) || ($pagePath === '/' && ! $hasGigsHub)) {
                        // A venue homepage can also link directly to several
                        // official show details. Probe those before generic
                        // navigation hubs consume the five-page budget. The
                        // details still need a future, venue-bound Event.
                        $queue = array_values(array_unique([...array_slice($details, 0, 3), ...$queue]));
                    }
                }
            }
            if ($identity && $this->hostMoveAddressVerified($identity) && $rows !== []) {
                $definition = ['enabled' => true, 'fetch_enabled' => true, 'official' => true, 'auto_publish' => true,
                    'name' => $venue['name'], 'url' => $page, 'format' => $format, 'verified_at' => now()->toIso8601String(),
                    'allowed_hosts' => [$host], 'ticket_hosts' => [$host], 'artwork_hosts' => [$host],
                    'default_country_code' => $identity['country_code'], 'default_city' => $identity['city'],
                    'default_timezone' => $verifiedTimezone['name'] ?? 'UTC',
                    'announced_offsets' => true, 'verified_venue_identity' => $identity];
                if ($localWallTimesVerified && $format === 'jsonld') {
                    $definition['allow_local_datetime'] = true;
                }
                $eligible = [];
                foreach ($rows as $row) {
                    try {
                        $facts = $this->normalizer->normalize([...$row, 'external_ticket_url' => null, 'artwork_url' => null], $definition);
                        if (CarbonImmutable::parse($facts['end_date'])->lte(now()) || CarbonImmutable::parse($facts['start_date'])->gt(AnnouncedEventHorizon::limit()) || $facts['cancelled']) {
                            continue;
                        }
                        $eligible[] = $row;
                    } catch (Throwable $exception) {
                        $reasons[] = $exception->getMessage();
                    }
                }
                if ($eligible === []) {
                    continue;
                }
                // Host allowances are verifier output from explicit official document links, never feed flags.
                $artworkProbes = 0;
                $optionalLinkReviews = [];
                foreach ($eligible as $row) {
                    if (microtime(true) >= $deadline - .3) {
                        break;
                    }
                    if (is_string($row['external_ticket_url'] ?? null)) {
                        try {
                            $ticketHost = $this->publicLinkHost($row['external_ticket_url']);
                            $definition['ticket_hosts'][] = $ticketHost;
                        } catch (Throwable) {
                            $optionalLinkReviews[] = 'An official booking link needs review.';
                        }
                    }
                    if (is_string($row['artwork_url'] ?? null)) {
                        try {
                            $imageHost = $this->publicLinkHost($row['artwork_url']);
                        } catch (Throwable) {
                            $optionalLinkReviews[] = 'An image host needs review.';
                            continue;
                        }
                        if (! in_array($imageHost, $definition['artwork_hosts'], true) && $artworkProbes < 1 && microtime(true) < $deadline - .3) {
                            $artworkProbes++;
                            try {
                                $image = in_array($imageHost, $this->canonicalHosts, true)
                                    ? $this->canonicalPage($row['artwork_url'], min($deadline, microtime(true) + 4))[0]
                                    : $this->fetcher->fetch(['url' => $row['artwork_url'], 'allowed_hosts' => [$imageHost], '_timeout' => min(4, $deadline - microtime(true))]);
                                $details = @getimagesizefromstring($image);
                                if (is_array($details) && ($details[0] ?? 0) >= 120 && ($details[1] ?? 0) >= 120
                                    && in_array($details['mime'] ?? '', ['image/jpeg', 'image/png', 'image/webp', 'image/gif', 'image/avif'], true)) {
                                    $definition['artwork_hosts'][] = $imageHost;
                                    // A shared CDN host is not publisher
                                    // identity. Restrict Squarespace images to
                                    // the site ID attested by this event page.
                                    if ($imageHost === 'images.squarespace-cdn.com'
                                        && preg_match('~^/content/v1/([a-f0-9]{24})/~i', (string) parse_url($row['artwork_url'], PHP_URL_PATH), $site)) {
                                        $definition['artwork_host_path_prefixes'][$imageHost] = [
                                            '/content/v1/'.$site[1].'/', '/content/'.$site[1].'/',
                                        ];
                                    }
                                }
                            } catch (Throwable) {
                                $optionalLinkReviews[] = 'An image host needs review.';
                            }
                        }
                    }
                }
                $definition['ticket_hosts'] = array_values(array_unique($definition['ticket_hosts']));
                $definition['artwork_hosts'] = array_values(array_unique($definition['artwork_hosts']));
                $valid = [];
                foreach ($eligible as $row) {
                    try {
                        foreach (['external_ticket_url' => 'ticket_hosts', 'artwork_url' => 'artwork_hosts'] as $field => $hosts) {
                            if (is_string($row[$field] ?? null)) {
                                try {
                                    $this->urls->validate($row[$field], $definition[$hosts]);
                                } catch (Throwable) {
                                    $row[$field] = null;
                                    $optionalLinkReviews[] = $field === 'artwork_url' ? 'An image host needs review.' : 'An official booking link needs review.';
                                }
                            }
                        }
                        $this->normalizer->normalize($row, $definition);
                        $valid[] = $row;
                    } catch (Throwable $exception) {
                        $reasons[] = $exception->getMessage();
                    }
                }
                if ($valid === []) {
                    continue;
                }

                // An official homepage or calendar page can itself publish a
                // repeatable JSON-LD event list without HTML detail anchors.
                // Require two different future shows, each bound to the
                // verified venue and pointing to its own same-host detail URL.
                // A single show with many dates is still one announcement.
                if ($format === 'jsonld' && ($pagePath === '/'
                    || preg_match(self::INDEX_PATH, $pagePath))) {
                    $calendarRows = [];
                    foreach ($valid as $row) {
                        $eventUrl = $row['source_url'] ?? null;
                        if (! is_string($eventUrl) || $eventUrl === $page) {
                            continue;
                        }
                        try {
                            $this->urls->validate($eventUrl, [$host]);
                        } catch (Throwable) {
                            continue;
                        }
                        $eventPath = (string) (parse_url($eventUrl, PHP_URL_PATH) ?: '/');
                        $projectionDetail = $eventPath === '/'
                            && preg_match('~^projection=[1-9][0-9]{3,9}$~D',
                                (string) parse_url($eventUrl, PHP_URL_QUERY)) === 1;
                        if (! $projectionDetail && ! preg_match('~^(?:/(?:events?|evenements?|eventi|tw_event|special_events|shows?|programme|program|agenda)/[^/]+|/(?:evento|detail)/[0-9]{1,10}/[^/]+)/?$~iD',
                            $eventPath)) {
                            continue;
                        }
                        $calendarRows[$eventUrl] = $row;
                    }
                    $titles = array_unique(array_map(static fn ($row) => VerifiedVenueIdentity::name((string) ($row['title'] ?? '')),
                        array_values($calendarRows)));
                    if (count($calendarRows) >= 2 && count($titles) >= 2) {
                        $valid = array_values($calendarRows);
                        $definition['format'] = 'venue-jsonld-calendar';
                        // A publisher may append #events to its claimed
                        // homepage. Fragments are browser navigation only,
                        // never a distinct HTTP calendar endpoint.
                        $definition['url'] = explode('#', $page, 2)[0];
                        $indexPage = $definition['url'];
                        $indexHash = hash('sha256', $body);
                    }
                }

                // Some official calendar indexes publish complete Event rows
                // themselves. Two distinct, venue-bound future rows linked by
                // that same index prove a repeatable source without guessing
                // dates from cards or relying on a single event detail page.
                if ($format === 'jsonld' && $pagePath !== '/' && $indexPage === $page) {
                    $linked = array_fill_keys(array_map(static fn ($url) => rtrim(strtok($url, '?'), '/'), $indexDetails), true);
                    $matched = [];
                    foreach ($valid as $row) {
                        $url = $row['source_url'] ?? null;
                        if (is_string($url) && isset($linked[rtrim(strtok($url, '?'), '/')])) {
                            $matched[rtrim(strtok($url, '?'), '/')] = true;
                        }
                    }
                    if (count($matched) >= 2) {
                        $valid = array_values(array_filter($valid, static function ($row) use ($linked) {
                            $url = $row['source_url'] ?? null;
                            return is_string($url) && isset($linked[rtrim(strtok($url, '?'), '/')]);
                        }));
                        $definition['format'] = 'venue-index-rows-jsonld';
                    }
                }

                // A verified detail proves the index only when that same official
                // page actually links to it. Refresh the index on later cycles,
                // not this one event detail forever.
                if ($format === 'jsonld' && $indexPage !== null && in_array($page, $indexDetails, true)) {
                    $definition['url'] = $indexPage;
                    $definition['format'] = 'venue-index-jsonld';
                }

                if (! $this->geoapifyLeadAddressVerified($venue, $identity)) {
                    continue;
                }
                if ($requireRepeatable && $definition['format'] === 'jsonld') {
                    // An isolated Event page is useful evidence, but it is
                    // not a calendar that can discover future announcements.
                    continue;
                }
                if ($verifiedTimezone !== null && ! in_array($definition['format'], ['venue-index-jsonld', 'venue-index-rows-jsonld', 'venue-jsonld-calendar', 'ics'], true)) {
                    continue;
                }

                return ['definition' => $definition, 'rows' => $valid, 'evidence' => [
                    ...$this->providerEvidence($venue),
                    'origin_host' => $host, 'claim_website' => $venue['website'], 'claim_country' => $venue['country_code'],
                    'claim_latitude' => $venue['latitude'], 'claim_longitude' => $venue['longitude'],
                    'identity' => $identity, 'calendar_url' => $page, 'calendar_sha256' => hash('sha256', $body),
                    'index_url' => in_array($definition['format'], ['venue-index-jsonld', 'venue-index-rows-jsonld', 'venue-jsonld-calendar'], true) ? $indexPage : null,
                    'index_sha256' => in_array($definition['format'], ['venue-index-jsonld', 'venue-index-rows-jsonld', 'venue-jsonld-calendar'], true) ? $indexHash : null,
                    'verified_at' => now()->toIso8601String(), 'explicit_ticket_hosts' => $definition['ticket_hosts'], 'raster_hosts' => $definition['artwork_hosts'],
                    'optional_link_reviews' => array_values(array_unique($optionalLinkReviews)),
                    'verified_timezone' => $verifiedTimezone,
                    'official_host_move' => $this->officialHostMove,
                    'canonical_host_variant_move' => $this->canonicalHostVariantMove,
                ]];
            }
        }

        $identityHold = 'Structured venue name, country and coordinates did not corroborate the official website claim.';
        if ($identity === null && $addressRejections !== []) {
            // Persist bounded reason codes in the candidate review field so
            // conversion losses can be measured without storing page text.
            $identityHold .= ' Address proof: '.implode(',', array_slice(array_values(array_unique($addressRejections)), 0, 5)).'.';
        }

        throw new RuntimeException($this->officialHostMove !== null && ! $this->hostMoveAddressVerified($identity)
            ? 'A moved official host needs independent venue address verification.'
            : ($identity ? 'No complete, upcoming venue-bound Event announcements were verified.' : $identityHold));
    }

    private function hostMoveAddressVerified(?array $identity): bool
    {
        return $this->officialHostMove === null || isset($identity['verified_address']);
    }

    /** Publishers write the same UTC instant as Z or an explicit zero offset. */
    private function explicitUtcInstant(mixed $value): bool
    {
        return is_string($value) && preg_match('/(?:Z|[+-]00:00)$/D', $value) === 1;
    }

    private function calendarHasLocalTimes(string $body): bool
    {
        $insideEvent = false;
        foreach (preg_split('/\r?\n/', $body) as $line) {
            $line = trim($line);
            if ($line === 'BEGIN:VEVENT') {
                $insideEvent = true;
            } elseif ($line === 'END:VEVENT') {
                $insideEvent = false;
            } elseif ($insideEvent && preg_match('/^DT(?:START|END)(?:;[^:]*)?:(\d{8}(?:T\d{6})?)$/iD', $line)) {
                return true;
            }
        }

        return false;
    }

    private function restCalendar(array $venue, array $identity, string $host, float $deadline): array
    {
        $definition = ['enabled' => true, 'fetch_enabled' => true, 'official' => true,
            'auto_publish' => true, 'name' => $venue['name'], 'url' => 'https://'.$host.'/',
            'format' => 'tribe-rest', 'allowed_hosts' => [$host], 'ticket_hosts' => [$host],
            'artwork_hosts' => [$host], 'default_country_code' => $identity['country_code'],
            'default_city' => $identity['city'], 'verified_venue_identity' => $identity];
        if (is_string($identity['city'] ?? null) && trim($identity['city']) !== '') {
            $definition['verified_venue_city'] = $identity['city'];
        }
        $evidence = [...$this->providerEvidence($venue), 'origin_host' => $host,
            'claim_website' => $venue['website'], 'claim_country' => $venue['country_code'],
            'claim_latitude' => $venue['latitude'], 'claim_longitude' => $venue['longitude'],
            'identity' => $identity];
        $verified = $this->restUpgrade->verify($venue, $definition, $evidence, $deadline);
        $verified['evidence']['explicit_ticket_hosts'] = [$host];
        $verified['evidence']['raster_hosts'] = [$host];

        return $verified;
    }

    private function isGeoapifyLead(array $venue): bool
    {
        return ($venue['provider_authority'] ?? '') === 'geoapify-venue-worker-v1';
    }

    private function geoapifyLeadAddressVerified(array $venue, ?array $identity): bool
    {
        // A map record's name and coordinates alone cannot attest its website.
        // Require either a full visible address checked by VerifiedVenueAddress
        // or the site's own named, country-matched JSON-LD coordinates within
        // 100 metres. Neither signal comes from the map lead alone.
        return ! $this->isGeoapifyLead($venue) || isset($identity['verified_address'])
            || ($identity['publisher_geo_100m'] ?? false) === true;
    }

    private function providerEvidence(array $venue): array
    {
        if ($this->isGeoapifyLead($venue)) {
            return ['authority' => 'geoapify-venue-worker-v1', 'provider_item' => $venue['id'],
                'provider_place_id' => $venue['provider_place_id']];
        }

        return ['authority' => 'wikidata-venue-worker-v1', 'provider_item' => $venue['id'],
            'provider_url' => 'https://www.wikidata.org/wiki/'.$venue['id']];
    }

    private function identity(string $body, array $venue, string $page): ?array
    {
        preg_match_all('~<script\b[^>]*\btype\s*=\s*[\'"]application/ld\+json[\'"][^>]*>(.*?)</script\s*>~is', $body, $matches);
        $documents = [];
        foreach ($matches[1] as $json) {
            try {
                $documents[] = json_decode($json, true, 32, JSON_THROW_ON_ERROR);
            } catch (Throwable) {
                if (str_contains($json, '&quot;') || str_contains($json, '&#34;')) {
                    try {
                        $documents[] = json_decode(html_entity_decode($json, ENT_QUOTES | ENT_HTML5, 'UTF-8'),
                            true, 32, JSON_THROW_ON_ERROR);
                    } catch (Throwable) {
                        // An invalid document cannot attest venue identity.
                    }
                }
            }
        }
        $documents = [...$documents, ...app(StructuredMicrodata::class)->documents($body)];
        $names = array_values(array_unique(array_map([VerifiedVenueIdentity::class, 'name'], [$venue['name'], ...($venue['aliases'] ?? [])])));
        $countryNames = [$venue['country_code'], $venue['country_name']];
        if (class_exists(WorldLocationCatalog::class)) {
            $countryNames[] = collect(app(WorldLocationCatalog::class)->countries())->firstWhere('code', $venue['country_code'])['name'] ?? '';
        }
        if ($venue['country_code'] === 'US') {
            $countryNames = [...$countryNames, 'USA', 'United States of America'];
        }
        if ($venue['country_code'] === 'GB') {
            $countryNames[] = 'UK';
        }
        // German venue calendars commonly publish their full postal country
        // name in German. It is the same country as Wikidata's DE claim; the
        // venue name and a real locality/street (or matching coordinates) are
        // still required below before an identity can be accepted.
        if ($venue['country_code'] === 'DE') {
            $countryNames[] = 'Deutschland';
        }
        $countryNames = array_values(array_unique(array_filter(array_map([VerifiedVenueIdentity::class, 'name'], $countryNames))));
        $stack = $documents;
        while ($stack !== []) {
            $node = array_pop($stack);
            if (! is_array($node)) {
                continue;
            }
            $types = array_map(fn ($type) => is_string($type) ? preg_replace('~^https?://schema\.org/~', '', $type) : '', (array) ($node['@type'] ?? []));
            $isPlaceNode = (bool) array_intersect($types, ['Place', 'MusicVenue', 'NightClub', 'LocalBusiness', 'EntertainmentBusiness', 'PerformingArtsTheater', 'CivicStructure', 'StadiumOrArena', 'Organization'])
                || (isset($node['address']) && is_array($node['address']) && is_string($node['name'] ?? null));
            if ($isPlaceNode) {
                $rawName = is_string($node['name'] ?? null) ? trim($node['name']) : '';
                $name = $rawName !== '' ? VerifiedVenueIdentity::name($rawName) : '';
                $nameMatched = $name !== '' && (in_array($name, $names, true)
                    || in_array(VerifiedVenueIdentity::foldedName($rawName),
                        array_map([VerifiedVenueIdentity::class, 'foldedName'], $names), true)
                    || collect($names)->contains(
                    fn ($candidate) => mb_strlen($candidate) >= 5 && mb_strlen($name) >= 5 && (str_contains($name, $candidate) || str_contains($candidate, $name))
                ) || collect([$venue['name'], ...($venue['aliases'] ?? [])])->contains(
                    fn ($candidate) => is_string($candidate) && VerifiedVenueIdentity::reorderedNameMatches($rawName, $candidate)
                ));
                $address = is_array($node['address'] ?? null) ? $node['address'] : [];
                $plainAddress = is_string($node['address'] ?? null) ? trim($node['address']) : '';
                $addressLines = $plainAddress !== '' ? array_values(array_filter(array_map('trim', preg_split('/\r?\n/u', $plainAddress)))) : [];
                $country = $address['addressCountry'] ?? null;
                if (is_array($country)) {
                    $country = $country['identifier'] ?? $country['name'] ?? null;
                }
                if ($country === null && count($addressLines) >= 3) {
                    $country = $addressLines[count($addressLines) - 1];
                }
                $countryMatched = is_string($country) && trim($country) !== '' && in_array(VerifiedVenueIdentity::name($country), $countryNames, true);
                $hasBadCountry = is_string($country) && trim($country) !== '' && ! $countryMatched;
                $locality = is_string($address['addressLocality'] ?? null) ? trim($address['addressLocality']) : '';
                $street = is_string($address['streetAddress'] ?? null) ? trim($address['streetAddress']) : '';
                if ($countryMatched && count($addressLines) >= 3) {
                    $street = $street !== '' ? $street : $addressLines[0];
                    $locality = $locality !== '' ? $locality : trim(explode(',', $addressLines[count($addressLines) - 2], 2)[0]);
                }
                // Some Canadian official venue pages put the entire postal
                // address in streetAddress. Use its explicit city only when
                // a province abbreviation and full postal code corroborate
                // the boundary; never infer it from coordinates or a name.
                if ($locality === '' && $countryMatched && $venue['country_code'] === 'CA'
                    && preg_match('/,\s*([^,\d]{2,80}),\s*(?:AB|BC|MB|NB|NL|NS|NT|NU|ON|PE|QC|SK|YT)\s+[A-Z]\d[A-Z]\s?\d[A-Z]\d\s*$/iu', $street, $postal)) {
                    $locality = trim($postal[1]);
                }
                $lat = $node['geo']['latitude'] ?? null;
                $lon = $node['geo']['longitude'] ?? null;
                $hasGeo = is_numeric($lat) && is_numeric($lon) && abs((float) $lat) <= 90 && abs((float) $lon) <= 180;
                $geoMatched = $hasGeo && VerifiedVenueIdentity::distance($venue['latitude'], $venue['longitude'], (float) $lat, (float) $lon) <= 5;
                $hasBadGeo = $hasGeo && ! $geoMatched;
                // Without coordinates, a country alone cannot distinguish venues
                // with the same name in different cities. Require a real address.
                if ($nameMatched && ! $hasBadCountry && ! $hasBadGeo
                    && ($geoMatched || ($countryMatched && ($locality !== '' || $street !== '')))) {
                    $acceptedNames = array_values(array_unique([...$names, $name]));

                    return ['names' => $acceptedNames, 'name' => $rawName, 'country_code' => $venue['country_code'], 'country_names' => $countryNames,
                        'city' => $locality !== '' ? $locality : null,
                        'latitude' => $hasGeo ? (float) $lat : (float) $venue['latitude'],
                        'longitude' => $hasGeo ? (float) $lon : (float) $venue['longitude'],
                        'document_url' => $page, 'document_sha256' => hash('sha256', $body),
                        'publisher_geo_100m' => $countryMatched && $hasGeo
                            && VerifiedVenueIdentity::distance($venue['latitude'], $venue['longitude'], (float) $lat, (float) $lon) <= .1];
                }
            }
            foreach ($node as $child) {
                if (is_array($child)) {
                    $stack[] = $child;
                }
            }
        }

        return null;
    }

    private function publicLinkHost(string $url): string
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        $this->urls->validate($url, [$host]);
        if (! isset($this->publicHosts[$host])) {
            $this->resolver->resolve($host);
            $this->publicHosts[$host] = true;
        }

        return $host;
    }

    private function canonicalPage(string $url, float $deadline): array
    {
        while (microtime(true) < $deadline - .3) {
            $this->urls->validate($url, $this->canonicalHosts);
            if (parse_url($url, PHP_URL_PORT) !== null) {
                throw new RuntimeException('Canonical redirects cannot specify a port.');
            }
            try {
                return [$this->fetcher->fetch(['url' => $url, 'allowed_hosts' => $this->canonicalHosts, '_timeout' => min(6, $deadline - microtime(true))]), $url];
            } catch (SourceRedirect $redirect) {
                if ($this->canonicalHops >= 2 || strlen($redirect->location) > 2048 || preg_match('/[\x00-\x20\x7F]/', $redirect->location)) {
                    throw new RuntimeException('Canonical redirect exceeded its bounded verification policy.');
                }
                if (parse_url($redirect->location, PHP_URL_PORT) !== null) {
                    throw new RuntimeException('Canonical redirects cannot specify a port.');
                }
                $target = (string) UriResolver::resolve(new Uri($url), new Uri($redirect->location));
                if (parse_url($target, PHP_URL_SCHEME) !== 'https') {
                    throw new RuntimeException('Canonical redirect would leave HTTPS.');
                }
                $targetHost = strtolower((string) parse_url($target, PHP_URL_HOST));
                $currentHost = strtolower((string) parse_url($url, PHP_URL_HOST));
                if ($targetHost !== $currentHost && in_array($targetHost, $this->canonicalHosts, true)
                    && $this->canonicalHops === 0 && $url === $this->claimedWebsite
                    && in_array($redirect->status, [301, 308], true)) {
                    $this->canonicalHostVariantMove = ['from' => $url, 'to' => $target,
                        'status' => $redirect->status];
                }
                if (! in_array($targetHost, $this->canonicalHosts, true)) {
                    // An old official domain can permanently move to a new
                    // operator domain. Permit only its first claimed URL to
                    // make that move; a later event, image, temporary or
                    // second off-host redirect never inherits this authority.
                    if ($this->canonicalHops !== 0 || $this->officialHostMove !== null
                        || $url !== $this->claimedWebsite || ! in_array($redirect->status, [301, 308], true)) {
                        throw new RuntimeException('Canonical redirect leaves the claimed official host.');
                    }
                    $this->urls->validate($target, [$targetHost]);
                    $this->resolver->resolve($targetHost);
                    $this->officialHostMove = ['from' => $url, 'to' => $target,
                        'status' => $redirect->status];
                    $this->canonicalHosts = array_values(array_unique([$targetHost,
                        str_starts_with($targetHost, 'www.') ? substr($targetHost, 4) : 'www.'.$targetHost]));
                }
                $this->urls->validate($target, $this->canonicalHosts);
                if (parse_url($target, PHP_URL_PORT) !== null) {
                    throw new RuntimeException('Canonical redirects cannot specify a port.');
                }
                $this->canonicalHops++;
                $url = $target;
            }
        }

        throw new RuntimeException('Canonical verification exhausted its time budget.');
    }

    private function calendarLinks(string $body, string $page, string $host): array
    {
        $candidates = [];
        // HTML permits either attribute order. Inspect each link tag so an
        // official iCalendar feed remains discoverable when href precedes type.
        preg_match_all('~<link\b[^>]*>~is', $body, $linkTags);
        foreach ($linkTags[0] as $tag) {
            if (! preg_match('~\btype\s*=\s*[\'"]text/calendar[\'"]~i', $tag)
                || ! preg_match('~\bhref\s*=\s*[\'"]([^\'"]+)[\'"]~i', $tag, $href)) {
                continue;
            }
            $candidates[] = $href[1];
        }
        // Read href attributes independently. Venue sites often nest thumbnail
        // links inside summary blocks, so matching whole <a>...</a> elements
        // can swallow the calendar index and all but the first event link.
        preg_match_all('~<a\b[^>]*\bhref\s*=\s*[\'"]([^\'"]+)[\'"]~is', $body, $matches);
        foreach ($matches[1] as $href) {
            if (! preg_match('/event|eventi|evenement|calendar|programme|program|programmazione|concert|show|coming-soon|coming-events|agenda|diary|whats-on|lineup|gig|evenemang|spielplan|repertoar|repertuar|kalendarium|spektakle|wydarzenia|programmation|spectacles|pieces|programacion|cartelera|programacao|espetaculos|veranstaltungen|konzerte|termine|voorstellingen|\.ics(?:\?|$)/i', $href)) {
                continue;
            }
            $candidates[] = $href;
        }
        $hubs = [];
        $details = [];
        foreach ($candidates as $href) {
            try {
                $decoded = html_entity_decode($href, ENT_QUOTES | ENT_HTML5, 'UTF-8');
                if (str_starts_with($decoded, '#')) {
                    continue;
                }
                $decoded = preg_replace('~^webcal://~i', 'https://', $decoded);
                $url = (string) UriResolver::resolve(new Uri($page), new Uri($decoded));
                $url = $this->urls->validate($url, [$host]);
                if (strtok($url, '#') === strtok($page, '#')) {
                    continue;
                }
                $path = (string) parse_url($url, PHP_URL_PATH);
                if (preg_match(self::INDEX_PATH, $path)) {
                    $hubs[] = $url;
                } else {
                    $details[] = $url;
                    // Squarespace venue homepages often link straight to
                    // /gigs/<show> without a navigation link to /gigs. Probe
                    // the same-host calendar before spending the bounded
                    // budget on whichever individual shows happen to appear
                    // first. The calendar and its rows still pass the usual
                    // independent identity and event verification gates.
                    if (preg_match('~^(/gigs)/[^/]+/?$~iD', $path, $index)) {
                        $hubs[] = 'https://'.$host.$index[1];
                    }
                }
            } catch (Throwable) {
                continue;
            }
        }

        return array_slice(array_values(array_unique([...$hubs, ...$details])), 0, 8);
    }

    /** Inspect one explicit same-host contact page when the landing page lacks place data. */
    private function identityLinks(string $body, string $page, string $host, array $venue = []): array
    {
        preg_match_all('~<a\b[^>]*\bhref\s*=\s*[\'\"]([^\'\"]+)[\'\"]~is', $body, $matches);
        $venueNames = array_values(array_filter(array_map([VerifiedVenueIdentity::class, 'name'],
            [$venue['name'] ?? '', ...($venue['aliases'] ?? [])]), static fn ($name) => mb_strlen($name) >= 8));
        $foldedVenueNames = array_values(array_filter(array_map([VerifiedVenueIdentity::class, 'foldedName'],
            [$venue['name'] ?? '', ...($venue['aliases'] ?? [])]), static fn ($name) => mb_strlen($name) >= 8));
        $namedVenuePage = null;
        $contact = null;
        $help = null;
        $about = null;
        foreach ($matches[1] as $href) {
            try {
                $url = (string) UriResolver::resolve(new Uri($page), new Uri(html_entity_decode($href, ENT_QUOTES | ENT_HTML5, 'UTF-8')));
                $url = $this->urls->validate($url, [$host]);
                $path = (string) parse_url($url, PHP_URL_PATH);
                $segments = array_values(array_filter(explode('/', trim($path, '/')), static fn ($part) => $part !== ''));
                if ($url === $page || count($segments) < 1 || count($segments) > 3
                    || parse_url($url, PHP_URL_QUERY) !== null) {
                    continue;
                }
                $slug = strtolower(end($segments));
                if (in_array($slug, ['contact', 'contact-us', 'kontakt', 'kontakt-und-team',
                    'kontakta-oss', 'contacto', 'contato', 'contatti', 'contactos',
                    'nous-contacter', 'contactez-nous', 'impressum', 'informations',
                    'location', 'directions', 'your-visit', 'find-us', 'finding-us',
                    'getting-here', 'how-to-find-us', 'visit-us', 'localizacao',
                    'como-chegar', 'endereco', 'ubicacion', 'como-llegar',
                    'acces', 'acesso', 'aanfahrt'], true)) {
                    $contact ??= $url;
                }
                // A generic FAQ often precedes the actual address page in a
                // site's navigation. Keep it as a fallback instead of spending
                // the one identity-page probe before the stronger contact link.
                if (in_array($slug, ['faq', 'faqs', 'faq-contact', 'faq-kontakt'], true)) {
                    $help ??= $url;
                }
                // Some official sites label their address page with the exact
                // venue name. This only adds a same-host page to inspect; its
                // visible address still needs independent corroboration.
                $decodedSlug = rawurldecode($slug);
                if (in_array(VerifiedVenueIdentity::name($decodedSlug), $venueNames, true)
                    || in_array(VerifiedVenueIdentity::foldedName($decodedSlug), $foldedVenueNames, true)) {
                    $namedVenuePage ??= $url;
                }
                if (in_array($slug, ['about', 'about-us'], true)) {
                    $about ??= $url;
                }
            } catch (Throwable) {
                continue;
            }
        }

        if ($namedVenuePage !== null) {
            return [$namedVenuePage];
        }
        if ($contact !== null) {
            return [$contact];
        }
        if ($help !== null) {
            return [$help];
        }

        return $about === null ? [] : [$about];
    }
}
