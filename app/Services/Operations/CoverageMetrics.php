<?php

namespace App\Services\Operations;

use App\Services\EventSources\DiscoveredSourceTrust;
use App\Services\EventSources\CalendarSourceUpgrade;
use App\Services\EventSources\EventArtwork;
use App\Services\EventSources\VenueCalendarDiscovery;
use App\Services\SEO\CityEventGuideCatalog;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Aggregate outcomes only; customer identities and message bodies never enter reports. */
final class CoverageMetrics
{
    public function collect(): array
    {
        $coverage = ['upcoming' => 0, 'with_flyers' => 0, 'missing_flyers' => 0, 'countries' => [], 'cities' => [], 'searchable_city_guides' => 0, 'automatic_sources' => 0, 'manual_sources' => 0, 'healthy_automatic_sources_24h' => 0, 'automatic_sources_never_succeeded' => 0, 'automatic_source_failures' => 0, 'verified_sources_attempted_24h' => 0, 'attempted_without_completed_cycle_24h' => 0, 'sources_refreshed_24h' => 0, 'verified_indexed_calendars_24h' => 0, 'repeatable_without_upcoming_24h' => 0, 'source_failures' => 0];
        if (Schema::hasTable('events') && Schema::hasColumn('events', 'country_code')) {
            $query = DB::table('events')->where('status', 'approved')->where('end_date', '>=', now());
            if (Schema::hasColumn('events', 'deleted_at')) {
                $query->whereNull('deleted_at');
            }
            $events = $query->get(['country_code', 'city', 'banner_image']);
            $coverage['upcoming'] = $events->count();
            $coverage['with_flyers'] = $events->filter(fn ($event) => $this->isFlyer($event->banner_image))->count();
            $coverage['missing_flyers'] = $coverage['upcoming'] - $coverage['with_flyers'];
            $coverage['countries'] = $events->groupBy(fn ($event) => $event->country_code ?: 'Unknown')->map->count()->sortDesc()->all();
            $coverage['cities'] = $events->groupBy(fn ($event) => ($event->city ?: 'Unspecified city').' / '.($event->country_code ?: 'Unknown'))->map->count()->sortDesc()->all();
            $coverage['searchable_city_guides'] = count(app(CityEventGuideCatalog::class)->entries());
        }
        $definitions = array_replace(app(DiscoveredSourceTrust::class)->definitions(), config('event_sources.sources', []));
        $automaticKeys = [];
        foreach ($definitions as $key => $definition) {
            if (empty($definition['enabled'])) {
                continue;
            }
            $coverage[($definition['fetch_enabled'] ?? true) ? 'automatic_sources' : 'manual_sources']++;
            if (($definition['fetch_enabled'] ?? true) && ! empty($definition['official']) && ! empty($definition['auto_publish'])) {
                $automaticKeys[] = $key;
            }
        }
        $healthySourceHosts = [];
        if (Schema::hasTable('event_sources')) {
            $sourceRows = DB::table('event_sources')->whereIn('key', $automaticKeys)
                ->get(['key', 'enabled', 'is_official', 'verified_at', 'last_fetched_at', 'last_succeeded_at', 'last_error'])->keyBy('key');
            $freshSince = now()->subDay()->toDateTimeString();
            foreach ($automaticKeys as $key) {
                $source = $sourceRows->get($key);
                if (! $source || ! $source->last_succeeded_at) {
                    $coverage['automatic_sources_never_succeeded']++;
                }
                if ($source && trim((string) $source->last_error) !== '') {
                    $coverage['automatic_source_failures']++;
                }
                if ($source && $source->enabled && $source->is_official && $source->verified_at
                    && $source->last_fetched_at !== null && $source->last_fetched_at >= $freshSince) {
                    $coverage['verified_sources_attempted_24h']++;
                    if (! $source->last_succeeded_at || $source->last_succeeded_at < $freshSince) {
                        $coverage['attempted_without_completed_cycle_24h']++;
                    }
                }
                if ($source && $source->enabled && $source->is_official && $source->verified_at
                    && $source->last_succeeded_at >= $freshSince
                    && trim((string) $source->last_error) === '') {
                    $coverage['healthy_automatic_sources_24h']++;
                }
            }
            $coverage['sources_refreshed_24h'] = DB::table('event_sources')->where('last_succeeded_at', '>=', now()->subDay())->count();
            // Count repeatable official feeds that actually refreshed. A single
            // event's JSON-LD page or a one-off JSON import is not a calendar.
            $repeatable = DB::table('event_sources')
                ->where('enabled', true)->where('is_official', true)->where('auto_publish', true)->whereNotNull('verified_at')
                ->where('last_succeeded_at', '>=', now()->subDay())
                ->where(static fn ($query) => $query->whereNull('last_error')->orWhere('last_error', ''))
                ->whereIn('format', ['venue-index-jsonld', 'venue-index-rows-jsonld', 'venue-jsonld-calendar', 'porgy-public', 'phoenix-public', 'ics', 'white-rock-public', 'guildhall-trust-public', 'zalgirio-webflow', 'riviera-webflow', 'anklam-rsc', 'pumpwerk-public', 'silverbird-weekly', 'cine-glauber-public', 'cine-moon-public', 'shanklin-public', 'zenith-caen-public', 'casa-da-musica-public', 'hubber-venue-public', 'mc93-public', 'tnp-villeurbanne-public', 'movistar-arena-public', 'arena-guadalajara-public', 'etihad-arena-public', 'grandwest-public', 'verified-spektrix-venue', 'georgia-theatre-axs', 'qncc-public', 'hota-music-public', 'auditorio-nacional-public', 'teatro-colon-public', 'afas-live-public', 'haus-beda-public', 'cow-palace-public', 'tennessee-theatre-public', 'alamodome-public', 'cineamo-programme', 'frida-cinema-public', 'filmhaus-sb-public', 'cinesala-programme', 'reine-blanche-public', 'tanglewood-public', 'sub-rooms-public', 'city-recital-hall-public', 'aeg-official-calendar', 'heartfelt-public', 'horseshoe-public', 'tribe-rest',
                    'eventon', 'moshtix', 'egotickets-public', 'veetickets-public', 'gplus-public', 'teapp-public', 'act-calendar', 'grianan-public', 'vendelbohus-public', 'ottawa-little-theatre-public', 'three-arena-public', 'national-concert-hall-public', 'music-hall-portsmouth-public', 'somerville-theatre-public', 'mayo-arts-public', 'bamberg-marionette-public', 'finlandia-hall-public', 'bridgeworks-public', 'helsinki-city-theatre-public', 'oslo-concert-hall-public', 'grieghallen-public', 'st-giles-public', 'squarespace-venue-json', 'universal-sydney-public']);
            $healthyRepeatable = (clone $repeatable)->count();
            $hasDeletedAt = Schema::hasColumn('events', 'deleted_at');
            $coverage['verified_indexed_calendars_24h'] = $repeatable->whereExists(static function ($query) use ($hasDeletedAt) {
                $query->selectRaw('1')->from('event_source_records')
                    ->join('events', 'events.id', '=', 'event_source_records.event_id')
                    ->whereColumn('event_source_records.event_source_id', 'event_sources.id')
                    ->where('events.status', 'approved')->where('events.end_date', '>=', now());
                if ($hasDeletedAt) {
                    $query->whereNull('events.deleted_at');
                }
            })->count();
            // A held discovery candidate can later be converted by a reviewed
            // first-party adapter. Keep it distinct from worker-verified hosts,
            // but do not keep reporting that now-healthy host as still held.
            foreach ((clone $repeatable)->get(['url']) as $source) {
                $host = strtolower((string) parse_url((string) $source->url, PHP_URL_HOST));
                $host = preg_replace('/^www\./', '', $host);
                if ($host !== '') {
                    $healthySourceHosts[$host] = true;
                }
            }
            $coverage['repeatable_without_upcoming_24h'] = max(0, $healthyRepeatable - $coverage['verified_indexed_calendars_24h']);
            $coverage['source_failures'] = DB::table('event_sources')->whereNotNull('last_error')->where('last_error', '!=', '')->count();
        }
        $discovery = Cache::get(VenueCalendarDiscovery::HEALTH_KEY);
        $coverage['discovery'] = is_array($discovery) ? array_intersect_key($discovery, array_flip([
            'status', 'at', 'attempted', 'verified_sources', 'events_imported', 'held_for_review', 'hosts_attempted_today',
            'new_verified_sources_today', 'events_imported_today', 'queued_candidates', 'geoapify_leads_queued', 'next_provider_attempt_at', 'paid_api_requests',
            'markets_configured', 'markets_sampled',
        ])) : null;
        $coverage['geoapify_venue_api_calls_today'] = (int) Cache::get('events:geoapify-leads:budget:'.gmdate('Y-m-d'), 0);
        $coverage['discovery_funnel_7d'] = $this->discoveryFunnel($healthySourceHosts);
        $organizer = Cache::get('events:organizer-ics:health');
        $coverage['organizer_discovery'] = is_array($organizer) ? array_intersect_key($organizer, array_flip([
            'attempted', 'verified', 'events_imported', 'held', 'hold_reasons',
        ])) : null;
        $upgrade = Cache::get(CalendarSourceUpgrade::HEALTH_KEY);
        $coverage['calendar_upgrade'] = is_array($upgrade) ? array_intersect_key($upgrade, array_flip([
            'at', 'status', 'attempted', 'upgraded', 'held',
        ])) : null;
        $artwork = Cache::get('events:artwork-recovery:last-run');
        $coverage['artwork_recovery'] = is_array($artwork) ? array_intersect_key($artwork, array_flip([
            'at', 'scanned', 'audit_partial', 'queued', 'attempted', 'recovered', 'needs_review', 'protected', 'open_cases', 'latest_cache_failures',
        ])) : null;
        $audit = Cache::get(CalendarCoverageAudit::HEALTH_KEY);
        $coverage['calendar_audit'] = is_array($audit) ? array_intersect_key($audit, array_flip([
            'at', 'status', 'targets', 'low_coverage_areas', 'venue_gaps', 'stale_or_failed_feeds', 'feeds_with_review', 'daily_gap_days', 'dates_with_ongoing_events', 'published_today', 'publication_tracking_available', 'no_new_publication_areas', 'refresh_priority',
        ])) : null;
        $previews = Cache::get('news:event-previews:last-run');
        $coverage['event_previews'] = is_array($previews) ? array_intersect_key($previews, array_flip([
            'at', 'created', 'updated', 'held', 'protected', 'unchanged', 'skipped', 'scanned', 'paid_api_requests',
        ])) : null;
        $coverage['event_preview_articles'] = Schema::hasColumn('news_articles', 'source_event_id')
            ? DB::table('news_articles')->whereNotNull('source_event_id')->where('is_published', true)->where('published_at', '<=', now())->count() : 0;

        $outreach = ['target' => max(300, (int) config('services.outreach.daily_target', 300)), 'contacted_today' => 0, 'ready' => 0, 'followups_due' => 0, 'new_prospects_7_days' => 0, 'replied' => 0, 'converted' => 0, 'discovery' => Cache::get('growth:discovery-status')];
        if (Schema::hasTable('outreach_prospects')) {
            $outreach['contacted_today'] = DB::table('outreach_prospects')->whereDate('last_contacted_at', now('Africa/Accra')->toDateString())->count();
            $outreach['ready'] = DB::table('outreach_prospects')->where('status', 'ready')->whereNull('opted_out_at')->whereNull('first_contacted_at')->count();
            $outreach['followups_due'] = DB::table('outreach_prospects')->where('status', 'contacted')->whereNull('opted_out_at')->where('next_follow_up_at', '<=', now())->count();
            $outreach['new_prospects_7_days'] = DB::table('outreach_prospects')->where('created_at', '>=', now()->subDays(7))->count();
            foreach (['replied', 'converted'] as $status) {
                $outreach[$status] = DB::table('outreach_prospects')->where('status', $status)->count();
            }
        }
        $outreach['target_shortfall'] = max(0, $outreach['target'] - $outreach['contacted_today']);

        $traffic = ['today_views' => 0, 'yesterday_views' => 0, 'seven_day_views' => 0,
            'today_visits' => 0, 'yesterday_visits' => 0, 'seven_day_visits' => 0,
            'today_first_touch_recovered' => 0,
            'today_page_views_by_section' => [], 'today_first_visits_by_section' => [],
            'today_section_visits' => [], 'seven_day_section_visits' => [],
            'today_visit_sources' => [], 'seven_day_visit_sources' => [],
            'today_social_platform_visits' => [], 'seven_day_social_platform_visits' => [],
            'today_interest_clicks' => [], 'seven_day_interest_clicks' => [],
            'today_search_submissions' => 0, 'today_search_no_results' => 0, 'today_search_results_by_group' => [],
            'seven_day_search_referrals' => 0, 'seven_day_search_visits' => 0,
            'seven_day_search_pages_by_section' => [], 'seven_day_search_first_visits_by_section' => []];
        $durableTraffic = Schema::hasTable('growth_daily_metrics');
        for ($daysAgo = 0; $daysAgo < 7; $daysAgo++) {
            $day = now('UTC')->subDays($daysAgo)->toDateString();
            $sample = ($durableTraffic ? app(GrowthMetricStore::class)->forDay($day) : null)
                ?? Cache::get('growth:metrics:'.$day, []);
            if (! is_array($sample)) {
                continue;
            }
            $views = max(0, (int) ($sample['views'] ?? 0));
            $visits = max(0, (int) ($sample['visits'] ?? 0));
            if ($daysAgo === 0) $traffic['today_views'] = $views;
            if ($daysAgo === 1) $traffic['yesterday_views'] = $views;
            if ($daysAgo === 0) $traffic['today_visits'] = $visits;
            if ($daysAgo === 0) $traffic['today_first_touch_recovered'] = max(0, (int) ($sample['first_touch_recovered'] ?? 0));
            if ($daysAgo === 0) {
                foreach (['direct_or_internal', 'direct_or_unknown', 'internal', 'search', 'social', 'messaging', 'tagged_email', 'tagged_social', 'tagged_messaging', 'tagged_paid', 'other_referral'] as $source) {
                    $traffic['today_visit_sources'][$source] = max(0, (int) ($sample['visit_sources'][$source] ?? 0));
                }
                foreach (['instagram', 'tiktok', 'facebook', 'x'] as $platform) {
                    $traffic['today_social_platform_visits'][$platform] = max(0, (int) ($sample['social_platform_visits'][$platform] ?? 0));
                }
                foreach (GrowthMetricStore::INTERESTS as $interest) {
                    $traffic['today_interest_clicks'][$interest] = max(0, (int) ($sample['interest_clicks'][$interest] ?? 0));
                }
                foreach (['home', 'events', 'news', 'blog', 'places', 'search', 'signup'] as $section) {
                    $traffic['today_page_views_by_section'][$section] = max(0, (int) ($sample['pages'][$section] ?? 0));
                    $traffic['today_first_visits_by_section'][$section] = max(0, (int) ($sample['first_visit_sections'][$section] ?? 0));
                    $traffic['today_section_visits'][$section] = max(0, (int) ($sample['section_visits'][$section] ?? 0));
                }
                $traffic['today_search_submissions'] = max(0, (int) ($sample['search_submissions'] ?? 0));
                $traffic['today_search_no_results'] = max(0, (int) ($sample['search_no_results'] ?? 0));
                foreach (['events', 'news', 'places', 'articles', 'organizers', 'shop', 'community', 'features'] as $group) {
                    $traffic['today_search_results_by_group'][$group] = max(0, (int) ($sample['search_results_by_group'][$group] ?? 0));
                }
            }
            if ($daysAgo === 1) $traffic['yesterday_visits'] = $visits;
            if ($daysAgo === 2) $traffic['day_before_yesterday_visits'] = $visits;
            $traffic['seven_day_views'] += $views;
            $traffic['seven_day_visits'] += $visits;
            $traffic['seven_day_search_referrals'] += max(0, (int) ($sample['sources']['search'] ?? 0));
            $traffic['seven_day_search_visits'] += max(0, (int) ($sample['visit_sources']['search'] ?? 0));
            foreach (['direct_or_internal', 'direct_or_unknown', 'internal', 'search', 'social', 'messaging', 'tagged_email', 'tagged_social', 'tagged_messaging', 'tagged_paid', 'other_referral'] as $source) {
                $traffic['seven_day_visit_sources'][$source] = ($traffic['seven_day_visit_sources'][$source] ?? 0)
                    + max(0, (int) ($sample['visit_sources'][$source] ?? 0));
            }
            foreach (['instagram', 'tiktok', 'facebook', 'x'] as $platform) {
                $traffic['seven_day_social_platform_visits'][$platform] = ($traffic['seven_day_social_platform_visits'][$platform] ?? 0)
                    + max(0, (int) ($sample['social_platform_visits'][$platform] ?? 0));
            }
            foreach (GrowthMetricStore::INTERESTS as $interest) {
                $traffic['seven_day_interest_clicks'][$interest] = ($traffic['seven_day_interest_clicks'][$interest] ?? 0)
                    + max(0, (int) ($sample['interest_clicks'][$interest] ?? 0));
            }
            foreach (['home', 'events', 'news', 'blog', 'places', 'search', 'signup'] as $section) {
                $traffic['seven_day_section_visits'][$section] = ($traffic['seven_day_section_visits'][$section] ?? 0)
                    + max(0, (int) ($sample['section_visits'][$section] ?? 0));
                $pageViews = max(0, (int) ($sample['search_landing_pages'][$section] ?? 0));
                $firstVisits = max(0, (int) ($sample['search_first_visits'][$section] ?? 0));
                if ($pageViews) $traffic['seven_day_search_pages_by_section'][$section] = ($traffic['seven_day_search_pages_by_section'][$section] ?? 0) + $pageViews;
                if ($firstVisits) $traffic['seven_day_search_first_visits_by_section'][$section] = ($traffic['seven_day_search_first_visits_by_section'][$section] ?? 0) + $firstVisits;
            }
        }
        $traffic['measurement_gap'] = null;
        $traffic['registrations_today'] = 0;
        $traffic['registrations_yesterday'] = 0;
        $traffic['registrations_seven_days'] = 0;
        if (Schema::hasTable('users')) {
            $todayStart = now('Africa/Accra')->startOfDay()->setTimezone('UTC');
            $yesterdayStart = $todayStart->copy()->subDay();
            $weekStart = $todayStart->copy()->subDays(6);
            $traffic['registrations_today'] = DB::table('users')->where('created_at', '>=', $todayStart)->count();
            $traffic['registrations_yesterday'] = DB::table('users')->where('created_at', '>=', $yesterdayStart)->where('created_at', '<', $todayStart)->count();
            $traffic['registrations_seven_days'] = DB::table('users')->where('created_at', '>=', $weekStart)->count();
        }
        if (Schema::hasTable('operations_runs')) {
            $gap = DB::table('operations_runs')->where('job', 'growth-measurement-gap')
                ->where('period', now('UTC')->toDateString())->value('result');
            $traffic['measurement_gap'] = is_string($gap) ? json_decode($gap, true) : null;
        }

        $content = ['blog_today' => 0, 'news_today' => 0, 'blog_seven_days' => 0, 'news_seven_days' => 0,
            'news_guides_today' => 0, 'news_previews_today' => 0];
        if (Schema::hasTable('news_articles')) {
            $today = now('Africa/Accra')->startOfDay()->setTimezone('UTC');
            $week = now('Africa/Accra')->subDays(7)->startOfDay()->setTimezone('UTC');
            foreach (['blog', 'news'] as $type) {
                $published = DB::table('news_articles')->where('type', $type)->where('is_published', true)
                    ->whereNotNull('published_at')->where('published_at', '<=', now());
                $content[$type.'_today'] = (clone $published)->where('published_at', '>=', $today)->count();
                $content[$type.'_seven_days'] = (clone $published)->where('published_at', '>=', $week)->count();
            }
            $content['news_guides_today'] = DB::table('news_articles')->where('type', 'news')->where('category', 'event-guide')
                ->where('is_published', true)->whereBetween('published_at', [$today, now()])->count();
            $content['news_previews_today'] = DB::table('news_articles')->where('type', 'news')->whereNotNull('source_event_id')
                ->where('is_published', true)->whereBetween('published_at', [$today, now()])->count();
        }

        return ['coverage' => $coverage, 'growth' => $outreach, 'traffic' => $traffic, 'content' => $content];
    }

