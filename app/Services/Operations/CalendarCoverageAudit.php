<?php

namespace App\Services\Operations;

use App\Services\EventSources\ConfiguredEventSources;
use App\Services\EventSources\EventArtwork;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;

/** Aggregate public inventory only. Existing source workers perform the repairs. */
final class CalendarCoverageAudit
{
    public const HEALTH_KEY = 'events:coverage-audit:last-run';

    public const PRIORITY_KEY = 'events:source-refresh:coverage-priority';

    private bool $sourceTrackingAvailable = false;

    private array $trustedSources = [];

    private const SUMMARY = 'Calendar coverage has an unmet city goal, missing or stale watched venues, or stale automatic feeds; official source workers require follow-up.';

    public function run(): array
    {
        $targets = config('event_coverage.targets', []);
        if (! is_array($targets) || ! array_is_list($targets) || count($targets) > 20) {
            throw new InvalidArgumentException('Configure at most twenty coverage areas.');
        }
        $watchlist = $this->watchlist();
        $this->prepareSourceTracking();
        $dailyDays = config('event_coverage.daily_window_days', 30);
        if (! is_int($dailyDays) || $dailyDays < 1 || $dailyDays > 90) {
            throw new InvalidArgumentException('The daily coverage window must be between one and ninety days.');
        }
        $report = ['at' => now()->toIso8601String(), 'status' => 'healthy', 'targets' => [], 'low_coverage_areas' => 0, 'venue_gaps' => 0,
            'daily_gap_days' => 0, 'dates_with_ongoing_events' => 0, 'published_today' => 0, 'publication_tracking_available' => true, 'no_new_publication_areas' => 0];
        $areas = [];
        foreach ($targets as $target) {
            if (! is_array($target) || ! preg_match('/^[A-Z]{2}$/D', $target['country_code'] ?? '')
                || ! is_string($target['city'] ?? null) || trim($target['city']) === '' || mb_strlen($target['city']) > 100
                || ! is_int($target['days'] ?? null) || $target['days'] < 1 || $target['days'] > 180
                || ! is_string($target['timezone'] ?? null) || ! in_array($target['timezone'], \DateTimeZone::listIdentifiers(), true)
                || ! is_int($target['minimum_upcoming'] ?? null) || $target['minimum_upcoming'] < 1 || $target['minimum_upcoming'] > 10000) {
                throw new InvalidArgumentException('Each coverage area needs a country, city, explicit IANA timezone, bounded horizon and positive minimum.');
            }
            $area = $target['country_code'].'|'.mb_strtolower(trim($target['city']));
            if (isset($areas[$area])) {
                throw new InvalidArgumentException('A coverage area may be configured only once.');
            }
            $areas[$area] = true;
            $query = DB::table('events')->where('status', 'approved')->whereNull('deleted_at')
                ->where('country_code', $target['country_code'])
                ->whereRaw('LOWER(TRIM(city)) = ?', [mb_strtolower(trim($target['city']))])
                ->where('end_date', '>=', now())->where('start_date', '<=', now()->addDays($target['days']));
            $upcoming = (clone $query)->count();
            $withFlyers = 0;
            $venues = array_map(fn ($venue) => ['name' => $venue['name'], 'upcoming' => 0, 'latest_source_seen_at' => null], $watchlist);
            (clone $query)->select(['id', 'banner_image', 'venue_name', 'event_source_record_id'])->orderBy('id')->chunkById(500, function ($events) use (&$withFlyers, &$venues, $watchlist) {
                $seen = Schema::hasTable('event_source_records')
                    ? DB::table('event_source_records')->whereIn('id', $events->pluck('event_source_record_id')->filter())->pluck('last_seen_at', 'id') : collect();
                foreach ($events as $event) {
                    $withFlyers += EventArtwork::isSpecific($event->banner_image) ? 1 : 0;
                    foreach ($watchlist as $index => $venue) {
                        foreach ($venue['aliases'] as $alias) {
                            $pattern = '~(?<![\pL\pN])'.str_replace(' ', '\\s+', preg_quote($alias, '~')).'(?![\pL\pN])~iu';
                            if (preg_match($pattern, $event->venue_name ?? '') !== 1) {
                                continue;
                            }
                            $venues[$index]['upcoming']++;
                            $at = $seen[$event->event_source_record_id] ?? null;
                            if ($at && (! $venues[$index]['latest_source_seen_at'] || $at > $venues[$index]['latest_source_seen_at'])) {
                                $venues[$index]['latest_source_seen_at'] = $at;
                            }
                            break;
                        }
                    }
                }
            });
            foreach ($venues as &$venue) {
                $stale = ! $venue['latest_source_seen_at'] || CarbonImmutable::parse($venue['latest_source_seen_at'])
                    ->lt(now()->subDays(min(30, max(1, (int) config('event_coverage.venue_stale_days', 7)))));
                $venue['status'] = $venue['upcoming'] === 0 ? 'missing' : ($stale ? 'stale' : 'current');
                $report['venue_gaps'] += $venue['status'] === 'current' ? 0 : 1;
            }
            unset($venue);
            $low = $upcoming < $target['minimum_upcoming'];
            $daily = $this->dailyCoverage($target, $dailyDays);
            $publication = $this->publishedToday($target);
            $report['targets'][] = [...$target, 'upcoming' => $upcoming, 'with_flyers' => $withFlyers,
                'missing_flyers' => $upcoming - $withFlyers, 'shortfall' => max(0, $target['minimum_upcoming'] - $upcoming),
                'below_minimum' => $low, 'venue_watchlist' => $venues, 'daily' => $daily, ...$publication];
            $report['daily_gap_days'] += count($daily['gap_dates']);
            $report['dates_with_ongoing_events'] += $daily['dates_with_ongoing_events'];
            $report['published_today'] += $publication['published_today'] ?? 0;
            $report['publication_tracking_available'] = $report['publication_tracking_available'] && $publication['publication_tracking_available'];
            $report['no_new_publication_areas'] += ($publication['published_today'] ?? 0) === 0 ? 1 : 0;
            $report['low_coverage_areas'] += $low ? 1 : 0;
        }
        $report['automatic_feeds'] = $this->feedHealth();
        $report['stale_or_failed_feeds'] = count(array_filter($report['automatic_feeds'], fn ($feed) => ! in_array($feed['status'], ['current', 'current_with_review'], true)));
        $report['feeds_with_review'] = count(array_filter($report['automatic_feeds'], fn ($feed) => $feed['reviewed_exclusions'] > 0));
        if (! $report['publication_tracking_available']) {
            $report['published_today'] = null;
        }
        $report['refresh_priority'] = $this->queuePriorities($report['targets']);
        $needsFollowUp = $report['low_coverage_areas'] > 0 || $report['venue_gaps'] > 0 || $report['stale_or_failed_feeds'] > 0
            || $report['daily_gap_days'] > 0 || $report['no_new_publication_areas'] > 0 || ! $report['publication_tracking_available'];
        $report['status'] = $needsFollowUp ? 'needs_follow_up' : 'healthy';
        $this->recordQuietly($needsFollowUp);
        Cache::put(self::HEALTH_KEY, $report, now()->addDays(7));

        return $report;
    }

