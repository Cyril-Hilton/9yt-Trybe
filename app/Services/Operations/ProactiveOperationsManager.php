<?php

namespace App\Services\Operations;

use App\Services\EventSources\ConfiguredEventSources;
use App\Services\EventSources\EventArtwork;
use App\Services\EventSources\SourceArtworkCache;
use App\Services\EventSources\VenueCalendarDiscovery;
use Carbon\CarbonImmutable;
use DateTimeZone;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use Throwable;

/** Quiet action coordinator. Every published fact still goes through existing source validation. */
class ProactiveOperationsManager
{
    public const HEALTH_KEY = 'operations:proactive:last-run';

    private const CURSOR_KEY = 'operations:proactive:cursor';

    private const DISCOVERY_CURSOR = 'events:calendar-discovery:cursor:v1';

    private const DISCOVERY_BACKOFF = 'events:calendar-discovery:provider-retry-after';

    public function __construct(private CalendarCoverageAudit $audit, private VenueCalendarDiscovery $discovery,
        private ConfiguredEventSources $sources, private SourceArtworkCache $artwork) {}

    public function run(int $seconds = 30): array
    {
        $report = ['at' => now()->toIso8601String(), 'status' => 'needs_follow_up', 'actions' => [], 'targets' => [],
            'observed_new_approved' => 0, 'observed_flyers_added' => 0, 'paid_api_settings_changed' => false, 'owner_decisions_required' => 0];
        if (! config('proactive_operations.enabled', true)) {
            return [...$report, 'status' => 'disabled'];
        }
        $pdo = DB::connection()->getDriverName() === 'sqlite' ? DB::connection()->getPdo() : null;
        $timeout = $pdo ? (int) $pdo->query('PRAGMA busy_timeout')->fetchColumn() : null;
        if ($timeout > 250) {
            $pdo->exec('PRAGMA busy_timeout=250');
        }
        $lock = null;
        try {
            if (! Schema::hasTable('manager_actions')) {
                return [...$report, 'status' => 'setup_required'];
            }
            $lock = Cache::lock('operations:manage', 90);
            if (! $lock->get()) {
                return [...$report, 'status' => 'already_running'];
            }
            $interval = min(3600, max(60, (int) config('proactive_operations.minimum_run_interval', 300)));
            if ((int) Cache::get('operations:proactive:last-start', 0) > now()->timestamp - $interval) {
                return [...$report, 'status' => 'cadence_wait'];
            }
            Cache::put('operations:proactive:last-start', now()->timestamp, now()->addHours(2));
            $started = $this->clock();
            $deadline = $started + min(30, max(1, $seconds), max(1, (int) config('proactive_operations.max_seconds', 30)));
            $targets = $this->targets();
            $turn = (int) Cache::get(self::CURSOR_KEY, 0);
            Cache::forever(self::CURSOR_KEY, $turn + 1);
            // Accra gets every other pass; every remaining configured area gets a turn.
            $index = count($targets) === 1 || $turn % 2 === 0 ? 0 : 1 + intdiv($turn, 2) % (count($targets) - 1);
            $target = $targets[$index];
            $report['selected_scope'] = $this->scope($target);
            foreach ($targets as $area) {
                $report['targets'][] = ['country_code' => $area['country_code'], 'city' => $area['city'], 'timezone' => $area['timezone'],
                    'upcoming' => $this->upcoming($area)->count(), 'goal' => $area['minimum_upcoming']];
            }
            $beforeAudit = $this->areaAudit($target);
            $report['before'] = $this->auditSummary($beforeAudit);
            $needs = $beforeAudit === null || ($beforeAudit['daily_gap_days'] ?? 0) > 0 || ($beforeAudit['low_coverage_areas'] ?? 0) > 0;
            if ($needs && $deadline - $this->clock() >= 4) {
                $report['actions'][] = $this->perform('discover', $this->scope($target), $target, min(12, max(1, (int) floor($deadline - $this->clock() - 3))));
            }
            $repair = $this->repairAction($beforeAudit, $turn);
            $deferredRefresh = null;
            if ($repair) {
                $workerSeconds = min($repair['action'] === 'refresh' ? 20 : 8, max(0, (int) floor($deadline - $this->clock() - 1)));
                if ($repair['action'] === 'refresh' && $workerSeconds < 10) {
                    // Do not turn a known slow feed into another short timeout.
                    // Keep it for the normal resumable source worker instead.
                    $deferredRefresh = $repair['source'];
                    $report['actions'][] = ['action' => 'refresh', 'scope' => $repair['scope'], 'status' => 'queued_for_regular_refresh', 'budget_seconds' => 0];
                } elseif ($workerSeconds >= 1) {
                    $report['actions'][] = $this->perform($repair['action'], $repair['scope'], $target, $workerSeconds, $repair['source'] ?? null);
                }
            }
            $afterAudit = $deadline - $this->clock() >= 1 ? $this->areaAudit($target) : null;
            if ($deferredRefresh !== null) {
                $this->prioritizeRefresh($deferredRefresh);
            }
            $report['after'] = $this->auditSummary($afterAudit);
            foreach ($report['actions'] as $action) {
                $report['observed_new_approved'] += $action['observed_new_approved'] ?? 0;
                $report['observed_flyers_added'] += $action['observed_flyers_added'] ?? 0;
            }
            $inspections = (array) Cache::get('operations:proactive:area-inspections', []);
            if ($afterAudit) {
                $inspections[$this->scope($target)] = $report['after'];
            }
            $inspections = array_intersect_key($inspections, array_fill_keys(array_map(fn ($area) => $this->scope($area), $targets), true));
            Cache::put('operations:proactive:area-inspections', $inspections, now()->addDays(7));
            $allCurrent = true;
            foreach ($report['targets'] as &$area) {
                $inspection = $inspections[$this->scope($area)] ?? null;
                $area['daily_inspection'] = $inspection;
                if ($this->scope($area) === $this->scope($target) && $afterAudit) {
                    $area['upcoming'] = $report['after']['upcoming'];
                }
                if (! $inspection || CarbonImmutable::parse($inspection['at'])->lt(now()->subDay()) || $inspection['daily_gap_days'] > 0 || $inspection['missing_flyers'] > 0 || $area['upcoming'] < $area['goal']) {
                    $allCurrent = false;
                }
            }
            unset($area);
            $report['status'] = $allCurrent ? 'measured_targets_current' : 'needs_follow_up';
            $report['social_flyer_targets'] = count(config('social_flyers.sources', []));
            $report['social_vision_enabled'] = (bool) config('social_flyers.vision_enabled', false);
            $report['duration_ms'] = (int) round(($this->clock() - $started) * 1000);
            Cache::put(self::HEALTH_KEY, $report, now()->addDays(7));
            DB::table('manager_actions')->whereIn('status', ['progressed', 'no_verified_change'])->where('finished_at', '<', now()->subDays(min(90, max(7, (int) config('proactive_operations.retention_days', 35)))))->delete();

            return $report;
        } finally {
            $lock?->release();
            if ($timeout > 250) {
                $pdo->exec('PRAGMA busy_timeout='.$timeout);
            }
        }
    }