    public function isFlyer(?string $path): bool
    {
        return EventArtwork::isSpecific($path);
    }

    /** Unique hosts last checked in seven days; held candidates are never sources. */
    private function discoveryFunnel(array $healthySourceHosts = []): ?array
    {
        if (! Schema::hasTable('venue_calendar_candidates')) {
            return null;
        }
        $rows = DB::table('venue_calendar_candidates')->where('attempted_at', '>=', now()->subDays(7))
            ->select(['host', 'status', 'review_reason', 'country_code', 'events_imported', 'provider_evidence'])->cursor();
        $funnel = ['checked_hosts' => 0, 'verified_candidates' => 0, 'imported_events' => 0,
            'subsequently_verified_hosts' => 0,
            'held_hosts' => 0, 'identity_holds' => 0, 'no_current_event_holds' => 0,
            'unreachable_or_blocked_holds' => 0, 'other_holds' => 0, 'countries_checked' => 0, 'countries_verified' => 0];
        $checked = [];
        $verified = [];
        $priority = array_fill_keys((array) config('event_discovery.priority_country_codes', []),
            ['checked' => 0, 'verified_candidates' => 0, 'converted_later' => 0]);
        $lanes = [];
        foreach ($rows as $row) {
            $funnel['checked_hosts']++;
            $provider = json_decode((string) $row->provider_evidence, true);
            $lane = is_array($provider) ? ($provider['discovery_lane'] ?? null) : null;
            if (is_string($lane) && ($lane === 'text' || $lane === 'geoapify-venue-pilot' || preg_match('/^type:Q\d+$/D', $lane))) {
                $lanes[$lane] ??= ['checked' => 0, 'verified_candidates' => 0, 'converted_later' => 0, 'imported_events' => 0];
                $lanes[$lane]['checked']++;
            } else {
                $lane = null;
            }
            if (preg_match('/^[A-Z]{2}$/D', (string) $row->country_code)) {
                $checked[$row->country_code] = true;
                if (isset($priority[$row->country_code])) {
                    $priority[$row->country_code]['checked']++;
                }
            }
            if ($row->status === 'verified') {
                $funnel['verified_candidates']++;
                $funnel['imported_events'] += max(0, (int) $row->events_imported);
                if ($lane !== null) {
                    $lanes[$lane]['verified_candidates']++;
                    $lanes[$lane]['imported_events'] += max(0, (int) $row->events_imported);
                }
                if (isset($checked[$row->country_code])) {
                    $verified[$row->country_code] = true;
                }
                if (isset($priority[$row->country_code])) {
                    $priority[$row->country_code]['verified_candidates']++;
                }
                continue;
            }
            $host = preg_replace('/^www\./', '', strtolower((string) $row->host));
            if (isset($healthySourceHosts[$host])) {
                $funnel['subsequently_verified_hosts']++;
                if ($lane !== null) {
                    $lanes[$lane]['converted_later']++;
                }
                if (isset($checked[$row->country_code])) {
                    $verified[$row->country_code] = true;
                }
                if (isset($priority[$row->country_code])) {
                    $priority[$row->country_code]['converted_later']++;
                }
                continue;
            }
            $funnel['held_hosts']++;
            $reason = (string) $row->review_reason;
            if (str_starts_with($reason, 'Structured venue name')) {
                $funnel['identity_holds']++;
            } elseif (str_starts_with($reason, 'No complete, upcoming venue-bound Event')) {
                $funnel['no_current_event_holds']++;
            } elseif (preg_match('/(?:HTTP 4\d\d|HTTP 5\d\d|no public address|HTTPS on an explicitly|timed out|budget exhausted|TLS connect|cURL error)/i', $reason)) {
                $funnel['unreachable_or_blocked_holds']++;
            } else {
                $funnel['other_holds']++;
            }
        }
        $funnel['countries_checked'] = count($checked);
        $funnel['countries_verified'] = count($verified);
        $funnel['priority_market_yield_7d'] = $priority;
        $funnel['search_lane_yield_7d'] = $lanes;

        return $funnel;
    }