    private function hasColumns(string $table, array $columns): bool
    {
        if (! Schema::hasTable($table)) {
            return false;
        }
        foreach ($columns as $column) {
            if (! Schema::hasColumn($table, $column)) {
                return false;
            }
        }

        return true;
    }

    private function prepareSourceTracking(): void
    {
        $this->trustedSources = [];
        $this->sourceTrackingAvailable = $this->hasColumns('events', ['event_source_record_id', 'is_external', 'timezone'])
            && $this->hasColumns('event_source_records', ['event_source_id', 'review_status'])
            && $this->hasColumns('event_sources', ['key', 'enabled', 'is_official', 'auto_publish', 'verified_at']);
        if (! $this->sourceTrackingAvailable) {
            return;
        }
        foreach (DB::table('event_sources')->where('enabled', true)->where('is_official', true)->where('auto_publish', true)->get(['id', 'key', 'verified_at']) as $source) {
            try {
                if ($source->verified_at && CarbonImmutable::parse($source->verified_at, 'UTC')->lte(now('UTC'))) {
                    $this->trustedSources[$source->id] = $source->key;
                }
            } catch (\Throwable) { /* Unknown verification evidence does not cover a date. */
            }
        }
    }

    private function scopedEvents(array $target)
    {
        return DB::table('events')->where('status', 'approved')->whereNull('deleted_at')->where('country_code', $target['country_code'])
            ->whereRaw('LOWER(TRIM(city)) = ?', [mb_strtolower(trim($target['city']))]);
    }

