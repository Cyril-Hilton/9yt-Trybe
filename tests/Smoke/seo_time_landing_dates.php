<?php

use App\Http\Controllers\Public\SeoLandingController;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

$root = getenv('TRYBE_APP_ROOT') ?: dirname(__DIR__, 2);
require $root.'/vendor/autoload.php';
foreach (['APP_ENV' => 'testing', 'DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => ':memory:',
    'CACHE_STORE' => 'array', 'SESSION_DRIVER' => 'array', 'LOG_CHANNEL' => 'null'] as $key => $value) {
    putenv($key.'='.$value);
}
$app = require $root.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
set_exception_handler(static function (Throwable $error): void {
    fwrite(STDERR, 'FAIL '.get_class($error).': '.$error->getMessage()."\n");
    exit(1);
});
config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:',
    'cache.default' => 'array', 'services.ai.landing.max_events' => 3]);
DB::setDefaultConnection('sqlite');
DB::purge('sqlite');
Cache::flush();

Schema::create('events', function (Blueprint $table): void {
    $table->id();
    $table->string('slug');
    $table->string('title');
    $table->string('status');
    $table->dateTime('start_date');
    $table->dateTime('end_date');
    $table->softDeletes();
});

$add = static function (string $slug, string $start, string $end, string $status = 'approved'): void {
    DB::table('events')->insert(['slug' => $slug, 'title' => $slug, 'status' => $status,
        'start_date' => $start, 'end_date' => $end]);
};
$slugs = static function ($view): array {
    return $view->getData()['events']->pluck('slug')->all();
};
$check = static function (bool $condition, string $message): void {
    if (! $condition) throw new RuntimeException($message);
};

Carbon::setTestNow('2026-12-23 12:00:00 UTC');
for ($day = 1; $day <= 5; $day++) {
    $add('ongoing-'.$day, sprintf('2025-01-%02d 10:00:00', $day), '2026-12-31 23:00:00');
}
$add('ongoing-recent', '2026-12-22 10:00:00', '2026-12-24 10:00:00');
$add('today-midnight', '2026-12-23 00:00:00', '2026-12-23 20:00:00');
$add('today-last-second', '2026-12-23 23:59:59', '2026-12-24 01:00:00');
$add('ended-yesterday', '2026-12-22 20:00:00', '2026-12-22 23:59:59');
$add('starts-tomorrow', '2026-12-24 00:00:00', '2026-12-24 02:00:00');
$add('unapproved-today', '2026-12-23 14:00:00', '2026-12-23 16:00:00', 'pending');

$controller = app(SeoLandingController::class);
$today = $slugs($controller->today(Request::create('/today', 'GET')));
$check($today === ['today-midnight', 'today-last-second', 'ongoing-recent'],
    'Same-day starts did not lead the limited Today page with the most recently started ongoing event next.');
config(['services.ai.landing.max_events' => 30]);
$allToday = $slugs($controller->today(Request::create('/today', 'GET')));
$check($allToday === ['today-midnight', 'today-last-second', 'ongoing-recent',
    'ongoing-5', 'ongoing-4', 'ongoing-3', 'ongoing-2', 'ongoing-1']
    && ! in_array('ended-yesterday', $allToday, true)
    && ! in_array('starts-tomorrow', $allToday, true) && ! in_array('unapproved-today', $allToday, true),
    'Today page admitted an event outside its date or approval boundaries.');

$add('saturday-evening', '2026-12-26 20:00:00', '2026-12-26 23:00:00');
$add('sunday-evening', '2026-12-27 18:00:00', '2026-12-27 21:00:00');
$add('next-saturday', '2027-01-02 18:00:00', '2027-01-02 21:00:00');
$weekend = static function (string $at) use ($controller, $slugs): array {
    Carbon::setTestNow($at);

    return $slugs($controller->weekend(Request::create('/this-weekend', 'GET')));
};
$check($weekend('2026-12-25 12:00:00 UTC') === ['saturday-evening', 'sunday-evening'],
    'Friday did not show the coming Saturday and Sunday.');
$check($weekend('2026-12-26 12:00:00 UTC') === ['saturday-evening', 'sunday-evening'],
    'Saturday skipped the current weekend.');
$check($weekend('2026-12-27 12:00:00 UTC') === ['sunday-evening'],
    'Sunday skipped the current weekend or showed an event that already ended.');
$check($weekend('2026-12-28 12:00:00 UTC') === ['next-saturday'],
    'Monday did not advance to the next weekend.');
Carbon::setTestNow();

echo "SEO time landing dates passed.\n";