    /** Monotonic elapsed-time seam for deterministic budget regression tests. */
    protected function clock(): float
    {
        return hrtime(true) / 1_000_000_000;
    }

    private function prioritizeRefresh(string $key): void
    {
        $queue = (array) Cache::get(CalendarCoverageAudit::PRIORITY_KEY, []);
        $entries = [];
        foreach (array_slice($queue['sources'] ?? [], 0, 20) as $entry) {
            if (is_array($entry) && is_string($entry['key'] ?? null) && $entry['key'] !== $key) {
                $entries[] = $entry;
            }
        }
        $priority = min(10000, max([0, ...array_map(fn ($entry) => (int) ($entry['priority'] ?? 0), $entries)]) + 1);
        array_unshift($entries, ['key' => $key, 'priority' => $priority, 'earliest_gap_date' => now('UTC')->toDateString()]);
        Cache::put(CalendarCoverageAudit::PRIORITY_KEY, ['at' => now('UTC')->toIso8601String(), 'expires_at' => now('UTC')->addHours(2)->toIso8601String(), 'sources' => array_slice($entries, 0, 20)], now()->addHours(2));
    }

    private function targets(): array
    {
        $targets = config('proactive_operations.targets', []);
        if (! is_array($targets) || ! array_is_list($targets) || count($targets) < 1 || count($targets) > 20) {
            throw new InvalidArgumentException('Configure one to twenty manager target cities.');
        }
        $seen = [];
        foreach ($targets as $target) {
            if (! is_array($target) || ! preg_match('/^[A-Z]{2}$/D', $target['country_code'] ?? '') || ! preg_match('/^Q[1-9][0-9]*$/D', $target['country_item'] ?? '')
                || ! is_string($target['country_name'] ?? null) || mb_strlen($target['country_name']) > 100 || ! is_string($target['city'] ?? null) || trim($target['city']) === '' || mb_strlen($target['city']) > 80
                || ! in_array($target['timezone'] ?? '', DateTimeZone::listIdentifiers(), true) || ! is_int($target['minimum_upcoming'] ?? null) || $target['minimum_upcoming'] < 1 || $target['minimum_upcoming'] > 10000 || isset($seen[$this->scope($target)])) {
                throw new InvalidArgumentException('Manager targets require unique explicit city, country, timezone and bounded goal.');
            }
            $seen[$this->scope($target)] = true;
        }

        return $targets;
    }

