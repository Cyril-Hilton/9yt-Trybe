<?php

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

$root = getenv('TRYBE_APP_ROOT') ?: dirname(__DIR__, 2);
require $root.'/vendor/autoload.php';
foreach (['APP_ENV' => 'testing', 'DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => ':memory:', 'CACHE_STORE' => 'database', 'SESSION_DRIVER' => 'array', 'LOG_CHANNEL' => 'null'] as $key => $value) {
    putenv($key.'='.$value);
}
$app = require $root.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
set_exception_handler(static function (Throwable $error): void {
    fwrite(STDERR, 'FAIL '.get_class($error).': '.$error->getMessage()."\n");
    exit(1);
});
config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:', 'cache.default' => 'database']);
DB::setDefaultConnection('sqlite');
DB::purge('sqlite');
Schema::create('cache', function (Blueprint $table) {
    $table->string('key')->primary();
    $table->mediumText('value');
    $table->integer('expiration')->index();
});
Schema::create('cache_locks', function (Blueprint $table) {
    $table->string('key')->primary();
    $table->string('owner');
    $table->integer('expiration');
});
$now = time();
foreach ([['old-a', $now - 30], ['old-b', $now - 10], ['live', $now + 300]] as [$key, $expiration]) {
    DB::table('cache')->insert(['key' => $key, 'value' => 'safe', 'expiration' => $expiration]);
}
DB::table('cache_locks')->insert(['key' => 'live-lock', 'owner' => 'worker', 'expiration' => $now + 300]);
$check = static function (bool $condition, string $message): void {
    if (! $condition) {
        throw new RuntimeException($message);
    }
};
$check(Artisan::call('cache:prune-expired', ['--limit' => 1]) === 0, 'bounded prune succeeds');
$check(DB::table('cache')->count() === 2 && DB::table('cache')->where('key', 'old-b')->exists(), 'first run removes only one expired entry');
$check(Artisan::call('cache:prune-expired', ['--limit' => 10]) === 0, 'second prune succeeds');
$check(DB::table('cache')->count() === 1 && DB::table('cache')->where('key', 'live')->exists(), 'live cache survives');
$check(DB::table('cache_locks')->where('key', 'live-lock')->exists(), 'cache lock survives');
config(['cache.default' => 'array']);
DB::table('cache')->insert(['key' => 'old-c', 'value' => 'safe', 'expiration' => $now - 10]);
$check(Artisan::call('cache:prune-expired') === 0 && DB::table('cache')->where('key', 'old-c')->exists(), 'inactive database cache is untouched');
echo "cache prune smoke passed\n";
