<?php

use App\Services\EventSources\EventSourceFetcher;
use App\Services\Operations\CalendarCoverageAudit;
use App\Services\Operations\CoverageMetrics;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;

$root = getenv('TRYBE_APP_ROOT') ?: dirname(__DIR__, 2);
require $root.'/vendor/autoload.php';
foreach (['APP_ENV' => 'testing', 'DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => ':memory:', 'CACHE_STORE' => 'array', 'MAIL_MAILER' => 'array', 'LOG_CHANNEL' => 'null'] as $k => $v) {
    putenv($k.'='.$v);
}
$app = require $root.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
set_exception_handler(static function (Throwable $e) {
    fwrite(STDERR, 'FAIL '.$e->getMessage()."\n");
    exit(1);
});
config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:', 'cache.default' => 'array']);
DB::purge();
Http::preventStrayRequests();
Mail::fake();
$clock = function (string $time) {
    CarbonImmutable::setTestNow($time);
    Carbon::setTestNow(CarbonImmutable::now());
};
$clock('2026-12-06 12:00:00 UTC');
Schema::create('events', function (Blueprint $t) {
    $t->id();
    $t->string('status');
    $t->string('country_code')->nullable();
    $t->string('city')->nullable();
    $t->string('timezone')->nullable();
    $t->string('venue_name')->nullable();
    $t->unsignedBigInteger('event_source_record_id')->nullable();
    $t->boolean('is_external')->default(true);
    $t->string('event_type')->default('single');
    $t->string('recurrence_pattern')->nullable();
    $t->text('banner_image')->nullable();
    $t->dateTime('start_date');
    $t->dateTime('end_date');
    $t->dateTime('created_at')->nullable();
    $t->dateTime('approved_at')->nullable();
    $t->dateTime('updated_at')->nullable();
    $t->softDeletes();
});
Schema::create('event_sources', function (Blueprint $t) {
    $t->id();
    $t->string('key')->unique();
    $t->string('name')->nullable();
    $t->text('url')->nullable();
    $t->string('format')->nullable();
    $t->boolean('enabled')->default(true);
    $t->boolean('is_official')->default(true);
    $t->boolean('auto_publish')->default(true);
    $t->dateTime('verified_at')->nullable();
    $t->dateTime('last_succeeded_at')->nullable();
    $t->dateTime('last_fetched_at')->nullable();
    $t->text('last_error')->nullable();
    $t->timestamps();
});
Schema::create('event_source_records', function (Blueprint $t) {
    $t->id();
    $t->unsignedBigInteger('event_source_id');
    $t->unsignedBigInteger('event_id')->nullable();
    $t->string('review_status');
    $t->dateTime('last_seen_at')->nullable();
});
(require database_path('migrations/2026_12_06_130000_create_operations_agent_tables.php'))->up();
DB::table('event_sources')->insert(['id' => 1, 'key' => 'accra-known', 'verified_at' => '2026-12-01 00:00:00', 'last_succeeded_at' => now()]);
$target = ['country_code' => 'GH', 'city' => 'Accra', 'timezone' => 'Africa/Accra', 'days' => 60, 'minimum_upcoming' => 1];
$definition = ['url' => 'https://calendar.example.com/events', 'format' => 'json', 'enabled' => true, 'fetch_enabled' => true, 'official' => true, 'default_country_code' => 'GH', 'default_city' => 'Accra', 'default_timezone' => 'Africa/Accra', 'allowed_hosts' => ['calendar.example.com']];
config(['event_coverage.daily_window_days' => 3, 'event_coverage.targets' => [$target], 'event_coverage.venue_watchlist' => [], 'event_sources.sources' => ['accra-known' => $definition]]);
DB::table('event_sources')->where('id', 1)->update(['format' => 'ics']);
$insert = function (string $start, string $end, array $values = []) {
    $row = $values + ['status' => 'approved', 'country_code' => 'GH', 'city' => 'Accra', 'timezone' => 'Africa/Accra', 'venue_name' => 'Official place', 'is_external' => true, 'start_date' => $start, 'end_date' => $end, 'created_at' => '2026-12-06 10:00:00', 'approved_at' => '2026-12-06 10:00:00', 'updated_at' => '2026-12-06 10:00:00'];
    $id = DB::table('events')->insertGetId($row);
    if ($row['is_external']) {
        $record = DB::table('event_source_records')->insertGetId(['event_source_id' => $values['_source'] ?? 1, 'event_id' => $id, 'review_status' => 'imported', 'last_seen_at' => $values['_seen'] ?? now()]);
        DB::table('events')->where('id', $id)->update(['event_source_record_id' => $record]);
    }

return $id;
};
$checks = 0;
$check = function (bool $ok, string $label) use (&$checks) {
    if (! $ok) {
        throw new RuntimeException($label);
    }$checks++;
};
$check(app(CoverageMetrics::class)->collect()['coverage']['verified_indexed_calendars_24h'] === 0,
    'A refreshed calendar without an upcoming approved event counted toward the active-source goal.');
$insert('2026-12-06 20:00:00', '2026-12-06 23:00:00');
$check(app(CoverageMetrics::class)->collect()['coverage']['verified_indexed_calendars_24h'] === 1,
    'A verified refreshing calendar with an upcoming approved event was omitted from the active-source goal.');
DB::table('event_sources')->where('id', 1)->update(['format' => 'ottawa-little-theatre-public']);
$check(app(CoverageMetrics::class)->collect()['coverage']['verified_indexed_calendars_24h'] === 1,
    'A corroborated Ottawa season with active performances was omitted from the strict source goal.');
DB::table('event_sources')->where('id', 1)->update(['format' => 'hubber-venue-public']);
$check(app(CoverageMetrics::class)->collect()['coverage']['verified_indexed_calendars_24h'] === 1,
    'A refreshed first-party Hubber meeting calendar with an approved future performance was omitted from the strict source goal.');
DB::table('event_sources')->where('id', 1)->update(['format' => 'esplanade-huayi-public']);
$check(app(CoverageMetrics::class)->collect()['coverage']['verified_indexed_calendars_24h'] === 1,
    'A refreshed official Huayi programme with approved timed sessions was omitted from the strict source goal.');
DB::table('event_sources')->where('id', 1)->update(['format' => 'sub-rooms-public']);
$check(app(CoverageMetrics::class)->collect()['coverage']['verified_indexed_calendars_24h'] === 1,
    'A refreshed official Sub Rooms calendar with an approved future event was omitted from the strict source goal.');
DB::table('event_sources')->where('id', 1)->update(['format' => 'arena-guadalajara-public']);
$check(app(CoverageMetrics::class)->collect()['coverage']['verified_indexed_calendars_24h'] === 1,
    'A refreshed official Arena Guadalajara calendar with approved future sessions was omitted from the strict source goal.');
DB::table('event_sources')->where('id', 1)->update(['format' => 'ics']);
$insert('2026-12-05 09:00:00', '2026-12-09 12:00:00', ['created_at' => '2026-12-01 00:00:00', 'approved_at' => '2026-12-01 00:00:00']);
$insert('2026-12-07 20:00:00', '2026-12-07 23:00:00', ['timezone' => null]);
$insert('2026-12-08 18:00:00', '2026-12-08 23:00:00', ['is_external' => false]);
foreach ([['status' => 'draft'], ['deleted_at' => '2026-12-01 00:00:00'], ['city' => 'Tema'], ['country_code' => 'FR']] as $v) {
    $insert('2026-12-07 20:00:00', '2026-12-07 23:00:00', $v);
}
$audit = app(CalendarCoverageAudit::class);
$before = DB::table('events')->get()->toJson();
$report = $audit->run();
$daily = $report['targets'][0]['daily'];
$check($daily['gap_dates'] === ['2026-12-07', '2026-12-08'], 'empty dates remain gaps despite local or unknown-timezone rows');
$check($daily['dates_with_ongoing_events'] === 3 && $daily['days'][1]['ongoing_events'] === 1 && $daily['days'][1]['verified_source_starts'] === 0, 'ongoing multi-day programme is separate from new performances');
$check($daily['unknown_timezone_events'] === 1 && $daily['days'][2]['other_approved_starts'] === 1, 'unknown timezone and approved local starts are reported truthfully');
$check($report['targets'][0]['published_today'] === 1, 'today counts only newly created and approved verified source events');
$check($report['status'] === 'needs_follow_up' && DB::table('operations_incidents')->where('status', 'open')->count() === 1, 'gaps keep the quiet incident open');
$queue = Cache::get(CalendarCoverageAudit::PRIORITY_KEY);
$check($queue['sources'][0]['key'] === 'accra-known' && $queue['sources'][0]['priority'] === 2 && $queue['sources'][0]['earliest_gap_date'] === '2026-12-07', 'private priority queue contains only a known publisher key and factual gap counts');
$check(DB::table('events')->get()->toJson() === $before, 'audit never writes event facts or timestamps');
$audit->run();
$check(DB::table('operations_incidents')->count() === 1 && DB::table('operations_incidents')->value('occurrences') === 1, 'hourly gaps do not create recurring notification noise');
$insert('2026-12-07 21:00:00', '2026-12-08 03:00:00');
$report = $audit->run();
$check($report['targets'][0]['daily']['gap_dates'] === ['2026-12-08'], 'a real verified import fills only its announced start date');
$insert('2026-12-08 18:00:00', '2026-12-08 23:00:00');
$report = $audit->run();
$check($report['daily_gap_days'] === 0 && $report['status'] === 'healthy' && DB::table('operations_incidents')->value('status') === 'resolved', 'all actual start dates plus publication evidence clear only the coverage incident');
$insert('2027-03-17 08:30:00', '2027-03-17 16:30:00');
$report = $audit->run();
$check($report['targets'][0]['published_today'] === 4, 'new future-month announcements count as publication today beyond the short date window');
$insert('2026-12-09 20:00:00', '2026-12-09 23:00:00', ['created_at' => '2026-12-01 00:00:00']);
$report = $audit->run();
$check($report['targets'][0]['published_today'] === 4, 'old creation dates and unchanged reimports do not manufacture daily publication');
$insert('2026-01-01 00:00:00', '2027-12-31 23:59:59', ['created_at' => '2026-01-01 00:00:00', 'approved_at' => '2026-01-01 00:00:00']);
$report = $audit->run();
$check($report['targets'][0]['daily']['days'][1]['verified_source_starts'] === 1 && $report['targets'][0]['daily']['days'][1]['ongoing_events'] >= 2, 'a year-long span does not become daily new starts');
Cache::put('growth:metrics:2026-12-06', ['views' => 12, 'visits' => 5, 'first_touch_recovered' => 1, 'sources' => ['search' => 2], 'visit_sources' => ['search' => 1, 'internal' => 3, 'direct_or_unknown' => 1],
    'search_landing_pages' => ['news' => 1, 'events' => 1], 'search_first_visits' => ['news' => 1],
    'section_visits' => ['events' => 3, 'news' => 2]]);
Cache::put('growth:metrics:2026-12-05', ['views' => 7, 'visits' => 3, 'sources' => ['search' => 1], 'visit_sources' => ['search' => 1],
    'search_landing_pages' => ['news' => 1], 'search_first_visits' => ['news' => 1]]);
Cache::put(\App\Services\EventSources\CalendarSourceUpgrade::HEALTH_KEY,
    ['at' => now()->toIso8601String(), 'status' => 'held', 'attempted' => 1, 'upgraded' => 0, 'held' => 1, 'source_key' => 'private-key']);
Cache::put('events:organizer-ics:health', ['attempted' => 2, 'verified' => 0,
    'events_imported' => 0, 'held' => 2, 'hold_reasons' => ['no_official_ics_link' => 2],
    'held_sites' => [['host' => 'private-host.example.com', 'reason' => 'no_official_ics_link']]]);
$metrics = app(CoverageMetrics::class)->collect();
$lines = app(CoverageMetrics::class)->reportLines($metrics);
$check(($metrics['coverage']['organizer_discovery']['hold_reasons']['no_official_ics_link'] ?? 0) === 2
    && ! str_contains(json_encode($metrics), 'private-host.example.com')
    && (bool) array_filter($lines, fn ($line) => str_contains($line, 'Latest official iCalendar discovery:')
        && str_contains($line, 'A held site is not a verified source.')),
    'daily coverage reports aggregate organizer holds without identifying sites or inflating source counts');
$dailyProgress = app(\App\Services\Operations\OperationsAgent::class)->dailyProgress($metrics);
$check(str_contains($dailyProgress, 'Latest official iCalendar discovery: 2 sites checked; 0 verified; 2 held.')
    && ! str_contains($dailyProgress, 'private-host.example.com'),
    'agent daily progress includes organizer feed outcomes without leaking held site names');
$check(str_contains($dailyProgress, 'Owned social outcomes: Buffer metrics not freshly verified.'),
    'daily report must not claim platform reach before a Buffer read-only check');
Cache::put(\App\Services\Growth\BufferOutcomes::CACHE_KEY, [
    'status' => 'checked', 'checked_at' => now()->toIso8601String(),
    'window' => ['2026-12-01', '2026-12-07'],
    'channels' => ['instagram' => ['status' => 'measured', 'sent_posts' => 7, 'views' => 6,
        'reach' => 5, 'impressions' => null],
        'tiktok' => ['status' => 'measured', 'sent_posts' => 6, 'views' => 1585,
            'reach' => 1207, 'impressions' => null],
        'x' => ['status' => 'measured', 'sent_posts' => 7, 'views' => null,
            'reach' => null, 'impressions' => 0]]], now()->addDays(2));
$socialReport = app(\App\Services\Operations\OperationsAgent::class)->dailyProgress($metrics);
$check(str_contains($socialReport, 'Instagram 7 sent posts, 6 views, 5 reach')
    && str_contains($socialReport, 'TikTok 6 sent posts, 1585 views, 1207 reach')
    && str_contains($socialReport, 'X 7 sent posts, views not reported, reach not reported, 0 impressions')
    && str_contains($socialReport, 'Site-recorded social-attributed visits:')
    && str_contains($socialReport, 'Site and Buffer windows differ by one day.'),
    'daily report must separate Buffer platform outcomes from attributed site visits');
Cache::forget(\App\Services\Growth\BufferOutcomes::CACHE_KEY);
$agent = app(\App\Services\Operations\OperationsAgent::class);
config(['search_console.enabled' => false]);
$searchReport = $agent->dailyProgress($metrics);
$check(str_contains($searchReport, 'Google Search Console: disabled; verified organic clicks and impressions unavailable.')
    && str_contains($searchReport, 'Search measurement: integration disabled.'),
    'disabled Search Console must be reported as a measurement gap, not as measured organic traffic');
config(['search_console.enabled' => true, 'search_console.service_account_file' => '/nonexistent/private/search-console.json']);
$searchReport = $agent->dailyProgress($metrics);
$check(str_contains($searchReport, 'private credential file is missing or unreadable')
    && ! str_contains($searchReport, '/nonexistent/private/search-console.json'),
    'missing private Search Console credentials should be actionable without leaking their path');
$testCredential = tempnam(sys_get_temp_dir(), 'trybe-gsc-report-');
config(['search_console.service_account_file' => $testCredential]);
Cache::forget('seo:gsc:last-audit');
$check(str_contains($agent->dailyProgress($metrics), 'no successful read-only audit is recorded'),
    'a configured credential must not be mistaken for verified Google data');
Cache::put('seo:gsc:last-audit', ['status' => 'healthy', 'checked_at' => now()->subDays(3)->toIso8601String(),
    'performance_window' => ['2026-12-01', '2026-12-07'], 'web_clicks' => 70, 'web_impressions' => 900]);
$searchReport = $agent->dailyProgress($metrics);
$check(str_contains($searchReport, 'older than 48 hours') && ! str_contains($searchReport, 'web clicks 70'),
    'stale cached Google data must not appear as current verified clicks');
Cache::put('seo:gsc:last-audit', ['status' => 'healthy', 'checked_at' => now()->toIso8601String(),
    'performance_window' => ['2026-12-01', '2026-12-07'], 'web_clicks' => 7, 'web_impressions' => 90]);
$searchReport = $agent->dailyProgress($metrics);
$check(str_contains($searchReport, 'Google Search Console (verified API data, 2026-12-01 to 2026-12-07): web clicks 7; web impressions 90.')
    && str_contains($searchReport, 'Site search-referrer visits are a separate measure.')
    && ! str_contains($searchReport, 'Search measurement: rerun'),
    'fresh Search Console clicks must be dated and distinct from referrer-based visits');
Cache::put('seo:gsc:last-audit', ['status' => 'unavailable', 'checked_at' => now()->toIso8601String(),
    'error_type' => 'RuntimeException', 'web_clicks' => 999]);
$searchReport = $agent->dailyProgress($metrics);
$check(str_contains($searchReport, 'latest read-only audit is unavailable') && ! str_contains($searchReport, 'web clicks 999'),
    'a failed Google audit must never report a cached click count as verified');
Cache::forget('seo:gsc:last-audit');
@unlink($testCredential);
config(['search_console.enabled' => false, 'search_console.service_account_file' => '']);
$conversionMetrics = $metrics;
$conversionMetrics['coverage']['discovery_funnel_7d'] = ['checked_hosts' => 50,
    'verified_candidates' => 3, 'held_hosts' => 47, 'identity_holds' => 20,
    'no_current_event_holds' => 12,
    'priority_market_yield_7d' => ['GH' => ['checked' => 10, 'verified_candidates' => 2, 'converted_later' => 1],
        'US' => ['checked' => 20, 'verified_candidates' => 1, 'converted_later' => 0]],
    'search_lane_yield_7d' => ['text' => ['checked' => 30, 'verified_candidates' => 2, 'converted_later' => 1, 'imported_events' => 14],
        'type:Q8719053' => ['checked' => 20, 'verified_candidates' => 1, 'converted_later' => 0, 'imported_events' => 3]]];
$conversionProgress = app(\App\Services\Operations\OperationsAgent::class)->dailyProgress($conversionMetrics);
$check(str_contains($conversionProgress, 'Seven-day venue discovery conversion: 3 verified candidates from 50 checked hosts; 47 held')
    && str_contains($conversionProgress, 'These are source leads, not additional active calendars.')
    && str_contains($conversionProgress, 'GH 2/10 +1 reviewed conversions; US 1/20')
    && str_contains($conversionProgress, 'text 2/30 verified, 14 events, +1 later; type:Q8719053 1/20 verified, 3 events')
    && str_contains($conversionProgress, 'not 24-hour healthy-source counts'),
    'daily agent reports source conversion and holds without counting unverified leads');
$check($metrics['coverage']['calendar_upgrade']['held'] === 1 && !str_contains(json_encode($metrics), 'private-key')
    && (bool) array_filter($lines, fn ($line) => str_contains($line, 'left unchanged')),
    'operations report includes aggregate upgrade outcomes without source identifiers');
$check($metrics['traffic']['today_views'] === 12 && $metrics['traffic']['yesterday_views'] === 7
    && $metrics['traffic']['seven_day_views'] === 19 && $metrics['traffic']['seven_day_search_referrals'] === 3
    && $metrics['traffic']['today_visits'] === 5 && $metrics['traffic']['yesterday_visits'] === 3
    && $metrics['traffic']['seven_day_visits'] === 8 && $metrics['traffic']['seven_day_search_visits'] === 2,
    'report distinguishes estimated visits, page views and search-referred traffic');
$check(($metrics['traffic']['today_section_visits']['events'] ?? 0) === 3
    && ($metrics['traffic']['today_section_visits']['news'] ?? 0) === 2
    && (bool) array_filter($lines, fn ($line) => str_contains($line, 'Sessions that opened each section today:')
        && str_contains($line, 'counts overlap')),
    'report shows distinct sessions per content section without claiming intent');
$check(($metrics['traffic']['today_visit_sources']['search'] ?? 0) === 1
    && ($metrics['traffic']['seven_day_visit_sources']['search'] ?? 0) === 2
    && (bool) array_filter($lines, fn ($line) => str_contains($line, 'Estimated first measured public-page source today:')
        && str_contains($line, 'not verified organic traffic')),
    'entry referrers are reported separately from confirmed organic search');
$check((bool) array_filter($lines, fn ($line) => str_contains($line, 'Acquisition attribution quality: 3 of 5 estimated visits')
        && str_contains($line, '60%') && str_contains($line, 'First touches recovered from earlier unmeasured app pages: 1'))
    && str_contains($dailyProgress, 'Acquisition attribution quality: 3 of 5 estimated visits')
    && str_contains($dailyProgress, 'do not count these as proven search, social, or new-customer acquisition'),
    'daily and weekly reports distinguish internal first measurements from proven acquisition');
$check((bool) array_filter($lines, fn ($line) => str_contains($line, '1,000 estimated visits per day')),
    'traffic goal is stated in visits rather than page views');
$check((bool) array_filter($lines, fn ($line) => str_contains($line, 'do not prove organic acquisition')),
    'report does not present referrers as confirmed search acquisition');
$check(($metrics['traffic']['seven_day_search_pages_by_section']['news'] ?? 0) === 2
    && ($metrics['traffic']['seven_day_search_pages_by_section']['events'] ?? 0) === 1
    && ($metrics['traffic']['seven_day_search_first_visits_by_section']['news'] ?? 0) === 2
    && (bool) array_filter($lines, fn ($line) => str_contains($line, 'news: 2') && str_contains($line, 'not verified organic clicks')),
    'report attributes search-referrer views and first visits by content section without calling them organic clicks');
$check((bool) array_filter($lines, fn ($line) => str_contains($line, 'Single-event pages, unverified candidates, empty calendars, and sources with current errors are excluded')),
    'source goal counts only verified, recently refreshed indexed calendars');
$check((bool) array_filter($lines, fn ($line) => str_contains($line, 'dates without a verified source event start') && str_contains($line, 'ongoing events, counted separately')), 'plain report distinguishes new starts, ongoing spans and publication today');
$before = DB::table('events')->get()->toJson();
DB::table('event_sources')->insert(['id' => 2, 'key' => 'ny-known', 'verified_at' => '2026-12-01 00:00:00', 'last_succeeded_at' => now()]);
DB::table('events')->delete();
DB::table('event_source_records')->delete();
$ny = ['country_code' => 'US', 'city' => 'New York', 'timezone' => 'America/New_York', 'days' => 60, 'minimum_upcoming' => 1];
config(['event_coverage.targets' => [$ny], 'event_coverage.daily_window_days' => 2, 'event_sources.sources' => []]);
$id = $insert('2026-12-07 00:30:00', '2026-12-07 03:00:00', ['country_code' => 'US', 'city' => 'New York', 'timezone' => 'UTC']);
DB::table('event_source_records')->where('event_id', $id)->update(['event_source_id' => 2]);
$report = $audit->run();
$check($report['targets'][0]['daily']['days'][0]['date'] === '2026-12-06' && $report['targets'][0]['daily']['days'][0]['verified_source_starts'] === 1 && $report['targets'][0]['daily']['gap_dates'] === ['2026-12-07'], 'UTC storage converts to the configured local calendar day exactly once');
$clock('2027-03-14 12:00:00 UTC');
DB::table('events')->delete();
DB::table('event_source_records')->delete();
$id = $insert('2027-03-15 03:30:00', '2027-03-15 03:59:00', ['country_code' => 'US', 'city' => 'New York', 'timezone' => 'America/New_York', 'created_at' => '2027-03-15 03:00:00', 'approved_at' => '2027-03-15 03:00:00']);
DB::table('event_source_records')->where('event_id', $id)->update(['event_source_id' => 2]);
$report = $audit->run();
$check($report['targets'][0]['daily']['days'][0]['verified_source_starts'] === 1 && $report['targets'][0]['published_today'] === 1, '23-hour DST day uses IANA local boundaries for starts and publication');
config(['event_coverage.targets.0.timezone' => 'Unknown/City']);
try {
    $audit->run();
    $check(false, 'unknown target timezone accepted');
} catch (InvalidArgumentException) {
    $check(true, 'unknown target timezone is never guessed from country');
}
config(['event_coverage.targets.0.timezone' => 'America/New_York']);
Schema::table('events', fn (Blueprint $t) => $t->dropColumn('approved_at'));
$report = $audit->run();
$check($report['published_today'] === null && ! $report['publication_tracking_available'] && $report['status'] === 'needs_follow_up', 'unavailable publication evidence is unknown, never a false zero or success');
// Priority affects only one due, configured source within the existing pass cap.
$definitions = [];
foreach (['a-old', 'b-old', 'z-priority'] as $key) {
    $definitions[$key] = $definition + ['name' => $key, 'verified_at' => '2026-12-01', 'auto_publish' => true];
}
foreach ($definitions as $key => &$entry) {
    $entry['url'] = 'https://calendar.example.com/'.$key;
}unset($entry);
config(['event_sources.sources' => $definitions]);
Cache::put(CalendarCoverageAudit::PRIORITY_KEY, ['expires_at' => now()->addHour()->toIso8601String(), 'sources' => [['key' => 'unconfigured-url'], ['key' => 'z-priority']]], 3600);
$fetcher = new class extends EventSourceFetcher
{
    public array $requests = [];

    public function __construct() {}

    public function fetch(array$definition): string
    {
        $this->requests[] = $definition['url'];

        return '{"events":[]}';
    }
};
$app->instance(EventSourceFetcher::class, $fetcher);
$check(Artisan::call('events:refresh-sources', ['--max-sources' => '2']) === 0 && $fetcher->requests === ['https://calendar.example.com/z-priority', 'https://calendar.example.com/a-old'], 'only an enabled known publisher is prioritized within the existing source limit');
$fetcher->requests = [];
$check(Artisan::call('events:refresh-sources',['--max-sources' => '2']) === 0 && $fetcher->requests[0] === 'https://calendar.example.com/b-old', 'a fresh priority source cannot starve the oldest unattempted source');
Schema::create('venue_calendar_candidates', function (Blueprint $t) {
    $t->string('host');
    $t->string('status');
    $t->text('review_reason')->nullable();
    $t->string('country_code');
    $t->unsignedInteger('events_imported')->default(0);
    $t->dateTime('attempted_at');
    $t->text('provider_evidence');
});
foreach ([
    ['host' => 'fresh.example.com', 'status' => 'verified', 'events_imported' => 4, 'lane' => 'text'],
    ['host' => 'held.example.com', 'status' => 'needs_review', 'events_imported' => 0, 'lane' => 'type:Q8719053'],
    ['host' => 'converted.example.com', 'status' => 'needs_review', 'events_imported' => 0, 'lane' => 'type:Q8719053'],
] as $row) {
    DB::table('venue_calendar_candidates')->insert(['host' => $row['host'], 'status' => $row['status'],
        'review_reason' => $row['status'] === 'verified' ? null : 'No complete, upcoming venue-bound Event announcements were verified.',
        'country_code' => 'US', 'events_imported' => $row['events_imported'], 'attempted_at' => now(),
        'provider_evidence' => json_encode(['discovery_lane' => $row['lane']])]);
}
$laneFunnel = (new ReflectionMethod(CoverageMetrics::class, 'discoveryFunnel'))
    ->invoke(app(CoverageMetrics::class), ['converted.example.com' => true]);
$check($laneFunnel['search_lane_yield_7d']['text'] === ['checked' => 1, 'verified_candidates' => 1,
    'converted_later' => 0, 'imported_events' => 4]
    && $laneFunnel['search_lane_yield_7d']['type:Q8719053'] === ['checked' => 2, 'verified_candidates' => 0,
        'converted_later' => 1, 'imported_events' => 0]
    && $laneFunnel['verified_candidates'] === 1 && $laneFunnel['held_hosts'] === 1,
    'Search-lane reporting counted a held candidate as verified or lost an independently converted host.');
Mail::assertNothingSent();
Mail::assertNothingQueued();
Http::assertNothingSent();
$check(true,'no owner email, HTTP requests or generated event rows');
echo 'PASS '.$checks." daily coverage checks; SQLite memory, no HTTP or mail.\n";
