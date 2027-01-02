<?php

namespace App\Services\EventSources;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Throwable;

class VenueCalendarDiscovery
{
    public const HEALTH_KEY = 'events:calendar-discovery:health';

    private const CURSOR_KEY = 'events:calendar-discovery:cursor:v1';

    private const QUEUE_KEY = 'events:calendar-discovery:pending:v1';

    private const BACKOFF_KEY = 'events:calendar-discovery:provider-retry-after';

    private const FRESH_TURN_KEY = 'events:calendar-discovery:fresh-turn:v1';

    // A provider batch returns at most 25 venues. Leave that much room in
    // the pending queue while still giving new markets their alternate turn.
    private const FRESH_QUEUE_MAX_BEFORE_BATCH = 125;

    // Recheck incomplete-calendar holds after exact www/bare-host detail URLs
    // and zero-offset venue times became verifiable. Retries remain bounded
    // by the daily host quota and run only once per held host.
    private const VERIFIER_REVISION = 27;

    // Exact whole-word street abbreviations can corroborate official
    // addresses without weakening house, postcode, city or coordinate proof.
    // Recheck prior identity holds once within the normal daily host cap.
    private const IDENTITY_VERIFIER_REVISION = 23;

    // Exact venue-name headings on an operator page now allow the existing
    // independent full-address proof. Retry old publisher-name holds once.
    private const PUBLISHER_HEADING_REVISION = 31;

    // Old, permanently moved official websites get one review under the
    // strict moved-host address gate and the ordinary daily host budget.
    private const OFFICIAL_HOST_MOVE_REVISION = 32;

    // Revisit only hosts whose official microdata previously crashed on a
    // repeated scalar property. This is a parser repair, not weaker evidence.
    private const REPEATED_MICRODATA_REVISION = 33;

    // An exact official venue-page slug can omit accents from the venue name.
    // Revisit prior publisher-name holds only when the claimed name has them.
    private const FOLDED_VENUE_PAGE_REVISION = 34;

    // Recheck only theater/theatre publisher-name holds after the spelling
    // proof became usable with the same independent full-address gate.
    private const THEATER_SPELLING_REVISION = 35;

    // A venue without a future announcement today may publish one later.
    // Revisit that exact held cohort sparingly, never ahead of fresh markets.
    private const EMPTY_CALENDAR_RECHECK_DAYS = 14;

    // An exact, independently named map result can replace an unnamed reverse
    // street on an official contact page. Recheck only old street holds once.
    private const VENUE_ADDRESS_PAGE_REVISION = 29;

    // Preserve the PT/BR street variants while also allowing one bounded
    // retry for their previously held unnamed reverse street results.
    private const PORTUGUESE_STREET_REVISION = 30;

    // Wikidata's English full-text search misses venues whose labels and
    // descriptions are written only in local languages. Exact P31 searches
    // provide a bounded second discovery lane; the normal identity and event
    // verification gates still decide whether a source is admitted.
    private const VENUE_SEARCH_TYPES = [
        'Q24354', 'Q1060829', 'Q18674739', 'Q483110',
        'Q8719053', // Music venue
        'Q622425', // Nightclub
        'Q1329623', // Cultural centre
        'Q641226', // Arena
        'Q153562', // Opera house
    ];

    // English Wikidata names can differ completely from a venue's own
    // local-language brand. Request a small, country-relevant label set in
    // the same bounded entity batch; the independent on-site identity and
    // physical address checks still decide whether a site is admitted.
    private const LOCAL_LABEL_LANGUAGES = [
        'PL' => ['pl'], 'DE' => ['de'], 'AT' => ['de'], 'CH' => ['de', 'fr', 'it'],
        'FR' => ['fr'], 'BE' => ['nl', 'fr'], 'NL' => ['nl'], 'IT' => ['it'],
        'ES' => ['es'], 'PT' => ['pt'], 'BR' => ['pt'], 'MX' => ['es'],
        'AR' => ['es'], 'CL' => ['es'], 'CO' => ['es'], 'PE' => ['es'],
        'HU' => ['hu'], 'RO' => ['ro'], 'TR' => ['tr'], 'GR' => ['el'],
        'CZ' => ['cs'], 'SK' => ['sk'], 'SI' => ['sl'], 'HR' => ['hr'],
        'RS' => ['sr'], 'SE' => ['sv'], 'NO' => ['no'], 'DK' => ['da'],
        'FI' => ['fi'], 'EE' => ['et'], 'LV' => ['lv'], 'LT' => ['lt'],
        'UA' => ['uk'], 'RU' => ['ru'], 'JP' => ['ja'], 'CN' => ['zh'],
        'TW' => ['zh'], 'KR' => ['ko'], 'TH' => ['th'], 'VN' => ['vi'],
        'ID' => ['id'], 'MY' => ['ms'], 'PH' => ['tl'], 'IN' => ['hi'],
        'BD' => ['bn'], 'PK' => ['ur'], 'AE' => ['ar'], 'SA' => ['ar'],
        'EG' => ['ar'], 'MA' => ['ar', 'fr'], 'IL' => ['he'], 'KE' => ['sw'],
        'TZ' => ['sw'],
    ];

    private ?bool $stateTableExists = null;

    public function __construct(private VenueCalendarVerifier $verifier, private DiscoveredSourceTrust $trust,
        private AnnouncedEventImporter $importer, private SourceHostCoverage $hostCoverage,
        private GeoapifyVenueLeads $geoapifyLeads) {}

