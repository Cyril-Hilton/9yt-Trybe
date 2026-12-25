<?php

// The option-bearing scheduled refresh and its recovery use one incident key.
use App\Services\Operations\OperationsAgent;
use App\Support\InProcessSchedule;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;

$root = getenv('TRYBE_APP_ROOT') ?: dirname(__DIR__, 2);
require $root.'/vendor/autoload.php';
foreach (['APP_ENV' => 'testing', 'DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => ':memory:',
    'CACHE_STORE' => 'array', 'LOG_CHANNEL' => 'null'] as $name => $value) {
    putenv($name.'='.$value);
}
$app = require $root.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:',
    'cache.default' => 'array', 'event_sources.sources' => [
        'invalid-adapter' => ['enabled' => true, 'fetch_enabled' => true,
            'url' => 'https://calendar.example.com/', 'format' => 'unsupported'],
    ]]);
DB::purge('sqlite');
DB::setDefaultConnection('sqlite');
Schema::create('event_sources', function (Blueprint $table) {
    $table->id();
    $table->string('key');
    $table->timestamp('last_fetched_at')->nullable();
    $table->timestamp('last_succeeded_at')->nullable();
});
(require database_path('migrations/2026_12_06_130000_create_operations_agent_tables.php'))->up();
Http::preventStrayRequests();

$scheduled = 'events:refresh-sources --max-sources=4 --max-seconds=55';
try {
    InProcessSchedule::command($scheduled)->run($app);
    throw new RuntimeException('The deliberately invalid source did not fail its scheduled pass.');
} catch (RuntimeException $exception) {
    if (! str_contains($exception->getMessage(), 'Scheduled command failed:')) {
        throw $exception;
    }
}
$run = DB::table('operations_runs')->first();
$incident = DB::table('operations_incidents')->where('category', 'scheduled-job')->first();
$context = json_decode($incident?->context ?? '{}', true);
if ($run?->job !== $scheduled || $run?->status !== 'failed'
    || $incident?->status !== 'open' || ($context['job'] ?? null) !== 'events:refresh-sources') {
    throw new RuntimeException('Scheduled refresh run history and alert key diverged.');
}
app(OperationsAgent::class)->resolve('scheduled-job', null, 'events:refresh-sources');
if (DB::table('operations_incidents')->where('id', $incident->id)->value('status') !== 'resolved') {
    throw new RuntimeException('The refresh recovery key could not clear its scheduled failure.');
}

echo "PASS canonical scheduled refresh incident and full command run history\n";