    private function scope(array $target): string
    {
        return $target['country_code'].'|'.mb_strtolower(trim($target['city']));
    }

    private function upcoming(array $target)
    {
        return DB::table('events')->where('status', 'approved')->whereNull('deleted_at')->where('country_code', $target['country_code'])
            ->whereRaw('LOWER(TRIM(city)) = ?', [mb_strtolower(trim($target['city']))])->where('end_date', '>=', now())->where('start_date', '<=', now()->addDays(60));
    }

    private function areaAudit(array $target): ?array
    {
        $lock = Cache::lock('events:audit-coverage', 90);
        if (! $lock->get()) {
            return null;
        }
        $original = config('event_coverage.targets');
        $watchlist = config('event_coverage.venue_watchlist');
        $previous = Cache::get(CalendarCoverageAudit::HEALTH_KEY);
        config(['event_coverage.targets' => [[...array_intersect_key($target, array_flip(['country_code', 'city', 'timezone', 'minimum_upcoming'])), 'days' => 60]],
            'event_coverage.venue_watchlist' => $target['country_code'] === 'GH' && mb_strtolower($target['city']) === 'accra' ? $watchlist : []]);
        try {
            // A city-scoped inspection must not resolve the existing global
            // coverage incident. This service's only database writes are its
            // quiet reporting marker; inspect in a savepoint and discard those.
            // Publish only the bounded source-priority cache after rollback.
            $level = DB::transactionLevel();
            DB::beginTransaction();
            try {
                $report = $this->audit->run();
            } finally {
                DB::rollBack($level);
            }
            Cache::put(CalendarCoverageAudit::PRIORITY_KEY, $report['refresh_priority'], now()->addHours(2));

            return $report;
        } finally {
            config(['event_coverage.targets' => $original, 'event_coverage.venue_watchlist' => $watchlist]);
            if (is_array($previous)) {
                Cache::put(CalendarCoverageAudit::HEALTH_KEY, $previous, now()->addDays(7));
            } else {
                Cache::forget(CalendarCoverageAudit::HEALTH_KEY);
            }
            $lock->release();
        }
    }