    public function run(int $maximum = 2, int $seconds = 30, ?string $retryHost = null): array
    {
        $maximum = max(1, min(10, $maximum, (int) config('event_discovery.candidates_per_run', 8)));
        $seconds = max(1, min(45, $seconds, (int) config('event_discovery.max_seconds', 45)));
        $deadline = microtime(true) + $seconds;
        $report = ['status' => 'completed', 'at' => now()->toIso8601String(), 'attempted' => 0, 'verified_sources' => 0, 'events_imported' => 0,
            'held_for_review' => 0, 'already_known_hosts' => 0, 'provider_batches' => 0,
            'geoapify_leads_queued' => 0, 'paid_api_requests' => 0, 'errors' => []];
        if (! config('event_discovery.enabled', true)) {
            return [...$report, 'status' => 'disabled'];
        }
        // The five-minute single-worker schedule bounds request rate. Leave
        // enough daily headroom for the evening UTC hours while preserving a
        // hard host ceiling and the provider's 429/503 backoff behavior.
        $limit = min(650, max(1, (int) config('event_discovery.daily_host_limit', 650)));
        $queue = (array) $this->stateGet(self::QUEUE_KEY, []);
        if ($retryHost !== null) {
            $matches = DB::table('venue_calendar_candidates')->where('host', $retryHost)->limit(2)->get();
            if ($matches->count() > 1) {
                return [...$report, 'status' => 'host_ambiguous'];
            }
            $row = $matches->first();
            $venue = $row ? $this->storedVenue($row) : null;
            $priorEvidence = json_decode((string) ($row->provider_evidence ?? ''), true);
            $priorRevision = is_array($priorEvidence) ? (int) ($priorEvidence['verifier_revision'] ?? 0) : 0;
            if (! $row || $row->status !== 'needs_review' || ! $venue
                || ! $this->revisitableReason((string) $row->review_reason)
                || ($priorRevision >= $this->verifierRevision($venue, $row)
                    && ! $this->dueEmptyCalendarRecheck($row))) {
                return [...$report, 'status' => 'host_not_retryable'];
            }
            // Use the ordinary candidate verifier, publication, quota and
            // review path. Preserve the existing discovery queue after it.
            $queue = [$venue, ...$queue];
        }
        // Reserve alternate empty-queue runs for new official venues. A large
        // older review backlog must not starve worldwide source discovery.
        $turn = (int) $this->stateGet(self::FRESH_TURN_KEY, 0);
        $this->statePut(self::FRESH_TURN_KEY, $turn + 1);
        // A sparse, independent map lead lane samples GH/NG every two hours.
        // It enters the ordinary durable candidate queue and cannot publish
        // without the official-site identity and future-calendar verifier.
        if ($retryHost === null && $turn % 24 === 0 && count($queue) <= 150
            && DB::table('venue_calendar_candidates')->whereDate('attempted_at', now()->toDateString())->count() < $limit) {
            $leads = $this->geoapifyLeads->batch($deadline);
            if ($leads !== []) {
                $queue = [$leads[0], ...$queue, ...array_slice($leads, 1)];
                $this->statePut(self::QUEUE_KEY, $queue);
                $report['geoapify_leads_queued'] = count($leads);
            }
        }
        $preferFresh = $queue === [] && $turn % 2 === 1
            && (int) $this->stateGet(self::BACKOFF_KEY, 0) <= now()->getTimestamp();
        // The general review queue can hold hundreds of calendar failures
        // ahead of old, permanently moved official websites. Give one in
        // four normal turns a single moved-host candidate, still subject to
        // the same daily reservation, independent address proof and verifier.
        $movedQueued = false;
        $microdataQueued = false;
        $emptyCalendarQueued = false;
        if ($retryHost === null && $turn % 8 === 5
            && DB::table('venue_calendar_candidates')->whereDate('attempted_at', now()->toDateString())->count() < $limit) {
            $microdata = $this->repeatedMicrodataRetryBatch(1);
            if ($microdata !== []) {
                $queue = [...$microdata, ...$queue];
                $this->statePut(self::QUEUE_KEY, $queue);
                $microdataQueued = true;
                $preferFresh = false;
            }
        }
        if ($retryHost === null && $turn % 4 === 3
            && DB::table('venue_calendar_candidates')->whereDate('attempted_at', now()->toDateString())->count() < $limit) {
            $moved = $this->movedHostRetryBatch(1);
            if ($moved !== []) {
                $queue = [...$moved, ...$queue];
                $this->statePut(self::QUEUE_KEY, $queue);
                $movedQueued = true;
                $preferFresh = false;
            }
        }
        if ($retryHost === null && $turn % 8 === 1
            && DB::table('venue_calendar_candidates')->whereDate('attempted_at', now()->toDateString())->count() < $limit) {
            $heldCalendar = $this->emptyCalendarRecheckBatch(1);
            if ($heldCalendar !== []) {
                $queue = [...$heldCalendar, ...$queue];
                $this->statePut(self::QUEUE_KEY, $queue);
                $emptyCalendarQueued = true;
                $preferFresh = false;
            }
        }
        // Reserve every other bounded run for one new market search even when
        // a prior market left a large venue queue. Probe one fresh candidate
        // first, then preserve the existing queue in its original order.
        if ($retryHost === null && $queue !== [] && count($queue) <= self::FRESH_QUEUE_MAX_BEFORE_BATCH && $turn % 2 === 0
            && DB::table('venue_calendar_candidates')->whereDate('attempted_at', now()->toDateString())->count() < $limit
            && (int) $this->stateGet(self::BACKOFF_KEY, 0) <= now()->getTimestamp()) {
            try {
                $fresh = $this->providerBatch($deadline);
                $report['provider_batches']++;
                if ($fresh !== []) {
                    $first = array_shift($fresh);
                    $queue = [$first, ...$queue, ...$fresh];
                    $this->statePut(self::QUEUE_KEY, $queue);
                }
            } catch (Throwable $exception) {
                // This opportunistic search must not fail an otherwise
                // successful queued-candidate run. Keep the failure visible
                // in health while the normal empty-queue path handles backoff.
                $report['fresh_provider_error'] = class_basename($exception);
            }
        }
        // Revisit one older official site on alternate runs even when the
        // fresh-country queue never becomes empty. Alternate identity holds
        // with incomplete calendar holds so parser improvements reach both.
        if ($retryHost === null && $queue !== [] && $turn % 2 === 1 && ! $movedQueued && ! $microdataQueued && ! $emptyCalendarQueued
            && DB::table('venue_calendar_candidates')->whereDate('attempted_at', now()->toDateString())->count() < $limit) {
            $reviewRetry = $this->staleProbeBatch(1);
            if ($reviewRetry === []) {
                $reviewRetry = $this->identityRetryBatch(1, $turn % 4 === 1);
            }
            if ($reviewRetry !== []) {
                $queue = [...$reviewRetry, ...$queue];
                $this->statePut(self::QUEUE_KEY, $queue);
            }
        }
        while ($report['attempted'] < $maximum && microtime(true) < $deadline - .5) {
            if (DB::table('venue_calendar_candidates')->whereDate('attempted_at', now()->toDateString())->count() >= $limit) {
                $report['status'] = 'daily_quota_reached';
                break;
            }
            if ($queue === [] && ! $preferFresh) {
                // A process can stop after reserving a host but before saving
                // its result. Recheck that host after a full day, subject to
                // the same daily quota and verification as a new candidate.
                $queue = $this->staleProbeBatch(min(1, $maximum - $report['attempted']));
                if ($queue !== []) {
                    $this->statePut(self::QUEUE_KEY, $queue);
                }
            }
            if ($queue === [] && ! $preferFresh) {
                // Transient host failures must get a bounded second chance.
                // A moving provider cursor otherwise never revisits them.
                $queue = $this->transientRetryBatch(min(2, $maximum - $report['attempted']));
                if ($queue !== []) {
                    $this->statePut(self::QUEUE_KEY, $queue);
                }
            }
            if ($queue === [] && ! $preferFresh && $turn % 8 === 1) {
                $queue = $this->emptyCalendarRecheckBatch(1);
                if ($queue !== []) {
                    $this->statePut(self::QUEUE_KEY, $queue);
                }
            }
            if ($queue === [] && ! $preferFresh) {
                // A verifier improvement must revisit older identity and calendar
                // link rejections once, without turning review into an infinite loop.
                // Otherwise previously discovered official venues stay permanently
                // excluded even when their on-site evidence now passes review.
                $queue = $this->identityRetryBatch($maximum - $report['attempted']);
                if ($queue !== []) {
                    $this->statePut(self::QUEUE_KEY, $queue);
                }
            }
            if ($queue === []) {
                if ($report['provider_batches'] >= 1) {
                    break;
                }
                $retryAfter = (int) $this->stateGet(self::BACKOFF_KEY, 0);
                if ($retryAfter > now()->getTimestamp()) {
                    $report['status'] = 'provider_backoff';
                    $report['next_provider_attempt_at'] = date('c', $retryAfter);
                    break;
                }
                try {
                    $queue = $this->providerBatch($deadline);
                    $report['provider_batches']++;
                } catch (Throwable $exception) {
                    $retryAfter = (int) $this->stateGet(self::BACKOFF_KEY, 0);
                    if ($retryAfter > now()->getTimestamp()) {
                        $report['status'] = 'provider_backoff';
                        $report['next_provider_attempt_at'] = date('c', $retryAfter);
                    } else {
                        $report['status'] = 'provider_unavailable';
                        $report['errors'][] = 'Provider '.class_basename($exception);
                    }
                    break;
                }
                $this->statePut(self::QUEUE_KEY, $queue);
                if ($queue === []) {
                    break;
                }
            }
            $venue = array_shift($queue);
            $this->statePut(self::QUEUE_KEY, $queue);
            $host = strtolower((string) parse_url($venue['website'], PHP_URL_HOST));
            $hostKey = preg_replace('/^www\./', '', $host);
            $claims = $this->hostCoverage->reservedVenueClaims();
            $claim = SourceHostCoverage::websiteClaim($venue['website']);
            $claimPath = rtrim((string) parse_url($venue['website'], PHP_URL_PATH), '/');
            // A shared operator host can contain separate official venue
            // pages. Require a venue-specific path and still demand the full
            // independent identity, address and future-event proof. A root
            // claim on an already registered host remains ambiguous.
            $known = isset($claims['provider_items'][$venue['id']])
                || ($claim !== null && isset($claims['websites'][$claim]))
                || ($claimPath === '' && isset($this->hostCoverage->reservedHosts()[$hostKey]));
            $previous = DB::table('venue_calendar_candidates')->where('host', $hostKey)
                ->where('provider_item', $venue['id'])->first();
            $transient = $previous && $previous->status === 'needs_review'
                && $this->isTransientReason((string) $previous->review_reason)
                && $previous->attempted_at < now()->subDay()->toDateTimeString();
            $abandonedProbe = $previous && $previous->status === 'probing'
                && $previous->attempted_at < now()->subDay()->toDateTimeString();
            $targetRevision = $this->verifierRevision($venue, $previous);
            $revisionRetry = $previous && $previous->status === 'needs_review'
                && $this->revisitableReason((string) $previous->review_reason)
                && (int) (json_decode((string) $previous->provider_evidence, true)['verifier_revision'] ?? 0) < $targetRevision;
            $calendarRecheck = $previous && $previous->status === 'needs_review'
                && $this->dueEmptyCalendarRecheck($previous);
            $oldIdentityRetry = $revisionRetry
                && str_starts_with((string) $previous->review_reason, 'Structured venue name, country and coordinates');
            // The durable pending queue can contain pre-upgrade English-only
            // entries. Enrich each once before its first official-site probe.
            if (! $known && ($oldIdentityRetry || ! $previous)
                && ($venue['local_aliases_checked'] ?? false) !== true
                && (self::LOCAL_LABEL_LANGUAGES[$venue['country_code']] ?? []) !== []) {
                try {
                    $languages = array_values(array_unique(['en', ...self::LOCAL_LABEL_LANGUAGES[$venue['country_code']]]));
                    $details = $this->api(['action' => 'wbgetentities', 'ids' => $venue['id'],
                        'props' => 'labels|aliases', 'languages' => implode('|', $languages), 'languagefallback' => 1], $deadline);
                    $entity = $details['entities'][$venue['id']] ?? null;
                    if (! is_array($entity)) {
                        throw new RuntimeException('Stored venue aliases could not be rechecked.');
                    }
                    $venue['aliases'] = $this->entityAliases($entity, $venue['country_code'], $venue['name']);
                    $venue['local_aliases_checked'] = true;
                } catch (Throwable $exception) {
                    // A provider failure must not stamp or consume the held
                    // identity candidate. Keep it for a later bounded run.
                    $this->statePut(self::QUEUE_KEY, [$venue, ...$queue]);
                    $report['status'] = 'provider_unavailable';
                    $report['errors'][] = 'Alias provider '.class_basename($exception);
                    break;
                }
            }
            if ($known && ($revisionRetry || $calendarRecheck || $abandonedProbe)) {
                DB::table('venue_calendar_candidates')->where('id', $previous->id)->update([
                    'status' => 'needs_review', 'review_reason' => 'Official host is already registered as an event source.', 'updated_at' => now(),
                ]);
            }
            if ($known || ($previous && ! $transient && ! $revisionRetry && ! $calendarRecheck && ! $abandonedProbe)) {
                $report['already_known_hosts']++;

                continue;
            }
            // Reservation precedes all host probes, so failures and crashes still consume the quota.
            $attributes = ['provider_item' => $venue['id'], 'official_url' => $venue['website'], 'country_code' => $venue['country_code'], 'status' => 'probing',
                'attempted_at' => now(), 'provider_evidence' => json_encode([...$venue, 'verifier_revision' => $targetRevision], JSON_THROW_ON_ERROR), 'review_reason' => null, 'updated_at' => now()];
            if ($transient || $revisionRetry || $calendarRecheck || $abandonedProbe) {
                $candidate = $previous->id;
                DB::table('venue_calendar_candidates')->where('id', $candidate)->update($attributes);
            } else {
                $candidate = DB::table('venue_calendar_candidates')->insertGetId(['host' => $hostKey ?: 'invalid-'.hash('sha256', $venue['website']), ...$attributes, 'created_at' => now()]);
            }
            $report['attempted']++;
            try {
                $remainingCandidates = $maximum - $report['attempted'] + 1;
                $candidateDeadline = min($deadline, microtime(true) + ($deadline - microtime(true)) / $remainingCandidates);
                $result = $this->verifier->verify($venue, $candidateDeadline);
                $definition = $result['definition'];
                $evidence = $result['evidence'];
                $key = 'venue-'.strtolower($venue['id']).'-'.substr(hash('sha256', $host), 0, 8);
                // Static definitions always win and never become worker-mutable records.
                if (is_array(config('event_sources.sources.'.$key))) {
                    throw new RuntimeException('A static source already owns this identifier.');
                }
                $sourceId = DB::transaction(function () use ($key, $definition, $evidence): int {
                    return DB::table('event_sources')->insertGetId(['key' => $key, 'name' => $definition['name'], 'url' => $definition['url'], 'format' => $definition['format'],
                        'enabled' => true, 'is_official' => true, 'auto_publish' => true, 'verified_at' => now(), 'discovery_status' => 'verified',
                        'discovery_definition' => json_encode($definition, JSON_THROW_ON_ERROR), 'verification_evidence' => json_encode($evidence, JSON_THROW_ON_ERROR),
                        'discovery_signature' => $this->trust->signature($definition, $evidence), 'created_at' => now(), 'updated_at' => now()]);
                });
                $import = $this->importer->import($key, $result['rows']);
                $created = $import['created'];
                DB::table('venue_calendar_candidates')->where('id', $candidate)->update(['status' => 'verified', 'verification_evidence' => json_encode($evidence, JSON_THROW_ON_ERROR),
                    'event_source_id' => $sourceId, 'events_imported' => $created,
                    'review_reason' => $import['errors'] !== [] ? 'Some announcements require review.'
                        : (($evidence['optional_link_reviews'] ?? []) !== [] ? 'Some optional announcement links need review.' : null),
                    'updated_at' => now()]);
                $report['verified_sources']++;
                $report['events_imported'] += $created;
            } catch (Throwable $exception) {
                $reason = $exception instanceof QueryException ? 'A database write could not complete.' : mb_substr($exception->getMessage(), 0, 400);
                DB::table('venue_calendar_candidates')->where('id', $candidate)->update(['status' => 'needs_review', 'review_reason' => $reason, 'updated_at' => now()]);
                $report['held_for_review']++;
            }
        }
        $report['hosts_attempted_today'] = DB::table('venue_calendar_candidates')->whereDate('attempted_at', now()->toDateString())->count();
        $report['new_verified_sources_today'] = DB::table('venue_calendar_candidates')->whereDate('attempted_at', now()->toDateString())->where('status', 'verified')->count();
        $report['events_imported_today'] = (int) DB::table('venue_calendar_candidates')->whereDate('attempted_at', now()->toDateString())->sum('events_imported');
        $report['queued_candidates'] = count($queue);
        $cursor = (array) $this->stateGet(self::CURSOR_KEY, []);
        $report['markets_configured'] = count((array) config('event_discovery.countries', []));
        $report['markets_sampled'] = count((array) ($cursor['offsets'] ?? []));
        Cache::forever(self::HEALTH_KEY, $report);

        return $report;
    }

