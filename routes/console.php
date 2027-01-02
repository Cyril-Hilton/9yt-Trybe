<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;
// Register command manually to ensure visibility
// Command is auto-discovered from App\Console\Commands\GenerateAiBlogPosts
// Artisan::command('ai:generate-blog-posts', function () {})->describe('...');

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Retain only the current and recent keyed visit markers. Aggregate daily counts stay durable.
Artisan::command('growth:prune-visit-markers', function () {
    if (\Illuminate\Support\Facades\Schema::hasTable('growth_visit_markers')) {
        \Illuminate\Support\Facades\DB::table('growth_visit_markers')
            ->where('day', '<', now('UTC')->subDays(2)->toDateString())->delete();
    }
})->purpose('Remove old pseudonymous daily visit markers');
\App\Support\InProcessSchedule::command('growth:prune-visit-markers')
    ->dailyAt('01:25')->timezone('UTC')->withoutOverlapping();

// Schedule: Send congratulatory emails for completed events
// Runs daily at 10:00 AM Ghana time
\App\Support\InProcessSchedule::command('events:send-congratulatory-emails')
        ->dailyAt('10:00')
        ->timezone('Africa/Accra')
        ->onFailure(function () { \Illuminate\Support\Facades\Log::warning('Scheduled congratulatory email job failed.'); });

// Schedule: Refresh news cache to keep headlines fresh
\App\Support\InProcessSchedule::command('news:refresh-cache')
        ->hourly()
        ->timezone('Africa/Accra')
        ->after(function () {
             Artisan::call('page-cache:warm');
        });

// Schedule: Warm Page Cache (Every 15 minutes to keep it hot)
\App\Support\InProcessSchedule::command('page-cache:warm')
        ->everyFifteenMinutes()
        ->withoutOverlapping();

// Cached public responses can be large. Drain expired database entries
// gradually so cache invalidation does not leave old pages on disk forever.
\App\Support\InProcessSchedule::command('cache:prune-expired')
        ->everyFiveMinutes()
        ->withoutOverlapping();

// Schedule: Send due scheduled SMS campaigns (runs every minute)
\App\Support\InProcessSchedule::command('sms:send-scheduled-campaigns')
        ->everyMinute()
        ->timezone(config('app.timezone'))
        ->withoutOverlapping();

// Poll the official support mailbox once a minute for prompt, safe replies.
\App\Support\InProcessSchedule::command('support:process-inbox')
        ->everyMinute()
        ->withoutOverlapping();

// Outreach and public health have dedicated hosting cron jobs so their
// runs remain observable even if the general Laravel scheduler is unavailable.

// Schedule: Daily AI SEO refresh (events + polls)
\App\Support\InProcessSchedule::command('seo:refresh --only-missing')
        ->dailyAt('02:30')
        ->timezone('Africa/Accra')
        ->withoutOverlapping();

// Check our own crawl eligibility daily. Google index counts require Search Console authorization.
\App\Support\InProcessSchedule::command('seo:audit-indexability')
        ->dailyAt('04:15')
        ->timezone('Africa/Accra')
        ->withoutOverlapping();

// Read-only Google measurements run only after a private Search Console grant is configured.
if (config('search_console.enabled', false)) {
    \App\Support\InProcessSchedule::command('seo:check-google')
        ->dailyAt('04:35')
        ->timezone('Africa/Accra')
        ->withoutOverlapping();
}

// Submit newly published URLs without delaying event/product publishing requests.
\App\Support\InProcessSchedule::command('seo:submit-indexnow')
        ->everyFiveMinutes()
        ->withoutOverlapping();

// Publish a factual roundup when newly approved upcoming events are available.
\App\Support\InProcessSchedule::command('ai:generate-blog-posts --count=1 --type=whats-on --auto-publish --only-if-new-events')
        ->hourly()
        ->timezone('Africa/Accra')
        ->withoutOverlapping();

// Publish one daily evergreen guide.
\App\Support\InProcessSchedule::command('ai:generate-blog-posts --count=1 --type=how-to --auto-publish')
        ->dailyAt('03:10')
        ->timezone('Africa/Accra')
        ->withoutOverlapping();

// Schedule: AI enrichment (tags + FAQs)
\App\Support\InProcessSchedule::command('ai:enrich-content --only-missing')
        ->dailyAt('02:50')
        ->timezone('Africa/Accra')
        ->withoutOverlapping();

// Schedule: AI social snippets for upcoming events
\App\Support\InProcessSchedule::command('ai:growth-social-snippets')
        ->dailyAt('04:00')
        ->timezone('Africa/Accra')
        ->withoutOverlapping();

// Daily Buffer posts run only after both owned channels are verified.
if (config('buffer_social.enabled', false)) {
    \App\Support\InProcessSchedule::command('growth:check-social-outcomes')
        ->dailyAt('07:20')->timezone('Africa/Accra')->withoutOverlapping();
    \App\Support\InProcessSchedule::command('growth:publish-social')
        ->dailyAt('11:10')->timezone('Africa/Accra')->withoutOverlapping();
}

// Schedule: Weekly AI growth digest + organizer tips
\App\Support\InProcessSchedule::command('ai:growth-digest')
        ->weeklyOn((int) config('services.ai.growth.digest_day', 1), '04:20')
        ->timezone('Africa/Accra')
        ->withoutOverlapping();