    private function auditSummary(?array $audit): ?array
    {
        if (! $audit) {
            return null;
        }

        return ['at' => $audit['at'], 'status' => $audit['status'], 'daily_gap_days' => $audit['daily_gap_days'], 'published_today' => $audit['published_today'],
            'missing_flyers' => (int) ($audit['targets'][0]['missing_flyers'] ?? 0), 'upcoming' => (int) ($audit['targets'][0]['upcoming'] ?? 0), 'ongoing_dates' => $audit['dates_with_ongoing_events']];
    }

    private function repairAction(?array $audit, int $turn): ?array
    {
        $options = [];
        foreach ($audit['automatic_feeds'] ?? [] as $feed) {
            if (in_array($feed['status'], ['current', 'current_with_review'], true)) {
                continue;
            }
            try {
                $definition = $this->sources->definition($feed['key']);
                if (! ($definition['fetch_enabled'] ?? true)) {
                    continue;
                }
                $url = $definition['url'];
                $cooldown = 'events:source-provider-cooldown:'.hash('sha256', strtolower((string) parse_url($url, PHP_URL_HOST)).'|'.(parse_url($url, PHP_URL_PATH) ?: '/'));
                if ((int) Cache::get($cooldown, 0) > now()->timestamp) {
                    continue;
                }
                $options[] = ['action' => 'refresh', 'scope' => $feed['key'], 'source' => $feed['key']];
                if (count($options) >= 3) {
                    break;
                }
            } catch (Throwable) {
            }
        }
        if (($audit['targets'][0]['missing_flyers'] ?? 0) > 0 && Schema::hasTable('event_artwork_cases')) {
            $options[] = ['action' => 'recover_artwork', 'scope' => 'global'];
        }
        // A remote artwork URL alone is not a repair target once its local
        // copy exists. Avoid spending the manager's short action slot on a
        // cache pass with nothing left to fetch.
        $uncachedArtwork = DB::table('events')->where('status', 'approved')->where('is_external', true)
            ->where('banner_image', 'like', 'https://%')->where('end_date', '>=', now())
            ->orderBy('id')->limit(100)->pluck('banner_image')->contains(fn ($url) => ! $this->artwork->cachedPath($url));
        if ($uncachedArtwork) {
            $options[] = ['action' => 'cache_artwork', 'scope' => 'global'];
        }
        if (Schema::hasTable('social_flyer_intakes') && config('social_flyers.sources', []) !== []) {
            $options[] = ['action' => 'social_flyers', 'scope' => 'global'];
        }
        if (Schema::hasTable('outreach_prospects') && DB::table('outreach_prospects')->where('status', 'ready')->whereNull('opted_out_at')->count() < 20) {
            $options[] = ['action' => 'discover_contacts', 'scope' => 'global'];
        }

        foreach ($options as &$option) {
            $option['last_attempt'] = DB::table('manager_actions')->where('action', $option['action'])->where('scope', $option['scope'])->orderByDesc('id')->value('started_at') ?? '';
        }
        unset($option);
        usort($options, fn ($left, $right) => $left['last_attempt'] <=> $right['last_attempt']);

        return $options[0] ?? null;
    }

    private function snapshot(): array
    {
        $missing = DB::table('events')->where('status', 'approved')->where('is_external', true)->where('end_date', '>=', now())->orderBy('id')->limit(100)->get(['id', 'banner_image']);
        $artwork = [];
        $cached = [];
        foreach ($missing as $row) {
            if (! EventArtwork::isSpecific($row->banner_image)) {
                $artwork[] = $row->id;
            } elseif (str_starts_with($row->banner_image, 'https://') && $this->artwork->cachedPath($row->banner_image)) {
                $cached[] = $row->id;
            }
        }

        return ['started_at' => now()->utc()->format('Y-m-d H:i:s'), 'event_highwater' => (int) DB::table('events')->max('id'), 'source_highwater' => (int) DB::table('event_sources')->max('id'), 'missing_ids' => $artwork, 'cached_ids' => $cached,
            'social_highwater' => Schema::hasTable('social_flyer_intakes') ? (int) DB::table('social_flyer_intakes')->max('id') : 0,
            'contact_highwater' => Schema::hasTable('outreach_prospects') ? (int) DB::table('outreach_prospects')->max('id') : 0];
    }

