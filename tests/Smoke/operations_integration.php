<?php

// Actual release/cache/schedule/route/report integration, private fixtures only.
use App\Http\Controllers\OperationsRepairNoticeController;
use App\Http\Middleware\CacheResponse;
use App\Services\News\NewsService;
use App\Services\Operations\OperationsAgent;
use App\Services\Operations\ProactiveOperationsManager;
use App\Support\ReleaseRevision;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\CallbackEvent;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use TrybeDeployment\NativeRuntime;

require dirname(__DIR__, 2).'/vendor/autoload.php';
require dirname(__DIR__, 2).'/scripts/deployment/Bridge.php';
require dirname(__DIR__, 2).'/scripts/deployment/NativeRuntime.php';
foreach (['APP_ENV' => 'testing', 'DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => ':memory:', 'CACHE_STORE' => 'array', 'MAIL_MAILER' => 'array', 'SESSION_DRIVER' => 'array', 'LOG_CHANNEL' => 'null'] as $key => $value) {
    putenv($key.'='.$value);
}
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
set_exception_handler(static function (Throwable $error): void {
    fwrite(STDERR, 'FAIL '.$error->getMessage()."\n".$error->getTraceAsString()."\n");
    exit(1);
});
config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:', 'cache.default' => 'array', 'mail.default' => 'array', 'session.driver' => 'array', 'event_sources.sources' => []]);
DB::purge('sqlite');
DB::setDefaultConnection('sqlite');
Http::preventStrayRequests();
Mail::fake();
CarbonImmutable::setTestNow('2026-12-06 20:00:00 UTC');
Carbon::setTestNow(CarbonImmutable::now());
$temporary = realpath(sys_get_temp_dir()).'/trybe-operations-integration-'.bin2hex(random_bytes(8));
$root = $temporary.'/app';
foreach (['/storage/framework/views', '/public/js'] as $directory) {
    mkdir($root.$directory, 0700, true);
}
$originalStorage = $app->storagePath();
$app->useStoragePath($root.'/storage');
$checks = [];
$assert = static function (bool $condition, string $label) use (&$checks): void {
    if (! $condition) {
        throw new RuntimeException($label);
    } $checks[] = $label;
};
$remove = static function (string $path) use (&$remove): void {
    if (is_file($path) || is_link($path)) {
        unlink($path);

        return;
    } foreach (scandir($path) as $name) {
        if ($name !== '.' && $name !== '..') {
            $remove($path.'/'.$name);
        }
    } rmdir($path);
};
try {
    // ReleaseRevision accepts exactly the private installer's 64-lowerhex marker.
    $probe = $temporary.'/marker';
    $assert(ReleaseRevision::current($probe) === '0', 'Missing release marker uses the stable initial revision.');
    foreach ([str_repeat('a', 64) => true, str_repeat('A', 64) => false, str_repeat('a', 65) => false, str_repeat('a', 63) => false, str_repeat('a', 64)."\n" => false, '<?php secret' => false] as $bytes => $valid) {
        file_put_contents($probe, $bytes);
        clearstatcache();
        $assert(ReleaseRevision::current($probe) === ($valid ? $bytes : '0'), 'Marker parser refuses malformed or oversized content.');
    }
    file_put_contents($probe, str_repeat('a', 64));
    symlink($probe, $temporary.'/marker-link');
    $assert(ReleaseRevision::current($temporary.'/marker-link') === '0', 'Symlinked release markers are not followed.');

    // Quotas, cooldowns and resumable queues must survive both install and rollback.
    $operational = [
        'news:currents:requests:'.now()->utc()->format('Y-m-d') => 17,
        'events:calendar-discovery:cursor:v1' => ['country' => 3, 'offsets' => ['GH' => 20]],
        'events:calendar-discovery:pending:v1' => [['id' => 'Q100', 'country_code' => 'GH']],
        'events:source-refresh:attempts' => ['official-fixture' => now()->timestamp],
        'events:source-provider-cooldown:fixture' => now()->addHour()->timestamp,
        'social-flyer:provider:fixture' => true,
    ];
    foreach ($operational as $key => $value) {
        Cache::put($key, $value, now()->addDay());
    }
    Schema::create('social_flyer_vision_attempts', static function (Blueprint $table): void {
        $table->id();
        $table->timestamp('attempted_at');
    });
    for ($i = 0; $i < 20; $i++) {
        DB::table('social_flyer_vision_attempts')->insert(['attempted_at' => now()]);
    }
    (require database_path('migrations/2026_12_06_230000_create_manager_actions_table.php'))->up();
    DB::table('manager_actions')->insert(['fingerprint' => str_repeat('a', 64), 'action' => 'discover', 'scope' => 'GH|accra', 'status' => 'pending_retry', 'next_attempt_at' => now()->addHour(), 'created_at' => now(), 'updated_at' => now()]);
    $managerLedger = DB::table('manager_actions')->get()->toJson();
    $guard = Mockery::mock();
    $guard->shouldReceive('check')->andReturn(false);
    Auth::shouldReceive('check')->andReturn(false);
    Auth::shouldReceive('guard')->with('company')->andReturn($guard);
    Auth::shouldReceive('guard')->with('admin')->andReturn($guard);
    $session = $app['session']->driver();
    $session->start();
    $session->put('_token', 'isolated-csrf-token');
    $request = Request::create('https://9yttrybe.com/news', 'GET');
    $request->setLaravelSession($session);
    $middleware = new CacheResponse;
    $renders = 0;
    $next = static function () use (&$renders) {
        return response('<html>9YT rendered revision '.(++$renders).' '.csrf_token().'</html>');
    };
    $first = $middleware->handle($request, $next);
    $second = $middleware->handle($request, $next);
    $assert($first->headers->get('X-Page-Cache') === 'MISS' && $second->headers->get('X-Page-Cache') === 'HIT' && $renders === 1, 'Public HTML is really cached before release change.');
    file_put_contents($root.'/public/js/fixture.js', 'document.documentElement.dataset.fixture="yes";');
    $compiled = $root.'/storage/framework/views/'.str_repeat('a', 40).'.php';
    file_put_contents($compiled, '<?php /* isolated compiled view */');
    $runtime = new NativeRuntime(['app_root' => $root, 'health_origin' => 'https://9yttrybe.com']);
    $runtime->refresh(['public/js/fixture.js']);
    $installed = ReleaseRevision::current();
    $third = $middleware->handle($request, $next);
    $assert(preg_match('/^[a-f0-9]{64}$/D', $installed) === 1 && $third->headers->get('X-Page-Cache') === 'MISS' && $renders === 2, 'Native install marker invalidates old public HTML immediately without flushing cache.');
    $assert(! is_file($compiled) && (fileperms(storage_path('framework/trybe-release.txt')) & 0777) === 0600, 'Refresh clears only compiled views and keeps the marker private.');
    $runtime->refresh(['public/js/fixture.js']);
    $restored = ReleaseRevision::current();
    $fourth = $middleware->handle($request, $next);
    $assert($restored !== $installed && $fourth->headers->get('X-Page-Cache') === 'MISS' && $renders === 3, 'Rollback refresh creates a different marker and never reuses broken-release HTML.');
    foreach ($operational as $key => $value) {
        $assert(Cache::get($key) === $value, 'Release refresh preserves operational state '.$key.'.');
    }

    $assert(DB::table('social_flyer_vision_attempts')->count() === 20 && DB::table('manager_actions')->get()->toJson() === $managerLedger, 'Release and rollback preserve durable daily vision quotas and pending action retry ledger.');
    Schema::create('news_articles', static function (Blueprint $table): void {
        $table->id();
        $table->string('type');
        $table->string('title');
        $table->string('slug');
        $table->text('description')->nullable();
        $table->text('content')->nullable();
        $table->text('image_path')->nullable();
        $table->string('source_name')->nullable();
        $table->text('source_url')->nullable();
        $table->string('author')->nullable();
        $table->string('country_code')->nullable();
        $table->string('city')->nullable();
        $table->boolean('is_published')->default(true);
        $table->timestamp('published_at');
        $table->timestamps();
    });
    DB::table('news_articles')->insert(['type' => 'news', 'title' => 'Music concert original', 'slug' => 'fixture-music', 'description' => 'Live music and entertainment.', 'content' => 'Live music and entertainment.', 'source_name' => '9YT fixture', 'country_code' => 'GH', 'city' => 'Accra', 'is_published' => true, 'published_at' => now()->subHour(), 'created_at' => now(), 'updated_at' => now()]);
    $news = app(NewsService::class);
    Cache::put('news:landing:entertainment', [], 3600);
    $ownedBefore = $news->getLandingArticles();
    DB::table('news_articles')->where('id', 1)->update(['title' => 'Music concert revised']);
    $ownedCached = $news->getLandingArticles();
    $assert($ownedBefore[0]['title'] === 'Music concert original' && $ownedCached[0]['title'] === 'Music concert original', 'Owned news uses a real cached collection before install refresh.');
    $runtime->refresh(['public/js/fixture.js']);
    $ownedAfter = $news->getLandingArticles();
    $assert($ownedAfter[0]['title'] === 'Music concert revised', 'A release marker invalidates the owned-news cache without changing article revision or publication time.');
    $assert(DB::table('news_articles')->where('id', 1)->value('published_at') === now()->subHour()->format('Y-m-d H:i:s'), 'Cache invalidation never changes article publication timestamps.');

    config(['services.news.provider' => 'gnews', 'services.news.default_query' => 'music']);
    $fallbackBefore = $news->getHomepageArticles('music');
    DB::table('news_articles')->where('id', 1)->update(['title' => 'Music concert newest fallback']);
    $fallbackCached = $news->getHomepageArticles('music');
    $assert($fallbackBefore[0]['title'] === 'Music concert revised' && $fallbackCached[0]['title'] === 'Music concert revised', 'Homepage local fallback uses its existing short-lived content cache.');
    $runtime->refresh(['public/js/fixture.js']);
    $assert($news->getHomepageArticles('music')[0]['title'] === 'Music concert newest fallback', 'Release refresh invalidates the local homepage-news fallback as well as owned landing news.');

    // Registration metadata only: scheduled commands and routes are never executed.
    $socialCommand = $app->make(Kernel::class)->all()['events:process-social-flyers'];
    $assert((string) $socialCommand->getDefinition()->getOption('max-seconds')->getDefault() === '35', 'A normal manual flyer command also defaults to the usable35second pass.');
    $events = $app->make(Schedule::class)->events();
    foreach (['operations:manage --max-seconds=30' => '6,16,26,36,46,56 * * * *', 'events:process-social-flyers --limit=2 --max-seconds=35' => '17,47 * * * *', 'operations:run' => '* * * * *', 'events:refresh-sources --max-sources=4 --max-seconds=55' => '1,3,5,7,9,11,13,15,17,19,21,23,25,27,29,31,33,35,37,39,41,43,45,47,49,51,53,55,57,59 * * * *', 'events:reattest-discovered-venue --auto --apply --max-seconds=45' => '37 5,13,21 * * *'] as $command => $expression) {
        $matches = array_values(array_filter($events, static fn ($event) => $event->description === 'artisan-in-process:'.$command));
        $assert(count($matches) === 1 && $matches[0] instanceof CallbackEvent && $matches[0]->expression === $expression && $matches[0]->withoutOverlapping, 'Exactly one bounded in-process nonoverlapping schedule exists for '.$command.'.');
    }
    $refreshSchedules = array_values(array_filter($events, static fn ($event) => str_starts_with((string) $event->description, 'artisan-in-process:events:refresh-sources')));
    $assert(count($refreshSchedules) === 1 && $refreshSchedules[0]->description === 'artisan-in-process:events:refresh-sources --max-sources=4 --max-seconds=55',
        'A second refresh schedule or an unbounded refresh command was registered.');
    $route = $app['router']->getRoutes()->getByName('operations.repair-notice');
    $assert($route !== null && $route->uri() === ltrim(OperationsRepairNoticeController::PATH, '/') && $route->methods() === ['POST'] && in_array($route->getActionName(), [OperationsRepairNoticeController::class, OperationsRepairNoticeController::class.'@__invoke'], true), 'Funding route resolves to only the signed POST controller.');
    $assert(in_array('throttle:6,1', $route->gatherMiddleware(), true) && in_array(ValidateCsrfToken::class, $route->excludedMiddleware(), true), 'Funding route has a request throttle and an explicit CSRF exclusion.');
    $expanded = $app['router']->gatherRouteMiddleware($route);
    $assert(! in_array(ValidateCsrfToken::class, $expanded, true) && ! array_filter($expanded, static fn ($name) => str_contains($name, 'Authenticate')), 'Actual expanded route middleware does not require browser authentication or CSRF.');

    (require database_path('migrations/2026_12_06_130000_create_operations_agent_tables.php'))->up();
    $manager = ['at' => now()->toIso8601String(), 'status' => 'needs_follow_up', 'selected_scope' => 'GH|accra', 'actions' => [['action' => 'discover', 'status' => 'progressed', 'observed_new_approved' => 2, 'observed_new_verified_sources' => 1, 'observed_flyers_added' => 1], ['action' => 'refresh', 'status' => 'no_verified_change', 'observed_new_approved' => 0, 'observed_new_verified_sources' => 0, 'observed_flyers_added' => 0]]];
    Cache::put(ProactiveOperationsManager::HEALTH_KEY, $manager, 3600);
    $operations = app(OperationsAgent::class);
    $snapshot = $operations->snapshot();
    $body = $operations->reportBody();
    $assert($snapshot['proactive_manager'] === $manager, 'Operations snapshot includes the exact safe manager outcome aggregates.');
    $assert(str_contains($body, 'Proactive coverage actions:') && str_contains($body, 'discover: progressed; approved events added 2; verified sources added 1; flyers added 1') && str_contains($body, 'refresh: no_verified_change; approved events added 0'), 'Weekly report distinguishes actual verified progress from an unchanged worker run.');
    $assert(DB::table('operations_runs')->count() === 0 && DB::table('operations_incidents')->count() === 0, 'Reading schedules/routes/reports executes no jobs and creates no incidents or report deliveries.');
    Http::assertNothingSent();
    Mail::assertNothingSent();
    Mail::assertNothingQueued();
    $assert(true, 'No external HTTP, model, live mail or production database contact occurs.');
    echo json_encode(['isolated_checks' => count($checks), 'checks' => $checks, 'production_contacted' => false, 'network_used' => false], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n";
} finally {
    $app->useStoragePath($originalStorage);
    CarbonImmutable::setTestNow();
    Carbon::setTestNow();
    $remove($temporary);
}