    private function verifierRevision(array $venue, ?object $previous = null): int
    {
        if ($previous && (string) $previous->review_reason === 'Only arrays and Traversables can be unpacked') {
            return self::REPEATED_MICRODATA_REVISION;
        }
        if ($previous && (string) $previous->review_reason === 'Canonical redirect leaves the claimed official host.') {
            return self::OFFICIAL_HOST_MOVE_REVISION;
        }
        if ($previous && str_contains((string) $previous->review_reason, 'publisher_name')
            && preg_match('/theat(?:er|re)/i', (string) ($venue['name'] ?? ''))) {
            return self::THEATER_SPELLING_REVISION;
        }
        if ($previous && str_contains((string) $previous->review_reason, 'publisher_name')
            && $this->foldedVenueNameChanges($venue)) {
            return self::FOLDED_VENUE_PAGE_REVISION;
        }
        if ($previous && str_starts_with((string) $previous->review_reason, 'Structured venue name, country and coordinates')
            && str_contains((string) $previous->review_reason, 'address_field_mismatch_street')) {
            return in_array($venue['country_code'] ?? null, ['PT', 'BR'], true)
                ? self::PORTUGUESE_STREET_REVISION : self::VENUE_ADDRESS_PAGE_REVISION;
        }
        if ($previous && str_contains((string) $previous->review_reason, 'publisher_name')) {
            return self::PUBLISHER_HEADING_REVISION;
        }
        if ($previous && $previous->review_reason !== 'No complete, upcoming venue-bound Event announcements were verified.') {
            return self::IDENTITY_VERIFIER_REVISION;
        }

        return self::VERIFIER_REVISION;
    }