\App\Support\InProcessSchedule::command('ai:growth-organizer-tips')
        ->weeklyOn((int) config('services.ai.growth.digest_day', 1), '04:40')
        ->timezone('Africa/Accra')
        ->withoutOverlapping();

// Dedicated English entertainment feed for the lunar landing page.
Artisan::command('news:refresh-landing', function (\App\Services\News\NewsService $news) {
    $this->info('Entertainment articles refreshed: ' . $news->refreshLandingArticles());
});
\App\Support\InProcessSchedule::command('news:refresh-landing')->hourly()->withoutOverlapping();

\App\Support\InProcessSchedule::command('outreach:discover --limit=300 --max-seconds=30')->hourlyAt(7)->timezone('Africa/Accra')->withoutOverlapping();

\App\Support\InProcessSchedule::command('language:update-country-db')->monthlyOn(2, '05:10')->timezone('Africa/Accra')->withoutOverlapping();

Schedule::call(function () { \Illuminate\Support\Facades\Cache::put('scheduler:last-heartbeat', gmdate('c'), now()->addDay()); })->name('scheduler-health-heartbeat')->everyMinute();

// Supervision and source refresh run in-process on the server, never on a laptop.
\App\Support\InProcessSchedule::command('events:audit-coverage')->hourlyAt(19)->withoutOverlapping();
\App\Support\InProcessSchedule::command('events:recover-artwork --limit=3 --max-seconds=25')->cron('8,28,48 * * * *')->withoutOverlapping();
\App\Support\InProcessSchedule::command('operations:run')->everyMinute()->withoutOverlapping();
\App\Support\InProcessSchedule::command('operations:hosting-case')->everyThirtyMinutes()->withoutOverlapping();
// A crashed callback must not hold source refreshes for Laravel's default
// 24-hour overlap expiry. Four sources share up to 55 seconds so a large
// official calendar can receive a useful fetch window without a duplicate job.
// Thirty rotations per hour offer 120 bounded source turns while observed
// production runs finish well inside the two-minute gap. A 1,000-source
// catalogue needs at least 42 clean turns per hour before allowing for
// multi-page calendars and provider retries; saved cursors and the overlap
// lock keep unfinished work safe without launching a second refresh job.
\App\Support\InProcessSchedule::command('events:refresh-sources --max-sources=4 --max-seconds=55')->cron('1,3,5,7,9,11,13,15,17,19,21,23,25,27,29,31,33,35,37,39,41,43,45,47,49,51,53,55,57,59 * * * *')->withoutOverlapping(3);
// Short original previews follow verified announcements; updates keep their original publication date.
\App\Support\InProcessSchedule::command('news:publish-event-previews --limit=3 --max-seconds=20')->cron('9,39 * * * *')->withoutOverlapping();
// A small original guide compares newly verified announcements in one city; thin previews stay readable but unindexed.
\App\Support\InProcessSchedule::command('news:publish-original-event-guides')->hourlyAt(45)->timezone('Africa/Accra')->withoutOverlapping();
// Two candidates receive up to half the pass budget each. Twelve passes per
// hour can still reach the durable 500-host daily cap without rushed checks.
\App\Support\InProcessSchedule::command('events:discover-calendars --max-candidates=3 --max-seconds=45')->cron('4,9,14,19,24,29,34,39,44,49,54,59 * * * *')->withoutOverlapping(3);
// Re-attest at most three distinct failed, signed dynamic venues per UTC day
// using their previously verified identity pages. Each attempt is reserved
// before fetching, each venue keeps a one-day retry gap, and an old error
// remains until the ordinary source refresh actually succeeds.
\App\Support\InProcessSchedule::command('events:reattest-discovered-venue --auto --apply --max-seconds=45')->cron('37 5,13,21 * * *')->timezone('UTC')->withoutOverlapping(3);
\App\Support\InProcessSchedule::command('events:discover-organizer-ics --max-candidates=2 --max-seconds=35')->cron('12,42 * * * *')->withoutOverlapping();
// Recheck one signed single-event source per pass for a real recurring calendar.
\App\Support\InProcessSchedule::command('events:upgrade-calendars --max-seconds=35')->cron('1,21,41 * * * *')->withoutOverlapping();
\App\Support\InProcessSchedule::command('operations:manage --max-seconds=30')->cron('6,16,26,36,46,56 * * * *')->withoutOverlapping();
\App\Support\InProcessSchedule::command('events:process-social-flyers --limit=2 --max-seconds=35')->cron('17,47 * * * *')->withoutOverlapping();
\App\Support\InProcessSchedule::command('seo:maintain-calendar --limit=500')->hourly()->withoutOverlapping();
\App\Support\InProcessSchedule::command('events:cache-artwork --limit=8 --max-seconds=25')->everyFiveMinutes()->withoutOverlapping();
\App\Support\InProcessSchedule::command('events:materialize-recurring --days=180')->dailyAt('00:15')->timezone('Africa/Accra')->withoutOverlapping();

\App\Support\InProcessSchedule::command('operations:recommendations')->weeklyOn(1, '09:00')->timezone('Africa/Accra')->withoutOverlapping();
\App\Support\InProcessSchedule::command('operations:compliance')->weeklyOn(1, '09:30')->timezone('Africa/Accra')->withoutOverlapping();
