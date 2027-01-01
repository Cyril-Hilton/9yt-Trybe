<?php

namespace App\Console\Commands;

use App\Models\EventSource;
use App\Services\EventSources\AnnouncedEventImporter;
use App\Services\EventSources\ConfiguredEventSources;
use App\Services\EventSources\EgoticketsPublicCalendar;
use App\Services\EventSources\EventFeedParser;
use App\Services\EventSources\EventSourceFetcher;
use App\Services\EventSources\SourcePagePending;
use App\Services\EventSources\SourceProviderCooldown;
use App\Services\EventSources\SourceRedirect;
use App\Services\EventSources\SourceRefreshCheckpoint;
use App\Services\EventSources\SourceUrlPolicy;
use App\Services\EventSources\TribeRestCalendar;
use App\Services\EventSources\VenueCalendarIndex;
use App\Services\Operations\CalendarCoverageAudit;
use App\Services\Operations\OperationsAgent;
use Carbon\CarbonImmutable;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;
use Illuminate\Console\Command;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Cache;
use RuntimeException;
use Throwable;

class RefreshEventSources extends Command
{
    protected $signature = self::JOB.' {--source= : Refresh one configured source key} {--max-sources=4 : Maximum sources per pass} {--max-seconds=35 : Total pass budget, 1-120 seconds} {--dry-run : Fetch and validate without writing records or progress}';

    protected $description = 'Refresh rotating, resumable official calendar sources within a bounded time and request budget.';

    public const JOB = 'events:refresh-sources';

    private const MAX_PAGES_PER_SOURCE = 3;

    // Re-check the remaining deadline after every row, including bounded lock retries.
    private const IMPORT_CHUNK = 1;

    private const ATTEMPTS_KEY = 'events:source-refresh:attempts';

    private const RETRY_KEY = 'events:source-refresh:retry:';

    private ?SourceRefreshCheckpoint $checkpoints = null;