    private function foldedVenueNameChanges(array $venue): bool
    {
        $name = $venue['name'] ?? null;

        return is_string($name) && mb_strlen(VerifiedVenueIdentity::name($name)) >= 8
            && VerifiedVenueIdentity::foldedName($name) !== VerifiedVenueIdentity::name($name);
    }

    private function dueEmptyCalendarRecheck(object $row): bool
    {
        return $row->review_reason === 'No complete, upcoming venue-bound Event announcements were verified.'
            && $row->attempted_at < now()->subDays(self::EMPTY_CALENDAR_RECHECK_DAYS)->toDateTimeString();
    }

    private function emptyCalendarRecheckBatch(int $maximum): array
    {
        if ($maximum < 1) {
            return [];
        }
        $rows = DB::table('venue_calendar_candidates')->where('status', 'needs_review')
            ->where('review_reason', 'No complete, upcoming venue-bound Event announcements were verified.')
            ->where('attempted_at', '<', now()->subDays(self::EMPTY_CALENDAR_RECHECK_DAYS)->toDateTimeString())
            ->orderBy('attempted_at')->limit(min(10, $maximum))->get();
        $venues = [];
        foreach ($rows as $row) {
            $venue = $this->storedVenue($row);
            if ($venue !== null) {
                $venues[] = $venue;
            }
        }

        return $venues;
    }