    private function recordsFor($events): array
    {
        if (! $this->sourceTrackingAvailable) {
            return [];
        }
        $columns = ['id', 'event_source_id', 'review_status'];
        foreach (['event_id', 'last_seen_at'] as $column) {
            if (Schema::hasColumn('event_source_records', $column)) {
                $columns[] = $column;
            }
        }

        return DB::table('event_source_records')->whereIn('id', $events->pluck('event_source_record_id')->filter())->get($columns)->keyBy('id')->all();
    }

    private function isVerified(object $event, array $records): bool
    {
        if (! $this->sourceTrackingAvailable || ! ($event->is_external ?? false)) {
            return false;
        }
        $record = $records[$event->event_source_record_id] ?? null;
        if (! $record || $record->review_status !== 'imported' || ! isset($this->trustedSources[$record->event_source_id])) {
            return false;
        }
        if (property_exists($record, 'event_id') && (int) $record->event_id !== (int) $event->id) {
            return false;
        }
        if (($event->event_type ?? null) === 'recurring' || ! empty($event->recurrence_pattern)) {
            try {
                if (empty($record->last_seen_at) || CarbonImmutable::parse($record->last_seen_at, 'UTC')->lt(now('UTC')->subDays(14))
                    || CarbonImmutable::parse($record->last_seen_at, 'UTC')->isFuture()) {
                    return false;
                }
            } catch (\Throwable) {
                return false;
            }
        }

        return true;
    }

    private function dailyCoverage(array $target, int $length): array
    {
        $first = CarbonImmutable::now($target['timezone'])->startOfDay();
        $after = $first->addDays($length);
        $days = [];
        for ($date = $first; $date->lt($after); $date = $date->addDay()) {
            $days[$date->toDateString()] = ['date' => $date->toDateString(), 'verified_source_starts' => 0, 'other_approved_starts' => 0, 'ongoing_events' => 0];
        }
        $dayStarts = array_map(fn ($day) => CarbonImmutable::parse($day['date'], $target['timezone'])->startOfDay(), $days);
        $unknown = 0;
        $invalid = 0;
        $sourceKeys = [];
        $columns = ['id', 'start_date', 'end_date', 'event_source_record_id'];
        foreach (['timezone', 'is_external', 'event_type', 'recurrence_pattern'] as $column) {
            if (Schema::hasColumn('events', $column)) {
                $columns[] = $column;
            }
        }
        $this->scopedEvents($target)->where('end_date', '>=', $first->utc()->format('Y-m-d H:i:s'))->where('start_date', '<', $after->utc()->format('Y-m-d H:i:s'))
            ->select($columns)->orderBy('id')->chunkById(500, function ($events) use (&$days, &$unknown, &$invalid, &$sourceKeys, $dayStarts, $target) {
                $records = $this->recordsFor($events);
                foreach ($events as $event) {
                    if (! is_string($event->timezone ?? null) || ! in_array($event->timezone, \DateTimeZone::listIdentifiers(), true)) {
                        $unknown++;

                        continue;
                    }
                    try {
                        $start = CarbonImmutable::parse($event->start_date, 'UTC')->setTimezone($target['timezone']);
                        $end = CarbonImmutable::parse($event->end_date, 'UTC')->setTimezone($target['timezone']);
                        if ($end->lte($start)) {
                            $invalid++;

                            continue;
                        }
                    } catch (\Throwable) {
                        $invalid++;

                        continue;
                    }
                    $verified = $this->isVerified($event, $records);
                    if ($verified) {
                        $sourceKeys[$this->trustedSources[$records[$event->event_source_record_id]->event_source_id]] = true;
                    }
                    if (isset($days[$start->toDateString()])) {
                        $days[$start->toDateString()][$verified ? 'verified_source_starts' : 'other_approved_starts']++;
                    }
                    // An ongoing span is information, never a new performance on each date.
                    foreach ($days as $date => &$day) {
                        if ($date <= $start->toDateString()) {
                            continue;
                        }
                        $dayStart = $dayStarts[$date];
                        if ($start->lt($dayStart) && $end->gt($dayStart)) {
                            $day['ongoing_events']++;
                        }
                    }
                    unset($day);
                }
            });
        $gaps = array_keys(array_filter($days, fn ($day) => $day['verified_source_starts'] === 0));

        return ['timezone' => $target['timezone'], 'from' => $first->toDateString(), 'through' => $after->subDay()->toDateString(), 'window_days' => $length,
            'source_tracking_available' => $this->sourceTrackingAvailable, 'days' => array_values($days), 'gap_dates' => $gaps,
            'dates_with_verified_starts' => $length - count($gaps), 'dates_with_ongoing_events' => count(array_filter($days, fn ($day) => $day['ongoing_events'] > 0)),
            'dates_with_no_approved_events' => count(array_filter($days, fn ($day) => $day['verified_source_starts'] + $day['other_approved_starts'] + $day['ongoing_events'] === 0)),
            'unknown_timezone_events' => $unknown, 'invalid_date_events' => $invalid, 'known_source_keys' => array_keys($sourceKeys)];
    }