    private function outcomes(array $before): array
    {
        $created = DB::table('events as events')->join('event_source_records as records', 'records.id', '=', 'events.event_source_record_id')->join('event_sources as sources', 'sources.id', '=', 'records.event_source_id')
            ->where('events.id', '>', $before['event_highwater'])->where('events.created_at', '>=', $before['started_at'])->where('events.end_date', '>=', now())->whereColumn('records.event_id', 'events.id')->where('events.status', 'approved')->where('events.is_external', true)->whereNull('events.deleted_at')->where('records.review_status', 'imported')
            ->where('sources.enabled', true)->where('sources.is_official', true)->where('sources.auto_publish', true)->whereNotNull('sources.verified_at')->where('sources.verified_at', '<=', now())->count();
        $after = $this->snapshot();
        $supplied = DB::table('events')->whereIn('id', $before['missing_ids'])->where('status', 'approved')->whereNull('deleted_at')->where('end_date', '>=', now())->get(['banner_image'])
            ->filter(fn ($event) => EventArtwork::isSpecific($event->banner_image))->count();

        return ['observed_new_approved' => $created, 'observed_new_verified_sources' => DB::table('event_sources')->where('id', '>', $before['source_highwater'])->where('enabled', true)->where('is_official', true)->where('auto_publish', true)->where('verified_at', '<=', now())->count(),
            'observed_flyers_added' => $supplied, 'observed_new_cached_flyers' => count(array_diff($after['cached_ids'], $before['cached_ids'])),
            'observed_social_enqueued' => Schema::hasTable('social_flyer_intakes') ? DB::table('social_flyer_intakes')->where('id', '>', $before['social_highwater'])->count() : 0,
            'observed_new_contacts' => Schema::hasTable('outreach_prospects') ? DB::table('outreach_prospects')->where('id', '>', $before['contact_highwater'])->count() : 0];
    }