    private function identityRetryBatch(int $maximum, bool $identityOnly = false): array
    {
        $rows = DB::table('venue_calendar_candidates')
            ->where('status', 'needs_review')
            ->where(function ($query) use ($identityOnly) {
                $query->where(function ($identity) {
                    $identity->where('review_reason', 'like', 'Structured venue name, country and coordinates%')
                        ->where('provider_evidence', 'not like', '%"verifier_revision":'.self::FOLDED_VENUE_PAGE_REVISION.'%')
                        ->where('provider_evidence', 'not like', '%"verifier_revision":'.self::THEATER_SPELLING_REVISION.'%')
                        ->where(function ($revision) {
                            $revision->where(function ($street) {
                                $street->where('review_reason', 'like', '%address_field_mismatch_street%')
                                    ->where(function ($country) {
                                        $country->where(function ($portuguese) {
                                            $portuguese->whereIn('country_code', ['PT', 'BR'])
                                                ->where('provider_evidence', 'not like', '%"verifier_revision":'.self::PORTUGUESE_STREET_REVISION.'%');
                                        })->orWhere(function ($other) {
                                            $other->whereNotIn('country_code', ['PT', 'BR'])
                                                ->where('provider_evidence', 'not like', '%"verifier_revision":'.self::VENUE_ADDRESS_PAGE_REVISION.'%');
                                        });
                                    });
                            })->orWhere(function ($other) {
                                $other->where('review_reason', 'not like', '%address_field_mismatch_street%')
                                    ->where(function ($held) {
                                        $held->where(function ($publisher) {
                                            $publisher->where('review_reason', 'like', '%publisher_name%')
                                                ->where('provider_evidence', 'not like', '%"verifier_revision":'.self::PUBLISHER_HEADING_REVISION.'%');
                                        })->orWhere(function ($otherIdentity) {
                                            $otherIdentity->where('review_reason', 'not like', '%publisher_name%')
                                                ->where('provider_evidence', 'not like', '%"verifier_revision":'.self::IDENTITY_VERIFIER_REVISION.'%');
                                        });
                                    });
                            })->orWhere(function ($folded) {
                                $folded->where('review_reason', 'like', '%publisher_name%')
                                    ->whereRaw("length(CAST(json_extract(provider_evidence, '$.name') AS BLOB)) > length(json_extract(provider_evidence, '$.name'))");
                            });
                        })
                        // Give new candidates a full day before one recheck;
                        // old revision 18 identity holds are eligible too.
                        ->where('attempted_at', '<', now()->subDay()->toDateTimeString());
                });
                if (! $identityOnly) {
                    $query->orWhere(function ($calendar) {
                        $calendar->where('review_reason', 'No complete, upcoming venue-bound Event announcements were verified.')
                            ->where('provider_evidence', 'not like', '%"verifier_revision":'.self::VERIFIER_REVISION.'%');
                    })->orWhere(function ($stalePath) {
                        $stalePath->where(function ($reason) {
                            $reason->where('review_reason', 'like', 'Source returned HTTP 404%')
                                ->orWhere('review_reason', 'like', 'Source returned HTTP 410%');
                        })->where('provider_evidence', 'not like', '%"verifier_revision":'.self::IDENTITY_VERIFIER_REVISION.'%')
                            ->where('provider_evidence', 'not like', '%"verifier_revision":13%')
                            ->where('provider_evidence', 'not like', '%"verifier_revision":15%')
                            ->where('provider_evidence', 'not like', '%"verifier_revision":'.self::VERIFIER_REVISION.'%');
                    })->orWhere(function ($hostMove) {
                        $hostMove->where('review_reason', 'Canonical redirect leaves the claimed official host.')
                            ->where('attempted_at', '<', now()->subDay()->toDateTimeString())
                            ->where('provider_evidence', 'not like', '%"verifier_revision":'.self::OFFICIAL_HOST_MOVE_REVISION.'%');
                    });
                }
                $query->orWhere(function ($theater) {
                    $theater->where('review_reason', 'like', '%publisher_name%')
                        ->where('attempted_at', '<', now()->subDay()->toDateTimeString())
                        ->where('provider_evidence', 'not like', '%"verifier_revision":'.self::THEATER_SPELLING_REVISION.'%')
                        ->whereRaw("(lower(json_extract(provider_evidence, '$.name')) like '%theater%' or lower(json_extract(provider_evidence, '$.name')) like '%theatre%')");
                });
            })
            // Existing calendar and stale-path retries remain first. Among
            // identity holds, try exact address mismatches before generic
            // name/deadline holds: only those can benefit from the new
            // independently named forward venue lookup.
            ->when(! $identityOnly, fn ($query) => $query
                // Check recently observed French calendar holds first, while
                // the ordinary quota and alternate fresh-market turn still apply.
                ->orderByRaw("CASE WHEN country_code = 'FR' AND review_reason = 'No complete, upcoming venue-bound Event announcements were verified.' THEN 0 WHEN review_reason = 'No complete, upcoming venue-bound Event announcements were verified.' THEN 1 WHEN review_reason LIKE 'Source returned HTTP 404%' OR review_reason LIKE 'Source returned HTTP 410%' OR review_reason = 'Canonical redirect leaves the claimed official host.' THEN 2 WHEN review_reason LIKE '%address_field_mismatch_postcode%' OR review_reason LIKE '%address_field_mismatch_street%' OR review_reason LIKE '%street_or_number%' THEN 3 WHEN country_code = 'DE' AND review_reason LIKE 'Structured venue name%' THEN 4 ELSE 5 END")
                ->orderByRaw("CASE WHEN country_code = 'FR' AND review_reason = 'No complete, upcoming venue-bound Event announcements were verified.' THEN attempted_at END DESC"))
            ->when($identityOnly, fn ($query) => $query->orderByRaw("CASE WHEN review_reason LIKE '%address_field_mismatch_postcode%' OR review_reason LIKE '%address_field_mismatch_street%' OR review_reason LIKE '%street_or_number%' THEN 0 ELSE 1 END"))
            ->orderByDesc('id')->limit(50)->get();
        $venues = [];
        foreach ($rows as $row) {
            $venue = json_decode((string) $row->provider_evidence, true);
            if (! is_array($venue) || ! preg_match('/^Q\d+$/D', (string) ($venue['id'] ?? ''))
                || ! preg_match('/^[A-Z]{2}$/D', (string) ($venue['country_code'] ?? ''))
                || ! is_numeric($venue['latitude'] ?? null) || ! is_numeric($venue['longitude'] ?? null)
                || preg_replace('/^www\./', '', strtolower((string) parse_url((string) ($venue['website'] ?? ''), PHP_URL_HOST))) !== $row->host) {
                DB::table('venue_calendar_candidates')->where('id', $row->id)->update([
                    'review_reason' => 'Stored source evidence needs manual review.', 'updated_at' => now(),
                ]);
                continue;
            }
            $venues[] = $venue;
            if (count($venues) >= max(1, min(10, $maximum))) {
                break;
            }
        }

        return $venues;
    }