    private function publishedToday(array $target): array
    {
        $available = $this->sourceTrackingAvailable && $this->hasColumns('events', ['created_at', 'approved_at']);
        $first = CarbonImmutable::now($target['timezone'])->startOfDay();
        $after = $first->addDay();
        $count = 0;
        if ($available) {
            $columns = ['id', 'event_source_record_id', 'is_external', 'timezone'];
            foreach (['event_type', 'recurrence_pattern'] as $column) {
                if (Schema::hasColumn('events', $column)) {
                    $columns[] = $column;
                }
            }
            $this->scopedEvents($target)->where('end_date', '>=', now('UTC'))->where('created_at', '>=', $first->utc()->format('Y-m-d H:i:s'))->where('created_at', '<', $after->utc()->format('Y-m-d H:i:s'))
                ->where('approved_at', '>=', $first->utc()->format('Y-m-d H:i:s'))->where('approved_at', '<', $after->utc()->format('Y-m-d H:i:s'))
                ->select($columns)->orderBy('id')->chunkById(500, function ($events) use (&$count) {
                    $records = $this->recordsFor($events);
                    foreach ($events as $event) {
                        if (is_string($event->timezone) && in_array($event->timezone, \DateTimeZone::listIdentifiers(), true) && $this->isVerified($event, $records)) {
                            $count++;
                        }
                    }
                });
        }

        return ['publication_day' => $first->toDateString(), 'publication_timezone' => $target['timezone'], 'publication_tracking_available' => $available, 'published_today' => $available ? $count : null];
    }

    private function queuePriorities(array $targets): array
    {
        $sources = app(ConfiguredEventSources::class);
        $entries = [];
        foreach (array_slice($sources->enabledKeys(), 0, 500) as $key) {
            if (! preg_match('/^[a-z0-9][a-z0-9_-]{0,99}$/D', $key)) {
                continue;
            }
            try {
                $definition = $sources->definition($key);
            } catch (\Throwable) {
                continue;
            }
            if (empty($definition['official'])) {
                continue;
            }
            foreach ($targets as $target) {
                $gaps = $target['daily']['gap_dates'];
                if ($gaps === [] && ($target['published_today'] ?? 0) > 0) {
                    continue;
                }
                $explicitArea = ($definition['default_country_code'] ?? '') === $target['country_code'] && is_string($definition['default_city'] ?? null)
                    && mb_strtolower(trim($definition['default_city'])) === mb_strtolower(trim($target['city']));
                if (! $explicitArea && ! in_array($key, $target['daily']['known_source_keys'], true)) {
                    continue;
                }
                $entries[$key] ??= ['key' => $key, 'priority' => 0, 'earliest_gap_date' => $gaps[0] ?? $target['publication_day']];
                $entries[$key]['priority'] += max(1, count($gaps));
            }
        }
        usort($entries, fn ($a, $b) => [-$a['priority'], $a['earliest_gap_date'], $a['key']] <=> [-$b['priority'], $b['earliest_gap_date'], $b['key']]);
        $queue = ['at' => now('UTC')->toIso8601String(), 'expires_at' => now('UTC')->addHours(2)->toIso8601String(), 'sources' => array_slice(array_values($entries), 0, 20)];
        Cache::put(self::PRIORITY_KEY, $queue, now()->addHours(2));

        return $queue;
    }