    public function reportLines(array $metrics): array
    {
        $c = $metrics['coverage'];
        $g = $metrics['growth'];
        $known = array_diff_key($c['countries'], ['Unknown' => 0]);
        $lines = ['Event coverage: '.$c['upcoming'].' upcoming listings across '.count($known).' countries and '.count($c['cities']).' city areas.',
            'Country breakdown: '.($known ? implode('; ', array_map(fn ($country, $count) => $country.': '.$count, array_keys($known), $known)) : 'No verified country coverage.'),
            'Flyer coverage: '.$c['with_flyers'].' / '.$c['upcoming'].'; missing or generic artwork: '.$c['missing_flyers'].'.',
            'Official source configuration: '.$c['automatic_sources'].' automatic; '.$c['manual_sources'].' manual. Healthy verified automatic sources refreshed in 24 hours: '.$c['healthy_automatic_sources_24h'].'. Never succeeded: '.$c['automatic_sources_never_succeeded'].'; currently errored: '.$c['automatic_source_failures'].'.',
            'Healthy verified repeatable calendars refreshed in 24 hours with upcoming approved events: '.$c['verified_indexed_calendars_24h'].' / goal 1,000; gap '.max(0, 1000 - $c['verified_indexed_calendars_24h']).'. Single-event pages, unverified candidates, empty calendars, and sources with current errors are excluded; '.$c['repeatable_without_upcoming_24h'].' refreshed calendars currently have no upcoming approved event.',
            'Source cycle health: '.($c['verified_sources_attempted_24h'] ?? 0).' verified automatic sources attempted in 24 hours; '.($c['attempted_without_completed_cycle_24h'] ?? 0).' of those have no clean full-cycle success in that window. An attempt or an unfinished multi-page cycle is not counted toward the 1,000-source goal.',
            'Searchable city-event guide pages backed by multiple current approved events: '.($c['searchable_city_guides'] ?? 0).' eligible for our sitemap. This is site eligibility, not proof of search-engine indexing or visits.',
            'Outreach today: '.$g['contacted_today'].' / target at least '.$g['target'].'; shortfall: '.$g['target_shortfall'].'.',
            'Prospect pipeline: '.$g['ready'].' ready; '.$g['followups_due'].' follow-ups due; '.$g['new_prospects_7_days'].' added in seven days.',
            'Recorded prospect outcomes: '.$g['replied'].' replied; '.$g['converted'].' matched to registered businesses.'];
        $t = $metrics['traffic'] ?? null;
        if (is_array($t)) {
            $lines[] = 'Public traffic: '.($t['today_visits'] ?? 0).' estimated visits today; '.($t['yesterday_visits'] ?? 0).' yesterday; '.($t['seven_day_visits'] ?? 0).' in seven days. Page views: '.($t['today_views'] ?? 0).' today; '.($t['seven_day_views'] ?? 0).' in seven days.';
            $prior = (int) ($t['day_before_yesterday_visits'] ?? 0);
            if ($prior > 0) $lines[] = 'Yesterday versus the previous complete day: '.(($t['yesterday_visits'] ?? 0) - $prior).' estimated visits ('.round(100 * (($t['yesterday_visits'] ?? 0) - $prior) / $prior, 1).'%). This trend can include owner testing and automated traffic.';
            $lines[] = 'Today by section (page views): '.implode('; ', array_map(fn ($section, $count) => $section.': '.$count,
                array_keys($t['today_page_views_by_section'] ?? []), $t['today_page_views_by_section'] ?? []))
                .'. First visits by entry section: '.implode('; ', array_map(fn ($section, $count) => $section.': '.$count,
                    array_keys($t['today_first_visits_by_section'] ?? []), $t['today_first_visits_by_section'] ?? []))
                .'. Entry sections are recorded only for visits after this measurement began; page views cannot establish visitor intent.';
            $lines[] = 'Sessions that opened each section today: '.implode('; ', array_map(fn ($section, $count) => $section.': '.$count,
                array_keys($t['today_section_visits'] ?? []), $t['today_section_visits'] ?? []))
                .'. A session can open several sections, so these counts overlap; they show browsing behavior, not a confirmed reason for visiting. This measurement starts at deployment.';
            $lines[] = 'Estimated first measured public-page source today: '.implode('; ', array_map(fn ($source, $count) => $source.': '.$count,
                array_keys($t['today_visit_sources'] ?? []), $t['today_visit_sources'] ?? []))
                .'. Internal means the browser came from another site page before its first measured public page, so original acquisition is unknown. Direct or unknown includes missing referrers; tagged channels come from campaign links, which are not independently verified. Search is inferred from a referrer, not verified organic traffic.';
            $internalFirst = min((int) ($t['today_visits'] ?? 0), max(0, (int) ($t['today_visit_sources']['internal'] ?? 0)));
            $internalShare = ($t['today_visits'] ?? 0) > 0 ? round(100 * $internalFirst / $t['today_visits'], 1) : 0;
            $lines[] = 'Acquisition attribution quality: '.$internalFirst.' of '.($t['today_visits'] ?? 0)
                .' estimated visits first appeared with an internal site referrer ('.$internalShare.'%). First touches recovered from earlier unmeasured app pages: '.($t['today_first_touch_recovered'] ?? 0)
                .'. The original channel remains unknown for internally attributed visits; do not count them as proven search, social, or new-customer acquisition.';
            $lines[] = 'Social entry visits by platform: '.implode('; ', array_map(
                fn ($platform) => ucfirst($platform).' '.($t['today_social_platform_visits'][$platform] ?? 0).' today / '.($t['seven_day_social_platform_visits'][$platform] ?? 0).' in seven days',
                ['instagram', 'tiktok', 'facebook', 'x']
            )).'. These are estimated site visits attributed by a campaign tag, referrer or in-app browser, not social impressions or followers.';
            $lines[] = 'Consent-based navigation clicks today: '.implode('; ', array_map(fn ($interest, $count) => $interest.': '.$count,
                array_keys($t['today_interest_clicks'] ?? []), $t['today_interest_clicks'] ?? []))
                .'. Navigation clicks require analytics consent; external booking steps are counted in aggregate when the booking action is used. One action per browser session per UTC day; no clicked URL or search text is stored. These are not completed purchases.';
            $lines[] = 'Attendee accounts created: '.($t['registrations_today'] ?? 0).' today; '.($t['registrations_yesterday'] ?? 0).' yesterday; '.($t['registrations_seven_days'] ?? 0).' in seven days. External booking starts: '.($t['today_interest_clicks']['external_booking_intent'] ?? 0).'; departures to official sellers: '.($t['today_interest_clicks']['external_booking_outbound'] ?? 0).' today. These counts are aggregate steps, not a matched conversion funnel or confirmed ticket sales.';
            $lines[] = 'Site search today: '.($t['today_search_submissions'] ?? 0).' submitted result pages; '.($t['today_search_no_results'] ?? 0).' with no results. Result groups found: '.implode('; ', array_map(fn ($group, $count) => $group.': '.$count,
                array_keys($t['today_search_results_by_group'] ?? []), $t['today_search_results_by_group'] ?? []))
                .'. A search may find multiple groups; no search text or visitor identity is stored.';
            $lines[] = 'Search-referred traffic in seven days: '.($t['seven_day_search_visits'] ?? 0).' estimated visits; '.($t['seven_day_search_referrals'] ?? 0).' page views. Google Search Console organic clicks are a separate measure and are not available in this report.';
            $sections = $t['seven_day_search_pages_by_section'] ?? [];
            arsort($sections);
            $lines[] = 'Search-referred page views by section (seven days, since this measurement began): '.($sections ? implode('; ', array_map(fn ($section, $count) => $section.': '.$count, array_keys($sections), $sections)) : 'none recorded').'. These are referrer-based page views, not verified organic clicks or unique visitors.';
            $firstVisits = $t['seven_day_search_first_visits_by_section'] ?? [];
            arsort($firstVisits);
            $lines[] = 'First estimated search-referred visits by section (seven days): '.($firstVisits ? implode('; ', array_map(fn ($section, $count) => $section.': '.$count, array_keys($firstVisits), $firstVisits)) : 'none recorded').'. A browser session contributes at most one first visit per UTC day; this is not a count of people.';
            $lines[] = 'Aspirational traffic target: at least 1,000 estimated visits per day. Actual today: '.($t['today_visits'] ?? 0).'; yesterday: '.($t['yesterday_visits'] ?? 0).'. Visit measurement began after page-view measurement, so earlier days are incomplete.';
            if (is_array($t['measurement_gap'] ?? null)) {
                $lines[] = 'Traffic measurement gap: temporary counters were reset on '.($t['measurement_gap']['at'] ?? 'an unknown time').'. At least '.(int) ($t['measurement_gap']['last_observed_today_visits'] ?? 0).' estimated visits had been observed before the reset. Current cache counts are partial and must not be read as a full-day result.';
            }
            $lines[] = 'Traffic limits: a visit is one cookie-based browser session per UTC day, not a unique person or confirmed external visitor. Cookies blocked or cleared, owner tests and disguised bots can affect counts; search referrers do not prove organic acquisition or ranking.';
        }
        $content = $metrics['content'] ?? [];
        $lines[] = 'Published content (Accra day): '.($content['blog_today'] ?? 0).' blog articles and '.($content['news_today'] ?? 0).' news articles today; '.($content['blog_seven_days'] ?? 0).' blog and '.($content['news_seven_days'] ?? 0).' news articles in seven days. A completed scheduled job can publish zero new items.';
        $lines[] = 'News quality today: '.($content['news_guides_today'] ?? 0).' original event guides with a search quality gate; '.($content['news_previews_today'] ?? 0).' factual event previews readable in the app but excluded from search indexing.';
        if (is_array($g['discovery'])) {
            $d = $g['discovery'];
            $lines[] = 'Latest discovery: '.($d['at'] ?? 'unknown time').' / '.($d['status'] ?? 'unknown').'; scanned '.($d['scanned'] ?? 0).'; eligible '.($d['eligible'] ?? 0).(! empty($d['partial']) ? '; incomplete scan.' : '.');
        }
        if (is_array($c['discovery'] ?? null)) {
            $d = $c['discovery'];
            $lines[] = 'Automatic calendar work: '.($d['status'] ?? 'unknown').'; '.($d['markets_sampled'] ?? 0).' / '.($d['markets_configured'] ?? 0).' configured country searches sampled; '.($d['hosts_attempted_today'] ?? 0).' hosts checked today; '
                .($d['new_verified_sources_today'] ?? 0).' new sources verified; '.($d['events_imported_today'] ?? 0).' factual announcements imported today.';
            $lines[] = 'Latest calendar discovery batch: '.($d['verified_sources'] ?? 0).' verified sources, '.($d['events_imported'] ?? 0).' imported events, '
                .($d['held_for_review'] ?? 0).' uncertain hosts held quietly for review; '.($d['queued_candidates'] ?? 0).' candidates queued; '
                .($d['geoapify_leads_queued'] ?? 0).' nearby-map leads queued in that batch.';
            $lines[] = 'Nearby-map venue discovery used '.($c['geoapify_venue_api_calls_today'] ?? 0)
                .' shared Geoapify requests today. These are lead searches, not verified event sources.';
        }
        if (is_array($c['discovery_funnel_7d'] ?? null)) {
            $f = $c['discovery_funnel_7d'];
            $lines[] = 'Seven-day official venue discovery: '.$f['checked_hosts'].' distinct hosts checked in '.$f['countries_checked'].' countries; '
                .$f['verified_candidates'].' worker-verified candidates, '.($f['subsequently_verified_hosts'] ?? 0).' held candidates later converted by reviewed, healthy adapters, '.$f['imported_events'].' events imported on worker verification, '
                .$f['countries_verified'].' countries with a verified candidate. Held: '.$f['held_hosts'].' (identity '.$f['identity_holds']
                .', no complete upcoming event '.$f['no_current_event_holds'].', unreachable or blocked '.$f['unreachable_or_blocked_holds']
                .', other '.$f['other_holds'].'). This is a candidate funnel, not a count of healthy refreshing sources.';
        }
        if (is_array($c['organizer_discovery'] ?? null)) {
            $o = $c['organizer_discovery'];
            $reasons = $o['hold_reasons'] ?? [];
            $lines[] = 'Latest official iCalendar discovery: '.($o['attempted'] ?? 0).' sites checked; '
                .($o['verified'] ?? 0).' verified calendars; '.($o['events_imported'] ?? 0).' newly imported events; '
                .($o['held'] ?? 0).' held. Hold reasons: '.($reasons
                    ? implode('; ', array_map(fn ($reason, $count) => $reason.': '.$count,
                        array_keys($reasons), $reasons)) : 'none recorded')
                .'. A held site is not a verified source.';
        }
        if (is_array($c['calendar_upgrade'] ?? null)) {
            $u = $c['calendar_upgrade'];
            $lines[] = 'Latest single-event source upgrade: '.($u['status'] ?? 'unknown').'; '
                .($u['upgraded'] ?? 0).' promoted to verified indexed calendars; '.($u['held'] ?? 0).' left unchanged.';
        }
        if (is_array($c['artwork_recovery'] ?? null)) {
            $a = $c['artwork_recovery'];
            $lines[] = 'Automatic flyer follow-up: '.($a['open_cases'] ?? 0).' cases open; '.($a['attempted'] ?? 0).' checked and '
                .($a['recovered'] ?? 0).' recovered in the latest bounded batch; '.($a['latest_cache_failures'] ?? 0).' image-cache failures in the latest cache batch.';
        }
        if (is_array($c['calendar_audit'] ?? null)) {
            $a = $c['calendar_audit'];
            foreach ($a['targets'] ?? [] as $target) {
                $lines[] = 'Calendar goal '.$target['city'].' / '.$target['country_code'].': '.$target['upcoming'].' factual upcoming listings in '
                    .$target['days'].' days / aspirational goal '.$target['minimum_upcoming'].'; shortfall '.$target['shortfall'].'.';
                if (isset($target['daily'])) {
                    $lines[] = 'Daily calendar '.$target['city'].' ('.$target['daily']['timezone'].'): '.count($target['daily']['gap_dates']).' / '.$target['daily']['window_days'].' dates without a verified source event start; '
                        .$target['daily']['dates_with_ongoing_events'].' dates have ongoing events, counted separately. New source listings created and approved today: '.($target['published_today'] ?? 'unknown').'.';
                }
            }
            $lines[] = 'Calendar follow-up: '.($a['venue_gaps'] ?? 0).' missing or stale watched venues; '
                .($a['stale_or_failed_feeds'] ?? 0).' automatic feeds stale, incomplete, or failing; '
                .($a['feeds_with_review'] ?? 0).' feeds have separately recorded announcement exclusions for review.';
        }
        if (is_array($c['event_previews'] ?? null)) {
            $p = $c['event_previews'];
            $lines[] = 'Original entertainment event previews: '.($c['event_preview_articles'] ?? 0).' published; latest batch '.($p['created'] ?? 0).' created, '
                .($p['updated'] ?? 0).' updated, '.($p['protected'] ?? 0).' editorial holds preserved; '.($p['paid_api_requests'] ?? 0).' paid API requests.';
        }
        if (count($known) <= 1) {
            $lines[] = 'Coverage gap: this is a single-country calendar, not worldwide coverage.';
        }
        if ($g['ready'] === 0 && $g['target_shortfall'] > 0) {
            $lines[] = 'Growth gap: no new eligible contacts are queued; discovery must supply new verified business contacts.';
        }

        return $lines;
    }
}