    private function movedHostRetryBatch(int $maximum): array
    {
        if ($maximum < 1) {
            return [];
        }
        $rows = DB::table('venue_calendar_candidates')->where('status', 'needs_review')
            ->where('review_reason', 'Canonical redirect leaves the claimed official host.')
            ->where('attempted_at', '<', now()->subDay()->toDateTimeString())
            ->where('provider_evidence', 'not like', '%"verifier_revision":'.self::OFFICIAL_HOST_MOVE_REVISION.'%')
            ->orderBy('attempted_at')->limit(50)->get();
        $venues = [];
        foreach ($rows as $row) {
            $venue = $this->storedVenue($row);
            if ($venue !== null) {
                $venues[] = $venue;
            }
            if (count($venues) >= min(10, $maximum)) {
                break;
            }
        }

        return $venues;
    }

    private function repeatedMicrodataRetryBatch(int $maximum): array
    {
        $rows = DB::table('venue_calendar_candidates')->where('status', 'needs_review')
            ->where('review_reason', 'Only arrays and Traversables can be unpacked')
            ->where('attempted_at', '<', now()->subDay()->toDateTimeString())
            ->where('provider_evidence', 'not like', '%"verifier_revision":'.self::REPEATED_MICRODATA_REVISION.'%')
            ->orderBy('attempted_at')->limit(25)->get();
        $venues = [];
        foreach ($rows as $row) {
            $venue = $this->storedVenue($row);
            if ($venue !== null) {
                $venues[] = $venue;
            }
            if (count($venues) >= min(10, $maximum)) {
                break;
            }
        }

        return $venues;
    }

    private function transientRetryBatch(int $maximum): array
    {
        if ($maximum < 1) {
            return [];
        }
        $rows = DB::table('venue_calendar_candidates')->where('status', 'needs_review')
            ->where('attempted_at', '<', now()->subDay())
            ->where(function ($query) {
                foreach (['%HTTP 429%', '%HTTP 503%', '%temporarily unavailable%', '%timed out%', '%budget exhausted%', '%TLS connect error%', '%cURL error 28%'] as $pattern) {
                    $query->orWhere('review_reason', 'like', $pattern);
                }
            })
            ->orderBy('attempted_at')->limit(100)->get();
        $venues = [];
        foreach ($rows as $row) {
            if (! $this->isTransientReason((string) $row->review_reason)) {
                continue;
            }
            $venue = $this->storedVenue($row);
            if ($venue !== null) {
                $venues[] = $venue;
            }
            if (count($venues) >= $maximum) {
                break;
            }
        }

        return $venues;
    }

    private function staleProbeBatch(int $maximum): array
    {
        if ($maximum < 1) {
            return [];
        }
        $rows = DB::table('venue_calendar_candidates')->where('status', 'probing')
            ->where('attempted_at', '<', now()->subDay())
            ->orderBy('attempted_at')->limit(min(10, $maximum))->get();
        $venues = [];
        foreach ($rows as $row) {
            $venue = $this->storedVenue($row);
            if ($venue !== null) {
                $venues[] = $venue;
            }
        }

        return $venues;
    }

    private function isTransientReason(string $reason): bool
    {
        return (bool) preg_match('/(?:HTTP 429|HTTP 503|temporarily unavailable|timed out|budget exhausted|TLS connect error|cURL error 28|connection timed out)/i', $reason);
    }

    private function storedVenue(object $row): ?array
    {
        $venue = json_decode((string) $row->provider_evidence, true);
        $wikidata = preg_match('/^Q\d+$/D', (string) ($venue['id'] ?? '')) === 1
            && ! isset($venue['provider_authority']);
        $geoapify = ($venue['provider_authority'] ?? '') === 'geoapify-venue-worker-v1'
            && is_string($venue['provider_place_id'] ?? null)
            && ($venue['id'] ?? '') === 'gp-'.substr(hash('sha256', $venue['provider_place_id']), 0, 24);
        if (! is_array($venue) || (! $wikidata && ! $geoapify)
            || ! preg_match('/^[A-Z]{2}$/D', (string) ($venue['country_code'] ?? ''))
            || ! is_numeric($venue['latitude'] ?? null) || ! is_numeric($venue['longitude'] ?? null)
            || preg_replace('/^www\./', '', strtolower((string) parse_url((string) ($venue['website'] ?? ''), PHP_URL_HOST))) !== $row->host) {
            DB::table('venue_calendar_candidates')->where('id', $row->id)->update([
                'status' => 'needs_review', 'review_reason' => 'Stored source evidence needs manual review.', 'updated_at' => now(),
            ]);

            return null;
        }

        return $venue;
    }

    private function revisitableReason(string $reason): bool
    {
        return str_starts_with($reason, 'Structured venue name, country and coordinates')
            || $reason === 'No complete, upcoming venue-bound Event announcements were verified.'
            || $reason === 'Only arrays and Traversables can be unpacked'
            || str_starts_with($reason, 'Source returned HTTP 404')
            || str_starts_with($reason, 'Source returned HTTP 410')
            || $reason === 'Canonical redirect leaves the claimed official host.';
    }