    private function perform(string $action, string $scope, array $target, int $seconds, ?string $source = null): array
    {
        $cadence = min(3600, max(300, (int) config('proactive_operations.action_cadence', 900)));
        $latest = DB::table('manager_actions')->where('action', $action)->where('scope', $scope)->orderByDesc('id')->first();
        if ($latest && (($latest->next_attempt_at && CarbonImmutable::parse($latest->next_attempt_at)->isFuture()) || ($latest->status === 'running' && $latest->started_at && CarbonImmutable::parse($latest->started_at)->gt(now()->subMinutes(2))))) {
            return ['action' => $action, 'scope' => $scope, 'status' => 'cadence_or_retry_wait'];
        }
        $fingerprint = hash('sha256', $action.'|'.$scope.'|'.intdiv(now()->timestamp, $cadence));
        DB::table('manager_actions')->insertOrIgnore(['fingerprint' => $fingerprint, 'action' => $action, 'scope' => $scope, 'status' => 'pending', 'created_at' => now(), 'updated_at' => now()]);
        $row = DB::table('manager_actions')->where('fingerprint', $fingerprint)->first();
        if (in_array($row->status, ['progressed', 'no_verified_change'], true) || ($row->next_attempt_at && CarbonImmutable::parse($row->next_attempt_at)->isFuture()) || ($row->status === 'running' && CarbonImmutable::parse($row->started_at)->gt(now()->subMinutes(2)))) {
            return ['action' => $action, 'scope' => $scope, 'status' => 'cadence_or_retry_wait'];
        }
        $attempt = $row->attempts + 1;
        DB::table('manager_actions')->where('id', $row->id)->update(['status' => 'running', 'attempts' => $attempt, 'started_at' => now(), 'finished_at' => null, 'updated_at' => now()]);
        $before = $this->snapshot();
        $status = 'no_verified_change';
        $workerStatus = 'not_started';
        $error = null;
        $next = null;
        try {
            if ($action === 'discover') {
                $lock = Cache::lock('events:discover-calendars', 90);
                if (! $lock->get()) {
                    $workerStatus = 'already_running';
                    $status = 'pending_retry';
                } else {
                    $originalCountries = config('event_discovery.countries', []);
                    $countries = $originalCountries;
                    try {
                        $partition = ['code' => $target['country_code'], 'item' => $target['country_item'], 'name' => $target['country_name']];
                        $countries = array_values(array_filter($countries, fn ($entry) => ($entry['code'] ?? '') !== $target['country_code']));
                        $countries[] = $partition;
                        config(['event_discovery.countries' => $countries]);
                        $cursor = (array) Cache::get(self::DISCOVERY_CURSOR, ['country' => 0, 'offsets' => []]);
                        $cursor['country'] = count($countries) - 1;
                        Cache::forever(self::DISCOVERY_CURSOR, $cursor);
                        $result = $this->discovery->run(2, $seconds);
                        $workerStatus = $result['status'];
                        if (in_array($workerStatus, ['provider_backoff', 'provider_unavailable', 'daily_quota_reached'], true)) {
                            $status = 'pending_retry';
                            $next = max(now()->timestamp + 300, (int) Cache::get(self::DISCOVERY_BACKOFF, 0));
                        }
                    } finally {
                        config(['event_discovery.countries' => $originalCountries]);
                        $lock->release();
                    }
                }
            } else {
                $workerStatus = $this->callWorker($action, $seconds, $source) === 0 ? 'returned_zero' : 'execution_failed';
                if ($workerStatus === 'execution_failed') {
                    $status = 'pending_retry';
                }
            }
        } catch (Throwable $exception) {
            $status = 'pending_retry';
            $workerStatus = 'worker_error';
            $error = class_basename($exception);
        }
        $outcomes = $this->outcomes($before);
        if ($status !== 'pending_retry' && array_sum($outcomes) > 0) {
            $status = 'progressed';
        }
        if ($status === 'pending_retry') {
            $next = max($next ?? 0, now()->timestamp + min(3600, 300 * 2 ** min(3, $attempt - 1)));
        }
        $evidence = ['action' => $action, 'scope' => $scope, 'status' => $status, 'worker_status' => $workerStatus, 'budget_seconds' => $seconds, ...$outcomes];
        if ($error) {
            $evidence['error_type'] = $error;
        }
        DB::table('manager_actions')->where('id', $row->id)->update(['status' => $status, 'finished_at' => now(), 'next_attempt_at' => $next ? CarbonImmutable::createFromTimestamp($next) : null, 'evidence' => json_encode($evidence, JSON_THROW_ON_ERROR), 'updated_at' => now()]);

        return $evidence;
    }

    /** Fixed commands/arguments only: no model, customer text or arbitrary shell command. */
    protected function callWorker(string $action, int $seconds, ?string $source): int
    {
        return match ($action) {
            'refresh' => Artisan::call('events:refresh-sources', ['--source' => $source, '--max-sources' => 1, '--max-seconds' => $seconds]),
            'recover_artwork' => Artisan::call('events:recover-artwork', ['--limit' => 1, '--max-seconds' => $seconds]),
            'cache_artwork' => Artisan::call('events:cache-artwork', ['--limit' => 1, '--max-seconds' => $seconds]),
            'social_flyers' => Artisan::call('events:process-social-flyers', ['--limit' => 1, '--max-seconds' => $seconds]),
            'discover_contacts' => Artisan::call('outreach:discover', ['--limit' => 5, '--scan-limit' => 50, '--max-seconds' => $seconds]),
            default => throw new InvalidArgumentException('Unknown fixed operations worker.'),
        };
    }
}