    public function handle(ConfiguredEventSources $sources, EventSourceFetcher $fetcher, EventFeedParser $parser, AnnouncedEventImporter $importer, OperationsAgent $operations): int
    {
        foreach (['max-sources' => 20, 'max-seconds' => 120] as $option => $maximum) {
            $value = (string) $this->option($option);
            if (! ctype_digit($value) || (int) $value < 1 || (int) $value > $maximum) {
                $this->error("{$option} must be between 1 and {$maximum}.");

                return self::FAILURE;
            }
        }
        $seconds = (int) $this->option('max-seconds');
        $lock = Cache::lock(self::JOB, $seconds + 60);
        if (! $lock->get()) {
            $this->info('An event source refresh is already running.');

            return self::SUCCESS;
        }
        $failed = false;
        $dryRun = (bool) $this->option('dry-run');
        $deadline = microtime(true) + $seconds;
        try {
            $keys = $this->keys($sources, (int) $this->option('max-sources'));
            if ($keys === []) {
                $this->info('No event sources are enabled.');
            }
            $confirmedRecovery = false;
            foreach ($keys as $position => $key) {
                $remaining = $deadline - microtime(true);
                if ($remaining <= 0.25) {
                    break;
                }
                // A slow first source cannot consume the time reserved for every later source.
                $sourceDeadline = min($deadline, microtime(true) + $remaining / (count($keys) - $position));
                $source = null;
                $report = null;
                $sourceFailed = false;
                try {
                    if (! $dryRun && preg_match('/^[a-z0-9][a-z0-9_-]{0,99}$/D', $key)) {
                        $attempts = (array) $this->checkpointGet(self::ATTEMPTS_KEY, []);
                        $attempts[$key] = now()->getTimestamp();
                        $this->checkpointPut(self::ATTEMPTS_KEY, $attempts);
                    }
                    $definition = $sources->definition($key);
                    if (empty($definition['enabled']) || ! ($definition['fetch_enabled'] ?? true)) {
                        $this->warn("{$key}: disabled or manual import only; skipped.");

                        continue;
                    }
                    $pages = array_values(array_unique($definition['pages'] ?? [$definition['url']]));
                    if ($pages === [] || count($pages) > 20) {
                        throw new RuntimeException('A source may configure between 1 and 20 explicit feed pages.');
                    }
                    $source = $sources->model($key, ! $dryRun);
                    if (! $dryRun) {
                        $source->update(['last_fetched_at' => now()]);
                    }
                    $report = $this->refresh($key, $definition, $pages, $sourceDeadline, $source, $fetcher, $parser, $importer, $dryRun);
                    $this->line($key.': '.json_encode($report, JSON_UNESCAPED_SLASHES));
                    $sourceFailed = $report['errors'] !== [];
                } catch (SourceProviderCooldown $exception) {
                    // A provider's Retry-After is not another source failure.
                    // Leave the exact page cursor and any earlier error intact.
                    if (! $dryRun) {
                        $retryKey = self::RETRY_KEY.hash('sha256', $key);
                        $previous = (array) $this->checkpointGet($retryKey, []);
                        $until = max(now()->timestamp + 60, $exception->retryAt);
                        $this->checkpointPut($retryKey, [
                            'streak' => (int) ($previous['streak'] ?? 0),
                            'until' => $until,
                        ], max(now()->addDays(2)->timestamp, $until + 60));
                    } else {
                        $failed = true;
                    }
                    if ($source?->exists && ! $dryRun && $source->fresh()->last_error
                        && preg_match('/^[a-z0-9][a-z0-9_-]{0,99}$/D', $key)) {
                        $failed = true;
                        $operations->incident('source-refresh', 'A calendar source refresh failed.',
                            ['job' => self::JOB.' --source='.$key]);
                    }
                    $this->warn($key.': provider cooldown; saved page will resume later.');
                    continue;
                } catch (Throwable $exception) {
                    $sourceFailed = true;
                    if ($source?->exists && ! $dryRun) {
                        $source->update(['last_error' => mb_substr($exception->getMessage(), 0, 2000)]);
                    }
                    $this->error($key.': '.$exception->getMessage());
                }

                $failed = $failed || $sourceFailed;
                if ($dryRun) {
                    continue;
                }
                $retryKey = self::RETRY_KEY.hash('sha256', $key);
                if ($sourceFailed) {
                    $previous = $this->checkpointGet($retryKey, []);
                    $streak = min(3, max(0, (int) ($previous['streak'] ?? 0)) + 1);
                    $delay = [1 => 900, 2 => 3600, 3 => 21600][$streak];
                    $this->checkpointPut($retryKey, ['streak' => $streak, 'until' => now()->timestamp + $delay], now()->addDay()->timestamp);
                } elseif ($report !== null && $report['cycle_complete'] && in_array($report['status'], ['completed', 'completed_with_review'], true)) {
                    $this->checkpointForget($retryKey);
                }
                $sourceJob = self::JOB.' --source='.$key;
                // Never include unknown CLI inputs, upstream errors or URLs in an incident.
                if ($sourceFailed && preg_match('/^[a-z0-9][a-z0-9_-]{0,99}$/D', $key)
                    && ($source !== null || in_array($key, $sources->enabledKeys(), true))) {
                    $operations->incident('source-refresh', 'A calendar source refresh failed.', ['job' => $sourceJob]);
                } elseif ($report !== null && $report['cycle_complete'] && in_array($report['status'], ['completed', 'completed_with_review'], true)) {
                    $operations->resolve('source-refresh', null, $sourceJob);
                    $confirmedRecovery = true;
                }
            }
            // Recover the aggregate alert only under this lock and after positive source evidence.
            // last_error also covers source failures from before per-source incidents existed.
            if ($confirmedRecovery && ! $failed
                && ! EventSource::whereNotNull('last_error')->where('last_error', '!=', '')->exists()
                && ! $operations->hasOpenSourceRefreshIncident()) {
                $operations->resolve('scheduled-job', null, self::JOB);
            }
        } finally {
            $lock->release();
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    private function keys(ConfiguredEventSources $sources, int $limit): array
    {
        if ($this->option('source')) {
            return [(string) $this->option('source')];
        }
        $keys = $sources->enabledKeys();
        // A failed source stays visible in source health and incidents, but
        // cannot monopolize every automatic rotation. Explicit --source
        // probes bypass this delay for diagnosis or confirmed recovery.
        $retryKeys = array_map(fn (string $key) => self::RETRY_KEY.hash('sha256', $key), $keys);
        $retries = $this->checkpointStore()->getMany($retryKeys, []);
        $keys = array_values(array_filter($keys, function (string $key) use ($retries): bool {
            $retry = $retries[self::RETRY_KEY.hash('sha256', $key)] ?? [];
            return (int) ($retry['until'] ?? 0) <= now()->timestamp;
        }));
        $sourceRows = EventSource::whereIn('key', $keys)->get(['key', 'last_fetched_at', 'last_succeeded_at'])->keyBy('key');
        $lastFetched = $sourceRows->mapWithKeys(fn ($source) => [$source->key => $source->last_fetched_at?->getTimestamp() ?? 0])->all();
        foreach ((array) $this->checkpointGet(self::ATTEMPTS_KEY, []) as $key => $attempted) {
            $lastFetched[$key] = max($lastFetched[$key] ?? 0, (int) $attempted);
        }
        usort($keys, fn ($left, $right) => [($lastFetched[$left] ?? 0), $left] <=> [($lastFetched[$right] ?? 0), $right]);

        // A long index may need several bounded passes to complete. Reserve
        // at most half the batch (and no more than two slots) for due partial
        // cycles before their first success or after twelve hours. Keep the
        // remaining slots in oldest-attempt order so other feeds still rotate.
        if ($limit > 1) {
            $partialKeys = [];
            foreach ($keys as $key) {
                $source = $sourceRows->get($key);
                if (! $source || ! $source->last_fetched_at
                    || ($source->last_succeeded_at && $source->last_succeeded_at->getTimestamp() > now('UTC')->subHours(12)->timestamp)
                    || ($lastFetched[$key] ?? 0) > now('UTC')->subMinutes(5)->timestamp) {
                    continue;
                }
                $progress = $this->checkpointGet('events:source-refresh:'.hash('sha256', $key));
                if (! is_array($progress) || ! is_array($progress['pages'] ?? null)
                    || ($progress['next_page'] ?? 0) < 1
                    || ($progress['next_page'] ?? 0) >= count($progress['pages'])) {
                    continue;
                }
                $partialKeys[] = $key;
                if (count($partialKeys) >= min(2, intdiv($limit, 2))) {
                    break;
                }
            }
            if ($partialKeys !== []) {
                $keys = [...$partialKeys, ...array_values(array_diff($keys, $partialKeys))];
            }
        }

        // Reserve at most one slot for a due, reviewed coverage priority. Other
        // sources retain the existing oldest-attempt fairness and all budgets.
        $queue = Cache::get(CalendarCoverageAudit::PRIORITY_KEY, []);
        if ($limit > 1 && is_array($queue) && is_array($queue['sources'] ?? null) && count($queue['sources']) <= 20) {
            try {
                $current = CarbonImmutable::parse($queue['expires_at'] ?? '', 'UTC')->gt(now('UTC'));
            } catch (Throwable) {
                $current = false;
            }
            if ($current) {
                foreach ($queue['sources'] as $priority) {
                    $key = is_array($priority) ? ($priority['key'] ?? null) : null;
                    if (! is_string($key) || ! in_array($key, $keys, true) || ($lastFetched[$key] ?? 0) > now('UTC')->subMinutes(15)->timestamp) {
                        continue;
                    }
                    $keys = [$key, ...array_values(array_diff($keys, [$key]))];
                    break;
                }
            }
        }

        return array_slice($keys, 0, $limit);
    }

    private function refresh(string $key, array $definition, array $pages, float $deadline, EventSource $source, EventSourceFetcher $fetcher, EventFeedParser $parser, AnnouncedEventImporter $importer, bool $dryRun): array
    {
        $cacheKey = 'events:source-refresh:'.hash('sha256', $key);
        $configuredPages = $pages;
        $hash = hash('sha256', json_encode([$pages, $definition['format'] ?? 'json', $definition['default_timezone'] ?? null, $definition['default_country_code'] ?? null,
            $definition['default_city'] ?? null, $definition['default_venue_name'] ?? null, $definition['exclude_patterns'] ?? [], $definition['include_categories'] ?? [], $definition['excluded_event_ids'] ?? [], $definition['organizer_required_location_prefix'] ?? null,
            $definition['verified_fixed_offset'] ?? null, $definition['allow_local_datetime'] ?? false], JSON_THROW_ON_ERROR));
        $state = $this->checkpointGet($cacheKey);
        if (! is_array($state) || ($state['pages_hash'] ?? null) !== $hash || ($state['next_page'] ?? 0) >= count($state['pages'] ?? $pages)) {
            $state = $this->freshState($hash, $pages);
        }
        $state = $this->upgradeDiagnostics($state);
        $pages = $state['pages'] ?? $pages;
        $report = ['status' => 'partial', 'created' => 0, 'updated' => 0, 'review' => 0, 'duplicates' => 0, 'protected' => 0, 'occurrences' => 0,
            'pages_processed' => 0, 'pages_total' => count($pages), 'next_page' => $state['next_page'] + 1, 'requests' => 0,
            'reviewed_exclusions' => 0, 'review_issues' => [], 'errors' => []];
        $cycleComplete = false;
        while ($report['pages_processed'] < self::MAX_PAGES_PER_SOURCE && microtime(true) < $deadline - 0.25) {
            // Do not start another remote request with too little of this
            // source's allocated pass left. It would time out locally and
            // mark a healthy calendar as failed. The saved page resumes on
            // the next rotation, while pending imported rows can still drain.
            $nextPage = $pages[$state['next_page']];
            $venueDetail = in_array($definition['format'] ?? '', ['venue-index-jsonld', 'finlandia-hall-public', 'hubber-venue-public'], true)
                && ! in_array($nextPage, $configuredPages, true);
            $minimumFetchBudget = $venueDetail ? 8.5 : (in_array($definition['format'] ?? '', ['hota-music-public', 'auditorio-nacional-public', 'teatro-colon-public'], true) ? 8.0 : 4.0);
            if ($state['pending'] === null && $deadline - microtime(true) < $minimumFetchBudget) {
                break;
            }
            $index = $state['next_page'];
            $page = $pages[$index];
            try {
                if ($state['pending'] === null) {
                    $report['requests']++;
                    // An optional venue-index detail can be slow or disappear.
                    // Bound it separately so one page cannot consume the entire
                    // source pass and prevent later verified announcements.
                    $venueDetail = in_array($definition['format'] ?? '', ['venue-index-jsonld', 'finlandia-hall-public', 'hubber-venue-public'], true)
                        && ! in_array($page, $configuredPages, true);
                    $pageDefinition = [...$definition, 'url' => $page,
                        '_timeout' => min($venueDetail ? 8.0 : 20.0, max(0.1, $deadline - microtime(true))),
                        '_dry_run' => $dryRun];
                    if ($venueDetail) {
                        [$body, $page] = $this->fetchCanonicalVenueDetail($pageDefinition, $fetcher, $deadline);
                    } else {
                        $body = $fetcher->fetch($pageDefinition);
                    }
                    $indexRows = ($definition['format'] ?? '') === 'venue-index-rows-jsonld';
                    $indexFormat = in_array($definition['format'] ?? '', ['venue-index-jsonld', 'venue-index-rows-jsonld', 'finlandia-hall-public'], true);
                    // A signed venue definition may name a second, explicitly
                    // verified index page. Treat it as an index rather than a
                    // detail so its linked announcements receive the same
                    // strict venue and date checks as page one.
                    $indexPage = $indexFormat && in_array($page, $configuredPages, true);
                    if ($indexPage) {
                        $nextLinks = app(VenueCalendarIndex::class)->details($body, $page, $definition['allowed_hosts'][0]);
                        if ($nextLinks === []) {
                            throw new RuntimeException('The verified venue index no longer links to event announcements.');
                        }
                    }
                    if ($indexPage && ! $indexRows) {
                        $rows = [];
                    } else {
                        $rows = $parser->parse($body, (($indexFormat && ($definition['format'] ?? '') !== 'finlandia-hall-public') || ($definition['format'] ?? '') === 'venue-jsonld-calendar') ? 'jsonld' : ($definition['format'] ?? 'json'), $page, [
                            'timezone' => $definition['default_timezone'] ?? 'UTC', 'country_code' => $definition['default_country_code'] ?? null,
                            'city' => $definition['default_city'] ?? null, 'venue_name' => $definition['default_venue_name'] ?? null,
                            'exclude_patterns' => $definition['exclude_patterns'] ?? [],
                            'include_categories' => $definition['include_categories'] ?? [],
                            'excluded_event_ids' => $definition['excluded_event_ids'] ?? [],
                            'organizer_calendar' => $definition['organizer_calendar'] ?? false,
                            'organizer_required_location_prefix' => $definition['organizer_required_location_prefix'] ?? null,
                            'allowed_hosts' => $definition['allowed_hosts'] ?? [],
                            'organizer_geo_anchor' => $definition['organizer_geo_anchor'] ?? null,
                            'country_names' => $definition['country_names'] ?? [],
                            'event_id_from_url' => $definition['event_id_from_url'] ?? false,
                            'verified_fixed_offset' => $definition['verified_fixed_offset'] ?? null,
                            'verified_venue_identity' => $definition['verified_venue_identity'] ?? null,
                            'artwork_hosts' => $definition['artwork_hosts'] ?? [],
                            'ticket_hosts' => $definition['ticket_hosts'] ?? [],
                            'default_venue_address' => $definition['default_venue_address'] ?? null,
                            'aeg_calendar_url' => $definition['url'] ?? null,
                            'aeg_venue_id' => $definition['aeg_venue_id'] ?? null,
                            'aeg_feed_address_line' => $definition['aeg_feed_address_line'] ?? null,
                            'spektrix_client' => $definition['spektrix_client'] ?? null,
                            'spektrix_venue_id' => $definition['spektrix_venue_id'] ?? null,
                            'spektrix_venue_address' => $definition['spektrix_venue_address'] ?? null,
                            'cineamo_cinema_id' => $definition['cineamo_cinema_id'] ?? null,
                            'allow_local_datetime' => $definition['allow_local_datetime'] ?? false,
                            'match_wall_timezone' => $definition['allow_local_datetime'] ?? false,
                            'only_source_url' => $venueDetail ? $page : null,
                            'source_key' => $key, '_deadline' => $deadline,
                        ]);
                        if ($indexPage && $indexRows) {
                            $linked = array_fill_keys(array_map(static fn ($url) => rtrim(strtok($url, '?'), '/'), $nextLinks), true);
                            $before = count($rows);
                            $rows = array_values(array_filter($rows, static function ($row) use ($linked) {
                                $url = is_array($row) ? ($row['source_url'] ?? null) : null;
                                return is_string($url)
                                    && isset($linked[rtrim(strtok($url, '?'), '/')]);
                            }));
                            if ($before > count($rows)) {
                                $report['reviewed_exclusions'] += $before - count($rows);
                                $state['cycle_reviewed_exclusions'] += $before - count($rows);
                                $this->note($state, $report, $index,
                                    'An Event row was not linked by the verified official calendar index.', true);
                            }
                        }
                        if ($indexFormat) {
                            // A venue archive can link years of past nights. They
                            // are evidence of the calendar, not fresh listings.
                            $rows = array_values(array_filter($rows, static function ($row) {
                                if (! is_array($row) || ! is_string($row['end_date'] ?? null)) {
                                    return true;
                                }
                                try {
                                    return CarbonImmutable::parse($row['end_date'] ?? null)->gt(now());
                                } catch (Throwable) {
                                    return true; // Let the normalizer review malformed dates.
                                }
                            }));
                            foreach ($rows as &$row) {
                                if (! is_string($row['artwork_url'] ?? null)) {
                                    continue;
                                }
                                $row['artwork_url'] = $this->squarespaceArtworkRedirect(
                                    $row['artwork_url'], $definition, $fetcher, $deadline
                                );
                                try {
                                    app(SourceUrlPolicy::class)->validate($row['artwork_url'], $definition['artwork_hosts'] ?? []);
                                } catch (Throwable) {
                                    // A newly added venue image host is not yet
                                    // verified. Keep the dated event, but never
                                    // download or display the untrusted artwork.
                                    $row['artwork_url'] = null;
                                    $this->note($state, $report, $index, 'Event artwork needs a verified HTTPS image host.', true);
                                    $report['reviewed_exclusions']++;
                                    $state['cycle_reviewed_exclusions']++;
                                }
                            }
                            unset($row);
                        }
                    }
                    if ($indexFormat || ($definition['format'] ?? '') === 'venue-jsonld-calendar') {
                        // A verified calendar can use a different ticket seller
                        // for a later show. Keep the venue-bound dated event,
                        // but never publish an unreviewed booking destination.
                        foreach ($rows as &$row) {
                            if (! is_string($row['external_ticket_url'] ?? null)) {
                                continue;
                            }
                            try {
                                app(SourceUrlPolicy::class)->validate($row['external_ticket_url'], $definition['ticket_hosts'] ?? []);
                            } catch (Throwable) {
                                $row['external_ticket_url'] = null;
                                $report['reviewed_exclusions']++;
                                $state['cycle_reviewed_exclusions']++;
                                $this->note($state, $report, $index, 'An event booking link needs a verified HTTPS destination.', true);
                            }
                        }
                        unset($row);
                    }
                    $issues = $indexPage && ! $indexRows ? [] : (method_exists($parser, 'reviewIssues') ? $parser->reviewIssues() : []);
                    $reviewCount = $indexPage && ! $indexRows ? 0 : max(count($issues), method_exists($parser, 'reviewedExclusions') ? $parser->reviewedExclusions() : 0);
                    $report['reviewed_exclusions'] += $reviewCount;
                    $state['cycle_reviewed_exclusions'] += $reviewCount;
                    foreach ($issues as $issue) {
                        $this->note($state, $report, $index, (string) $issue, true);
                    }
                    if (($definition['format'] ?? '') === 'egotickets-public' && method_exists($parser, 'nextPageUrls')) {
                        foreach ($parser->nextPageUrls() as $next) {
                            app(SourceUrlPolicy::class)->validate($next, $definition['allowed_hosts'] ?? []);
                            if (! in_array($next, $pages, true) && count($pages) < EgoticketsPublicCalendar::MAX_PAGES) {
                                $pages[] = $next;
                            }
                        }
                        $state['pages'] = $pages;
                        $report['pages_total'] = count($pages);
                    }
                    if (($definition['format'] ?? '') === 'tribe-rest') {
                        foreach ($parser->nextPageUrls() as $next) {
                            $next = app(TribeRestCalendar::class)->pageUrl($next, $definition['allowed_hosts'][0]);
                            if (! in_array($next, $pages, true) && count($pages) < TribeRestCalendar::MAX_PAGES) {
                                $pages[] = $next;
                            }
                        }
                        $state['pages'] = $pages;
                        $report['pages_total'] = count($pages);
                    }
                    if (($definition['format'] ?? '') === 'zalgirio-webflow') {
                        foreach ($parser->nextPageUrls() as $next) {
                            app(SourceUrlPolicy::class)->validate($next, $definition['allowed_hosts'] ?? []);
                            if (! in_array($next, $pages, true) && count($pages) < 5) {
                                $pages[] = $next;
                            }
                        }
                        $state['pages'] = $pages;
                        $report['pages_total'] = count($pages);
                    }
                    if (($definition['format'] ?? '') === 'casa-da-musica-public') {
                        foreach ($parser->nextPageUrls() as $next) {
                            app(SourceUrlPolicy::class)->validate($next, $definition['allowed_hosts'] ?? []);
                            if (! in_array($next, $pages, true) && count($pages) < \App\Services\EventSources\CasaDaMusicaCalendar::MAX_PAGES) {
                                $pages[] = $next;
                            }
                        }
                        $state['pages'] = $pages;
                        $report['pages_total'] = count($pages);
                    }
                    if (($definition['format'] ?? '') === 'verified-spektrix-venue') {
                        foreach ($parser->nextPageUrls() as $next) {
                            app(SourceUrlPolicy::class)->validate($next, $definition['allowed_hosts'] ?? []);
                            if (! in_array($next, $pages, true) && count($pages) < 20) {
                                $pages[] = $next;
                            }
                        }
                        $state['pages'] = $pages;
                        $report['pages_total'] = count($pages);
                    }
                    if (($definition['format'] ?? '') === 'hota-music-public') {
                        foreach ($parser->nextPageUrls() as $next) {
                            app(SourceUrlPolicy::class)->validate($next, $definition['allowed_hosts'] ?? []);
                            if (! in_array($next, $pages, true) && count($pages) < \App\Services\EventSources\HotaMusicCalendar::MAX_BATCHES) {
                                $pages[] = $next;
                            }
                        }
                        $state['pages'] = $pages;
                        $report['pages_total'] = count($pages);
                    }
                    if (($definition['format'] ?? '') === 'auditorio-nacional-public') {
                        foreach ($parser->nextPageUrls() as $next) {
                            app(SourceUrlPolicy::class)->validate($next, $definition['allowed_hosts'] ?? []);
                            if (! in_array($next, $pages, true) && count($pages) < \App\Services\EventSources\AuditorioNacionalCalendar::MAX_BATCHES) {
                                $pages[] = $next;
                            }
                        }
                        $state['pages'] = $pages;
                        $report['pages_total'] = count($pages);
                    }
                    if (($definition['format'] ?? '') === 'teatro-colon-public') {
                        foreach ($parser->nextPageUrls() as $next) {
                            app(SourceUrlPolicy::class)->validate($next, $definition['allowed_hosts'] ?? []);
                            if (! in_array($next, $pages, true) && count($pages) < \App\Services\EventSources\TeatroColonCalendar::MAX_BATCHES) {
                                $pages[] = $next;
                            }
                        }
                        $state['pages'] = $pages;
                        $report['pages_total'] = count($pages);
                    }
                    if (($definition['format'] ?? '') === 'hubber-venue-public' && $page === $definition['url']) {
                        foreach ($parser->nextPageUrls() as $next) {
                            app(SourceUrlPolicy::class)->validate($next, $definition['allowed_hosts'] ?? []);
                            if (! in_array($next, $pages, true) && count($pages) < 1 + \App\Services\EventSources\HubberVenueCalendar::MAX_DETAILS) {
                                $pages[] = $next;
                            }
                        }
                        $state['pages'] = $pages;
                        $report['pages_total'] = count($pages);
                    }
                    if ($indexPage && ! $indexRows) {
                        foreach ($nextLinks as $next) {
                            // Keep a hard source-wide cap even when a signed
                            // definition supplies several agenda indexes.
                            if (! in_array($next, $pages, true) && count($pages) < min(40, count($configuredPages) * (1 + VenueCalendarIndex::MAX_DETAILS))) {
                                $pages[] = $next;
                            }
                        }
                        $state['pages'] = $pages;
                        $report['pages_total'] = count($pages);
                    }
                    $state['pending'] = ['rows' => $rows, 'offset' => 0];
                    $this->persist($cacheKey, $state, $dryRun);
                }
                $pending = &$state['pending'];
                while ($pending['offset'] < count($pending['rows'])) {
                    if (microtime(true) >= $deadline - 0.25) {
                        break 2;
                    }
                    $chunk = array_slice($pending['rows'], $pending['offset'], self::IMPORT_CHUNK);
                    $result = $importer->import($key, $chunk, $dryRun);
                    if (in_array($definition['format'] ?? '', ['venue-jsonld-calendar', 'venue-index-jsonld', 'venue-index-rows-jsonld', 'finlandia-hall-public', 'porgy-public', 'phoenix-public', 'hubber-venue-public'], true)) {
                        $state['cycle_imported'] = ($state['cycle_imported'] ?? 0) + $result['created'] + $result['updated'];
                    }
                    foreach (['created', 'updated', 'review', 'duplicates', 'protected', 'occurrences'] as $counter) {
                        $report[$counter] += $result[$counter];
                    }
                    $report['reviewed_exclusions'] += $result['review'];
                    $state['cycle_reviewed_exclusions'] += $result['review'];
                    foreach ($result['errors'] as $error) {
                        $this->note($state, $report, $index, $error, true);
                    }
                    $pending['offset'] += count($chunk);
                    $this->persist($cacheKey, $state, $dryRun);
                }
                unset($pending);
            } catch (SourceProviderCooldown $exception) {
                $this->persist($cacheKey, $state, $dryRun);
                if (! $dryRun && $state['cycle_error_notes'] !== []) {
                    $source->update(['last_error' => implode("\n", $state['cycle_error_notes'])]);
                }
                throw $exception;
            } catch (SourcePagePending $exception) {
                if ($exception->failed) {
                    $this->note($state, $report, $index, $exception->getMessage());
                }
                $this->persist($cacheKey, $state, $dryRun);
                break; // Keep the exact page; its private bounded detail cursor will resume.
            } catch (Throwable $exception) {
                // SQLite may be briefly held by another scheduled writer. Keep
                // the exact uncommitted row and page so the next rotation can
                // resume without fetching or skipping the remaining events.
                // A persistent lock still becomes a visible source failure.
                if ($exception instanceof QueryException && DB::connection()->getDriverName() === 'sqlite'
                    && $exception->getPrevious() instanceof \PDOException
                    && in_array((int) ($exception->getPrevious()->errorInfo[1] ?? 0), [5, 517], true)
                    && $state['pending'] !== null && (int) ($state['lock_retries'][$index] ?? 0) < 2) {
                    $state['lock_retries'][$index] = (int) ($state['lock_retries'][$index] ?? 0) + 1;
                    $this->persist($cacheKey, $state, $dryRun);
                    break;
                }
                if ($venueDetail && $this->isTransientVenueDetail($exception)
                    && (int) ($state['detail_retries'][$index] ?? 0) < 1) {
                    // A single optional detail timeout must not restart a
                    // long official index from page one. Retry the exact URL
                    // once next pass, then expose a genuine second failure.
                    $state['detail_retries'][$index] = 1;
                    $this->persist($cacheKey, $state, $dryRun);
                    break;
                }
                if (in_array($definition['format'] ?? '', ['venue-index-jsonld', 'finlandia-hall-public', 'hubber-venue-public'], true) && $page !== $definition['url']
                    && ($this->isStaleVenueDetail($exception)
                        || (($definition['format'] ?? '') === 'hubber-venue-public'
                            && str_starts_with($exception->getMessage(), 'Source returned HTTP 403;')))) {
                    // A stale or non-event link on an official calendar is a
                    // reviewed exclusion. It cannot make an otherwise empty
                    // venue cycle look like a healthy refreshed source.
                    $state['cycle_stale_links'] = ($state['cycle_stale_links'] ?? 0) + 1;
                    $state['cycle_reviewed_exclusions']++;
                    $report['reviewed_exclusions']++;
                    $this->note($state, $report, $index, $exception->getMessage(), true);
                } else {
                    $state['cycle_failed'] = true;
                    $this->note($state, $report, $index, $exception->getMessage());
                }
            }
            unset($state['detail_retries'][$index]);
            unset($state['lock_retries'][$index]);
            $state['pending'] = null;
            $state['next_page']++;
            $report['pages_processed']++;
            if ($state['next_page'] >= count($pages)) {
                if (in_array($definition['format'] ?? '', ['venue-jsonld-calendar', 'venue-index-jsonld', 'venue-index-rows-jsonld', 'finlandia-hall-public', 'porgy-public', 'phoenix-public', 'hubber-venue-public'], true)
                    && ($state['cycle_imported'] ?? 0) === 0) {
                    $state['cycle_failed'] = true;
                    $this->note($state, $report, $index, 'No verified current event survived the official calendar.');
                }
                $cycleComplete = true;
                $report['status'] = $state['cycle_failed'] || $state['cycle_error_notes'] !== [] ? 'completed_with_errors'
                    : ($state['cycle_review_notes'] !== [] || $state['cycle_reviewed_exclusions'] > 0 ? 'completed_with_review' : 'completed');
                if (! $dryRun) {
                    $source->update(['last_succeeded_at' => $state['cycle_failed'] ? $source->last_succeeded_at : now(),
                        'last_error' => $state['cycle_error_notes'] === []
                            ? ($state['cycle_failed'] ? 'Source refresh cycle did not complete cleanly.' : null)
                            : implode("\n", $state['cycle_error_notes'])]);
                }
                $this->diagnostics($key, $state, $report['status'], true, $dryRun);
                $report['cycle_reviewed_exclusions'] = $state['cycle_reviewed_exclusions'];
                $state = $this->freshState($hash, $configuredPages);
                $this->persist($cacheKey, $state, $dryRun);
                break;
            }
            $this->persist($cacheKey, $state, $dryRun);
        }
        if (! $cycleComplete) {
            if (! $dryRun && $state['cycle_error_notes'] !== []) {
                $source->update(['last_error' => implode("\n", $state['cycle_error_notes'])]);
            }
            $this->diagnostics($key, $state, $report['status'], false, $dryRun);
            $report['cycle_reviewed_exclusions'] = $state['cycle_reviewed_exclusions'];
        }
        $report['next_page'] = $cycleComplete ? 1 : $state['next_page'] + 1;
        $report['pending_events'] = $state['pending'] === null ? 0 : count($state['pending']['rows']) - $state['pending']['offset'];
        $report['cycle_complete'] = $cycleComplete;

        return $report;
    }

    private function freshState(string $hash, array $pages): array
    {
        return ['pages_hash' => $hash, 'pages' => $pages, 'next_page' => 0, 'cycle_failed' => false,
            'cycle_error_notes' => [], 'cycle_review_notes' => [], 'cycle_reviewed_exclusions' => 0,
            'cycle_imported' => 0, 'cycle_stale_links' => 0, 'pending' => null];
    }

    private function isStaleVenueDetail(Throwable $exception): bool
    {
        $message = $exception->getMessage();

        return $message === 'No structured Event announcements were found.'
            || $message === 'The source contains invalid JSON.'
            // An oversized optional event page cannot be read safely. Hold
            // that page for review while other verified shows can refresh.
            || $message === 'The source response is too large.'
            || str_starts_with($message, 'Source returned HTTP 404;')
            || str_starts_with($message, 'Source returned HTTP 410;');
    }

    private function isTransientVenueDetail(Throwable $exception): bool
    {
        $message = $exception->getMessage();

        return str_contains($message, 'cURL error 28:')
            || $message === 'Source fetch budget exhausted during DNS resolution.';
    }

    /** Follow only a short HTTPS canonical chain on the verified venue host. */
    private function fetchCanonicalVenueDetail(array $definition, EventSourceFetcher $fetcher, float $deadline): array
    {
        $url = $definition['url'];
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        $stop = min($deadline, microtime(true) + (float) ($definition['_timeout'] ?? 8.0));
        $seen = [];
        for ($hop = 0; $hop <= 2; $hop++) {
            if (isset($seen[$url]) || $stop - microtime(true) < .3) {
                throw new RuntimeException('The official event detail redirect exhausted its bounded check.');
            }
            $seen[$url] = true;
            try {
                return [$fetcher->fetch([...$definition, 'url' => $url,
                    '_timeout' => $stop - microtime(true)]), $url];
            } catch (SourceRedirect $redirect) {
                if ($hop === 2 || ! in_array($redirect->status, [301, 302, 307, 308], true)
                    || strlen($redirect->location) > 2048
                    || preg_match('/[\x00-\x20\x7F]/', $redirect->location)) {
                    throw $redirect;
                }
                $target = (string) UriResolver::resolve(new Uri($url), new Uri($redirect->location));
                if (strtolower((string) parse_url($target, PHP_URL_HOST)) !== $host
                    || parse_url($target, PHP_URL_PORT) !== null) {
                    throw $redirect;
                }
                app(SourceUrlPolicy::class)->validate($target, [$host]);
                if (in_array((string) parse_url($target, PHP_URL_PATH), ['', '/'], true)) {
                    throw new RuntimeException('No structured Event announcements were found.');
                }
                $url = $target;
            }
        }

        throw new RuntimeException('The official event detail redirect exhausted its bounded check.');
    }

    private function persist(string $key, array $state, bool $dryRun): void
    {
        if (! $dryRun) {
            $this->checkpointPut($key, $state);
        }
    }

    /** The discovery state table also holds source cursors and retry deadlines. */
    private function checkpointGet(string $key, mixed $default = null): mixed
    {
        return $this->checkpointStore()->get($key, $default);
    }

    private function checkpointPut(string $key, mixed $value, ?int $expiresAt = null): void
    {
        $this->checkpointStore()->put($key, $value, $expiresAt);
    }

    private function checkpointForget(string $key): void
    {
        $this->checkpointStore()->forget($key);
    }

    private function checkpointStore(): SourceRefreshCheckpoint
    {
        return $this->checkpoints ??= app(SourceRefreshCheckpoint::class);
    }

    private function note(array &$state, array &$report, int $index, string $message, bool $review = false): void
    {
        $note = 'Configured page '.($index + 1).': '.mb_substr($message, 0, 300);
        $stateField = $review ? 'cycle_review_notes' : 'cycle_error_notes';
        $reportField = $review ? 'review_issues' : 'errors';
        if (count($state[$stateField]) < 20 && ! in_array($note, $state[$stateField], true)) {
            $state[$stateField][] = $note;
        }
        if (count($report[$reportField]) < 20 && ! in_array($note, $report[$reportField], true)) {
            $report[$reportField][] = $note;
        }
    }

    /** Follow only a verified publisher's old Squarespace image to its own HTTPS CDN path. */
    private function squarespaceArtworkRedirect(string $url, array $definition, EventSourceFetcher $fetcher, float $deadline): string
    {
        if (! preg_match('~^https://static1\.squarespace\.com/static/([a-f0-9]{24})/~i', $url, $site)
            || ! in_array('images.squarespace-cdn.com', $definition['artwork_hosts'] ?? [], true)
            || ! in_array('/content/'.$site[1].'/', (array) ($definition['artwork_host_path_prefixes']['images.squarespace-cdn.com'] ?? []), true)
            || microtime(true) >= $deadline - .5) {
            return $url;
        }
        try {
            $fetcher->fetch(['url' => $url, 'allowed_hosts' => ['static1.squarespace.com'],
                '_timeout' => min(4, $deadline - microtime(true) - .25)]);
        } catch (SourceRedirect $redirect) {
            if (! in_array($redirect->status, [301, 302, 307, 308], true)
                || strlen($redirect->location) > 2048 || preg_match('/[\x00-\x20\x7F]/', $redirect->location)) {
                return $url;
            }
            try {
                $target = (string) UriResolver::resolve(new Uri($url), new Uri($redirect->location));
                app(SourceUrlPolicy::class)->validate($target, ['images.squarespace-cdn.com']);
                if (str_starts_with((string) parse_url($target, PHP_URL_PATH), '/content/'.$site[1].'/')) {
                    return $target;
                }
            } catch (Throwable) {
                return $url;
            }
        } catch (Throwable) {
            // The announcement remains publishable without unverified artwork.
        }

        return $url;
    }

    private function upgradeDiagnostics(array $state): array
    {
        if (! array_key_exists('cycle_review_notes', $state)) {
            $state['cycle_error_notes'] = $state['cycle_review_notes'] = [];
            foreach ($state['cycle_notes'] ?? [] as $note) {
                $error = $state['cycle_failed'] || str_contains($note, 'A public calendar detail is temporarily unavailable; saved progress will resume.');
                $state[$error ? 'cycle_error_notes' : 'cycle_review_notes'][] = $note;
            }
            $state['cycle_reviewed_exclusions'] = count($state['cycle_review_notes']);
            unset($state['cycle_notes']);
        }

        return $state;
    }

    private function diagnostics(string $key, array $state, string $status, bool $complete, bool $dryRun): void
    {
        if ($dryRun) {
            return;
        }
        $cacheKey = 'events:source-refresh:diagnostics:'.hash('sha256', $key);
        $previous = Cache::get($cacheKey, []);
        $current = ['at' => now('UTC')->toIso8601String(), 'status' => $status, 'cycle_complete' => $complete,
            'reviewed_exclusions' => $state['cycle_reviewed_exclusions'], 'review_issues' => $state['cycle_review_notes'], 'errors' => $state['cycle_error_notes']];
        Cache::put($cacheKey, $current + ['last_completed' => $complete ? $current : ($previous['last_completed'] ?? null)], now()->addDays(7));
    }
}