    private function providerBatch(float $deadline): array
    {
        $countries = array_values(config('event_discovery.countries', []));
        if ($countries === []) {
            return [];
        }
        $state = (array) $this->stateGet(self::CURSOR_KEY, ['country' => 0, 'offsets' => []]);
        // Older checkpoints stored zero when a country had no more search
        // pages. Give those exhausted markets a bounded revisit date instead
        // of querying the same first page on every rotation.
        foreach (($state['offsets'] ?? []) as $code => $offset) {
            if ($offset === 0 && ! isset($state['exhausted_until'][$code])) {
                $state['exhausted_until'][$code] = now()->timestamp + 3 * 86400;
            }
        }
        $index = $this->marketIndex($countries, $state);
        if ($index === null) {
            $this->statePut(self::CURSOR_KEY, $state);

            return [];
        }
        $country = $countries[$index];
        if (! preg_match('/^Q\d+$/D', $country['item'] ?? '') || ! preg_match('/^[A-Z]{2}$/D', $country['code'] ?? '')) {
            throw new RuntimeException('Invalid discovery country partition.');
        }
        $code = $country['code'];
        $textExhausted = array_key_exists($code, $state['offsets'] ?? [])
            && (int) $state['offsets'][$code] === 0
            && (int) ($state['exhausted_until'][$code] ?? PHP_INT_MAX) > now()->timestamp;
        $typed = $textExhausted || (int) ($state['market_turn'] ?? 1) % 3 === 0;
        $type = null;
        if ($typed) {
            $type = $this->nextVenueSearchType($state, $code);
            $typed = $type !== null;
        }
        $offset = $typed
            ? (int) ($state['typed_offsets'][$code][$type] ?? 0)
            : (int) ($state['offsets'][$code] ?? 0);
        $query = 'haswbstatement:P856 haswbstatement:P625 haswbstatement:P17='.$country['item'].' ';
        $query .= $typed
            ? 'haswbstatement:P31='.$type
            : '("music venue" OR nightclub OR "jazz club" OR "concert hall" OR theatre OR theater OR "live music" OR "cultural center" OR "arts center" OR arena OR stadium OR "comedy club" OR "event venue" OR auditorium OR cinema OR "movie theater")';
        $search = $this->api(['action' => 'query', 'list' => 'search', 'srnamespace' => 0, 'srlimit' => 25, 'sroffset' => $offset,
            'srsearch' => $query], $deadline);
        if (! is_array($search['query']['search'] ?? null)) {
            throw new RuntimeException('Invalid provider search response.');
        }
        $ids = array_column($search['query']['search'], 'title');
        $queue = [];
        if ($ids !== []) {
            foreach ($ids as $id) {
                if (! is_string($id) || ! preg_match('/^Q\d+$/D', $id)) {
                    throw new RuntimeException('Invalid provider entity identifier.');
                }
            }
            $languages = array_values(array_unique(['en', ...(self::LOCAL_LABEL_LANGUAGES[$code] ?? [])]));
            $details = $this->api(['action' => 'wbgetentities', 'ids' => implode('|', $ids), 'props' => 'labels|aliases|descriptions|claims',
                'languages' => implode('|', $languages), 'languagefallback' => 1], $deadline);
            if (! is_array($details['entities'] ?? null)) {
                throw new RuntimeException('Invalid provider details response.');
            }
            foreach ($details['entities'] ?? [] as $id => $entity) {
                if (! in_array($id, $ids, true) || ! is_array($entity)) {
                    continue;
                }
                $venue = $this->venue($id, $entity, $country);
                if ($venue) {
                    $venue['discovery_lane'] = $typed ? 'type:'.$type : 'text';
                    $queue[] = $venue;
                }
            }
        }
        $nextOffset = $search['continue']['sroffset'] ?? null;
        $next = is_numeric($nextOffset) ? (int) $nextOffset : 0;
        if ($typed) {
            $state['typed_offsets'][$code][$type] = $next;
            $state['typed_type_index'][$code] = ((int) array_search($type, self::VENUE_SEARCH_TYPES, true) + 1) % count(self::VENUE_SEARCH_TYPES);
            if ($next === 0) {
                $state['typed_exhausted_until'][$code][$type] = now()->timestamp + 3 * 86400;
            } else {
                unset($state['typed_exhausted_until'][$code][$type]);
            }
        } else {
            $state['offsets'][$code] = $next;
            if ($next === 0) {
                $state['exhausted_until'][$code] = now()->timestamp + 3 * 86400;
            } else {
                unset($state['exhausted_until'][$code]);
            }
        }
        $priority = $this->priorityIndexes($countries);
        if (count($countries) > count($priority) && $priority !== []
            && (int) ($state['market_turn'] ?? 1) % 2 === 0 && in_array($index, $priority, true)) {
            $state['priority_country'] = (array_search($index, $priority, true) + 1) % count($priority);
        } else {
            $state['country'] = ($index + 1) % count($countries);
        }
        $state['market_turn'] = (int) ($state['market_turn'] ?? 1) + 1;
        $this->statePut(self::CURSOR_KEY, $state);

        return $queue;
    }

    private function nextVenueSearchType(array $state, string $code): ?string
    {
        $start = (int) ($state['typed_type_index'][$code] ?? 0);
        foreach (range(0, count(self::VENUE_SEARCH_TYPES) - 1) as $step) {
            $type = self::VENUE_SEARCH_TYPES[($start + $step) % count(self::VENUE_SEARCH_TYPES)];
            if ((int) ($state['typed_offsets'][$code][$type] ?? -1) !== 0
                || (int) ($state['typed_exhausted_until'][$code][$type] ?? 0) <= now()->timestamp) {
                return $type;
            }
        }

        return null;
    }

    private function marketIndex(array $countries, array $state): ?int
    {
        $priority = $this->priorityIndexes($countries);
        $available = static function (int $index) use ($countries, $state): bool {
            $code = $countries[$index]['code'] ?? null;
            if (! is_string($code)) {
                return false;
            }
            $offsets = $state['offsets'] ?? [];
            if (! array_key_exists($code, $offsets) || $offsets[$code] !== 0) {
                return true;
            }

            if ((int) ($state['exhausted_until'][$code] ?? PHP_INT_MAX) <= now()->timestamp) {
                return true;
            }
            if (! array_key_exists($code, $state['typed_offsets'] ?? [])) {
                // The English search can be empty in a non-English market.
                // Give exact venue types their first search before pausing it.
                return true;
            }
            foreach (self::VENUE_SEARCH_TYPES as $type) {
                if ((int) ($state['typed_offsets'][$code][$type] ?? -1) !== 0
                    || (int) ($state['typed_exhausted_until'][$code][$type] ?? 0) <= now()->timestamp) {
                    return true;
                }
            }

            return false;
        };
        if (count($countries) > count($priority) && $priority !== []
            && (int) ($state['market_turn'] ?? 1) % 2 === 0) {
            for ($step = 0; $step < count($priority); $step++) {
                $index = $priority[((int) ($state['priority_country'] ?? 0) + $step) % count($priority)];
                if ($available($index)) {
                    return $index;
                }
            }
        }
        $sampled = is_array($state['offsets'] ?? null) ? $state['offsets'] : [];
        foreach ($countries as $index => $country) {
            // A stored zero offset is still a completed provider search with
            // no more matches. It must not cause an endless first-market loop.
            if (is_array($country) && is_string($country['code'] ?? null)
                && ! array_key_exists($country['code'], $sampled)) {
                return $index;
            }
        }
        for ($step = 0; $step < count($countries); $step++) {
            $index = ((int) ($state['country'] ?? 0) + $step) % count($countries);
            if ($available($index)) {
                return $index;
            }
        }

        return null;
    }