    private function watchlist(): array
    {
        $watchlist = config('event_coverage.venue_watchlist', []);
        if (! is_array($watchlist) || ! array_is_list($watchlist) || count($watchlist) > 50) {
            throw new InvalidArgumentException('Configure at most fifty watched venues.');
        }
        foreach ($watchlist as $venue) {
            if (! is_array($venue) || ! is_string($venue['name'] ?? null) || mb_strlen($venue['name']) > 100
                || ! is_array($venue['aliases'] ?? null) || ! array_is_list($venue['aliases']) || count($venue['aliases']) < 1 || count($venue['aliases']) > 10) {
                throw new InvalidArgumentException('Watched venues require a name and bounded aliases.');
            }
            foreach ($venue['aliases'] as $alias) {
                if (! is_string($alias) || trim($alias) === '' || mb_strlen($alias) > 100) {
                    throw new InvalidArgumentException('Venue aliases must be nonempty bounded literal names.');
                }
            }
        }

        return $watchlist;
    }

    private function feedHealth(): array
    {
        $sources = app(ConfiguredEventSources::class);
        $rows = Schema::hasTable('event_sources') ? DB::table('event_sources')->get()->keyBy('key') : collect();
        $feeds = [];
        foreach ($sources->enabledKeys() as $key) {
            try {
                $sources->definition($key); // Validate trusted config; never use payload trust flags.
                $row = $rows[$key] ?? null;
                $at = $row?->last_succeeded_at;
                $status = ! $at ? 'never_completed'
                    : (CarbonImmutable::parse($at)->lt(now()->subHours(min(168, max(1, (int) config('event_coverage.source_stale_hours', 24))))) ? 'stale' : 'current');
                $diagnostics = Cache::get('events:source-refresh:diagnostics:'.hash('sha256', $key), []);
                $completed = is_array($diagnostics) ? ($diagnostics['last_completed'] ?? $diagnostics) : [];
                $reviews = is_array($completed) ? max(0, (int) ($completed['reviewed_exclusions'] ?? 0)) : 0;
                if ($status === 'current' && $reviews > 0) {
                    $status = 'current_with_review';
                }
                if (! empty($row?->last_error)) {
                    $status = 'fetch_or_execution_error';
                }
                $feeds[] = ['key' => $key, 'status' => $status, 'reviewed_exclusions' => $reviews, 'last_succeeded_at' => $at, 'last_fetched_at' => $row?->last_fetched_at];
            } catch (\Throwable) {
                $feeds[] = ['key' => $key, 'status' => 'invalid_configuration', 'reviewed_exclusions' => 0, 'last_succeeded_at' => null, 'last_fetched_at' => null];
            }
        }

        return $feeds;
    }

    private function recordQuietly(bool $low): void
    {
        if (! Schema::hasTable('operations_incidents')) {
            return;
        }
        $fingerprint = hash('sha256', 'calendar-coverage|'.self::SUMMARY.'|/admin/operations');
        $incident = DB::table('operations_incidents')->where('fingerprint', $fingerprint)->first();
        if ($low) {
            if (! $incident || $incident->status !== 'open') {
                app(OperationsAgent::class)->incident('calendar-coverage', self::SUMMARY, ['job' => 'events:audit-coverage', 'path' => '/admin/operations']);
            } else {
                // Refresh health without recurring notification counts or owner email.
                DB::table('operations_incidents')->where('id', $incident->id)->update(['last_seen_at' => now(), 'updated_at' => now()]);
            }
        } elseif ($incident && $incident->status === 'open') {
            DB::table('operations_incidents')->where('id', $incident->id)->update(['status' => 'resolved', 'resolved_at' => now(), 'updated_at' => now()]);
        }
    }
}