    private function priorityIndexes(array $countries): array
    {
        $codes = (array) config('event_discovery.priority_country_codes', []);
        $indexes = [];
        foreach ($codes as $code) {
            foreach ($countries as $index => $country) {
                if (is_array($country) && ($country['code'] ?? null) === $code) {
                    $indexes[] = $index;
                    break;
                }
            }
        }

        return $indexes;
    }

    private function api(array $parameters, float $deadline): array
    {
        $remaining = $deadline - microtime(true);
        if ($remaining <= .3) {
            throw new RuntimeException('Provider budget exhausted.');
        }
        $response = Http::connectTimeout(min(3, $remaining))->timeout(min(6, $remaining))->withHeaders(['User-Agent' => '9YT-Trybe/1.0 (https://9yttrybe.com; support@9yttrybe.com)'])
            ->get('https://www.wikidata.org/w/api.php', [...$parameters, 'format' => 'json', 'maxlag' => 5]);
        if (in_array($response->status(), [429, 503], true) || $response->json('error.code') === 'maxlag') {
            $header = (string) $response->header('Retry-After');
            $retryAfter = ctype_digit($header) ? now()->getTimestamp() + min(31536000, (int) $header) : (strtotime($header) ?: now()->getTimestamp() + 300);
            $this->statePut(self::BACKOFF_KEY, max(now()->getTimestamp() + 60, $retryAfter));
        }
        if (! $response->successful() || $response->json('error') || ! is_array($response->json())) {
            throw new RuntimeException('Provider unavailable.');
        }

        return $response->json();
    }

    private function stateGet(string $key, mixed $default): mixed
    {
        if ($this->hasStateTable()) {
            $encoded = DB::table('event_discovery_state')->where('name', $key)->value('payload');
            if (is_string($encoded)) {
                try {
                    return json_decode($encoded, true, 16, JSON_THROW_ON_ERROR);
                } catch (Throwable) {
                    // An invalid checkpoint must not silently become a fresh cursor.
                    throw new RuntimeException('Stored discovery checkpoint needs review.');
                }
            }
        }

        return Cache::get($key, $default);
    }

    private function statePut(string $key, mixed $value): void
    {
        if ($this->hasStateTable()) {
            $payload = json_encode($value, JSON_THROW_ON_ERROR);
            DB::table('event_discovery_state')->insertOrIgnore([
                'name' => $key, 'payload' => $payload, 'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('event_discovery_state')->where('name', $key)->update([
                'payload' => $payload, 'updated_at' => now(),
            ]);
        }
        Cache::forever($key, $value);
    }

    private function hasStateTable(): bool
    {
        return $this->stateTableExists ??= Schema::hasTable('event_discovery_state');
    }

    private function venue(string $id, array $entity, array $country): ?array
    {
        $claims = fn ($property) => array_values(array_filter($entity['claims'][$property] ?? [], fn ($claim) => ($claim['rank'] ?? '') !== 'deprecated'));
        $types = array_map(fn ($claim) => $claim['mainsnak']['datavalue']['value']['id'] ?? null, $claims('P31'));
        // These P31 IDs identify physical entertainment venues. Q132241 is
        // "festival" and Q16875712 is "animal art"; neither is a venue.
        $venueTypeItems = ['Q8719053', 'Q18674739', 'Q24354', 'Q1060829', 'Q622425', 'Q1329623', 'Q483110', 'Q641226', 'Q153562'];
        $description = ($entity['descriptions']['en']['value'] ?? '').' '.($entity['labels']['en']['value'] ?? '');
        // A festival is an event series, not evidence that its website is a
        // physical venue calendar. It may still enter through a verified
        // venue type or another concrete venue term in its description.
        if (in_array('Q5', $types, true) || (! array_intersect($types, $venueTypeItems) && ! preg_match('/venue|night\s?club|jazz\s?club|concert hall|theat(re|er)|performing arts|auditorium|music (pub|club|hall)|arena|cultural cent(re|er)|arts cent(re|er)|stadium|comedy club|opera house|amphitheat(re|er)|cinema|movie theat(re|er)/i', $description))) {
            return null;
        }
        $countries = array_values(array_unique(array_map(fn ($claim) => $claim['mainsnak']['datavalue']['value']['id'] ?? null, $claims('P17'))));
        if ($countries !== [$country['item']]) {
            return null;
        }
        $geo = $claims('P625')[0]['mainsnak']['datavalue']['value'] ?? [];
        if (! is_numeric($geo['latitude'] ?? null) || ! is_numeric($geo['longitude'] ?? null) || abs((float) $geo['latitude']) > 90 || abs((float) $geo['longitude']) > 180
            || ! str_ends_with((string) ($geo['globe'] ?? ''), '/Q2')) {
            return null;
        }
        $name = $entity['labels']['en']['value'] ?? null;
        if (! is_string($name) || mb_strlen($name) > 191 || strlen(VerifiedVenueIdentity::name($name)) < 2 || preg_match('/^Q\d+$/D', $name)) {
            return null;
        }
        foreach ($claims('P856') as $claim) {
            $url = $claim['mainsnak']['datavalue']['value'] ?? null;
            if (! is_string($url) || ! filter_var($url, FILTER_VALIDATE_URL) || ! in_array(parse_url($url, PHP_URL_SCHEME), ['http', 'https'], true)) {
                continue;
            }

            return ['id' => $id, 'name' => $name, 'aliases' => $this->entityAliases($entity, $country['code'], $name),
                'local_aliases_checked' => true,
                'website' => $url, 'country_code' => $country['code'], 'country_name' => $country['name'], 'latitude' => (float) $geo['latitude'], 'longitude' => (float) $geo['longitude']];
        }

        return null;
    }

    private function entityAliases(array $entity, string $countryCode, string $name): array
    {
        $aliases = array_column($entity['aliases']['en'] ?? [], 'value');
        foreach (self::LOCAL_LABEL_LANGUAGES[$countryCode] ?? [] as $language) {
            if (is_string($entity['labels'][$language]['value'] ?? null)) {
                $aliases[] = $entity['labels'][$language]['value'];
            }
            $aliases = [...$aliases, ...array_column($entity['aliases'][$language] ?? [], 'value')];
        }

        return array_slice(array_values(array_unique(array_filter($aliases,
            fn ($alias) => is_string($alias) && mb_strlen($alias) >= 5 && mb_strlen($alias) <= 191
                && VerifiedVenueIdentity::name($alias) !== VerifiedVenueIdentity::name($name)
                && ! preg_match('/^Q\d+$/D', $alias)))), 0, 20);
    }
}
