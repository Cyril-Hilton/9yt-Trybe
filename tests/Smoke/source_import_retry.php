<?php

/** Real SQLite WAL contention on a private temporary database; never production, HTTP or mail. */
use App\Models\Event;
use App\Models\EventSourceRecord;
use App\Services\EventSources\AnnouncedEventImporter;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\SQLiteConnection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;

require dirname(__DIR__, 2).'/vendor/autoload.php';
foreach (['APP_ENV' => 'testing', 'DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => ':memory:', 'CACHE_STORE' => 'array', 'MAIL_MAILER' => 'array', 'LOG_CHANNEL' => 'null'] as $key => $value) {
    putenv($key.'='.$value);
}
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
set_exception_handler(static function (Throwable $error) {
    fwrite(STDERR, 'FAIL '.$error->getMessage()."\n".$error->getTraceAsString()."\n");
    exit(1);
});
$directory = sys_get_temp_dir().'/trybe-source-retry-'.bin2hex(random_bytes(8));
mkdir($directory, 0700);
$database = $directory.'/fixture.sqlite';
touch($database);
chmod($database, 0600);
config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => $database, 'database.connections.sqlite.busy_timeout' => 5, 'database.connections.sqlite.journal_mode' => 'WAL', 'database.connections.sqlite.synchronous' => 'NORMAL', 'database.connections.sqlite.transaction_mode' => 'DEFERRED', 'cache.default' => 'array', 'queue.default' => 'sync']);
DB::purge('sqlite');
DB::setDefaultConnection('sqlite');
Http::preventStrayRequests();
Mail::fake();
CarbonImmutable::setTestNow('2026-12-06 12:00:00 UTC');
Carbon::setTestNow(CarbonImmutable::now());
$checks = 0;
$assert = function (bool $condition, string $message) use (&$checks) {
    if (! $condition) {
        throw new RuntimeException($message);
    }$checks++;
};
$writer = null;
$mode = null;
$attempts = 0;
$rollbacks = 0;
$effects = [];
$durations = [];
$observedTimeouts = [];
$busyAttempts = 0;
$writerHeld = false;
try {
    $assert(realpath(DB::connection()->getDatabaseName()) === realpath($database) && str_starts_with($database, sys_get_temp_dir().'/trybe-source-retry-'), 'only the private temporary database is connected');
    $assert((int) DB::scalar('PRAGMA busy_timeout') === 5 && strtolower(DB::scalar('PRAGMA journal_mode')) === 'wal', 'fixture uses an explicit5ms lock wait and WAL');
    Schema::create('companies', fn (Blueprint $t) => $t->id());
    Schema::create('admins', fn (Blueprint $t) => $t->id());
    DB::table('companies')->insert(['id' => 1]);
    foreach (['2025_10_29_000001_create_events_table.php', '2025_11_27_112953_make_company_id_nullable_in_events_table.php', '2025_11_12_150000_add_external_event_fields_to_events_table.php', '2025_10_31_112216_add_region_to_events_table.php', '2026_12_06_120000_add_event_source_imports.php'] as $migration) {
        (require database_path('migrations/'.$migration))->up();
    }
    foreach (['event_tickets', 'event_orders'] as $name) {
        Schema::create($name, function (Blueprint $t) {
            $t->id();
            $t->foreignId('event_id');
        });
    }
    Schema::create('lock_probe', function (Blueprint $t) {
        $t->id();
        $t->integer('generation')->default(0);
    });
    DB::table('lock_probe')->insert(['id' => 1, 'generation' => 0]);
    Event::getEventDispatcher()->forget('eloquent.created: '.Event::class);
    Event::getEventDispatcher()->forget('eloquent.updated: '.Event::class);
    config(['event_sources.sources.retry-fixture' => ['name' => 'Verified concurrency fixture', 'url' => 'https://calendar.example.com/', 'format' => 'json', 'enabled' => true, 'official' => true, 'auto_publish' => true, 'verified_at' => '2026-12-01', 'allowed_hosts' => ['calendar.example.com'], 'ticket_hosts' => [], 'artwork_hosts' => []]]);
    $row = ['id' => 'retry-announcement', 'source_url' => 'https://calendar.example.com/events/retry', 'title' => 'Initial verified concert', 'start_date' => '2026-12-20T20:00:00+00:00', 'end_date' => '2026-12-20T23:00:00+00:00', 'timezone' => 'Africa/Accra', 'venue_name' => 'Verified fixture venue', 'city' => 'Accra', 'country_code' => 'GH'];
    $importer = app(AnnouncedEventImporter::class);
    $assert($importer->import('retry-fixture', [$row])['created'] === 1, 'initial source event exists');
    $event = Event::firstOrFail();
    $record = $event->sourceRecord;
    $writer = new PDO('sqlite:'.$database, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $writer->exec('PRAGMA busy_timeout=5');
    $writer->exec('PRAGMA foreign_keys=ON');
    $assert($writer !== DB::connection()->getPdo(), 'the competing writer is a genuinely separate PDO connection');
    DB::listen(function (QueryExecuted $query) use (&$mode, &$attempts, &$writer, &$observedTimeouts, $event) {
        if ($mode === null || DB::transactionLevel() !== 1 || ! str_starts_with(strtolower($query->sql), 'select') || ! str_contains($query->sql, '"event_source_records"') || ! str_contains($query->sql, '"external_id" = ?') || ! in_array('retry-announcement', $query->bindings, true)) {
            return;
        }
        $attempts++;
        $observedTimeouts[] = (int) DB::connection()->getPdo()->query('PRAGMA busy_timeout')->fetchColumn();
        if (in_array($mode, ['ordinary-error', 'non-sqlite'], true)) {
            return;
        }
        if ($attempts === 1 || $mode === 'exhausted') {
            // Laravel has now taken a read snapshot. Commit another real writer before
            // the row tries to upgrade to a write, producing SQLITE_BUSY_SNAPSHOT.
            if ($mode === 'paid-protection') {
                $writer->exec("UPDATE events SET tickets_sold=1,title='Concurrent paid owner title' WHERE id=".(int) $event->id);
            } elseif ($mode === 'native-protection') {
                $writer->exec("UPDATE events SET company_id=1,title='Concurrent native owner title' WHERE id=".(int) $event->id);
            } else {
                $writer->exec('UPDATE lock_probe SET generation=generation+1 WHERE id=1');
            }
        }
    });
    $app['events']->listen(TransactionRolledBack::class, function () use (&$mode, &$rollbacks) {
        if ($mode !== null) {
            $rollbacks++;
        }
    });
    EventSourceRecord::updating(function ($updated) use (&$mode, &$effects, &$attempts) {
        if ($mode === null || $updated->external_id !== 'retry-announcement') {
            return;
        }$attempt = $attempts;
        DB::afterCommit(function () use (&$effects, $attempt) {
            $effects[] = $attempt;
        });
        if ($mode === 'ordinary-error') {
            throw new RuntimeException('Ordinary non-concurrency fixture failure.');
        }
    });
    $run = function (string $scenario, array $incoming) use (&$mode, &$attempts, &$rollbacks, &$effects, &$durations, &$observedTimeouts, $importer) {
        $mode = $scenario;
        $attempts = $rollbacks = 0;
        $effects = [];
        $observedTimeouts = [];
        $started = microtime(true);
        try {
            return $importer->import('retry-fixture', [$incoming]);
        } finally {
            $durations[$scenario] = microtime(true) - $started;
            $mode = null;
        }
    };
    $incoming = [...$row, 'title' => 'New verified concert title'];
    $report = $run('recover-once', $incoming);
    $assert($report['updated'] === 1 && $attempts === 2 && $rollbacks === 1, 'a real stale-snapshot write failure retries the whole row and succeeds');
    $assert($event->fresh()->title === $incoming['title'] && Event::count() === 1 && EventSourceRecord::count() === 1, 'retry commits one event and one provenance identity without duplicates');
    $assert($effects === [2], 'rolled-back afterCommit side effects are discarded; successful attempt fires once');
    $assert($record->fresh()->payload['title'] === $incoming['title'] && $record->fresh()->event_id === $event->id, 'event and provenance commit together after snapshot refresh');
    $assert((int) $writer->query('SELECT generation FROM lock_probe WHERE id=1')->fetchColumn() === 1, 'an actual independent writer committed between the first snapshot and failed write');
    $assert(DB::transactionLevel() === 0 && ! DB::connection()->getPdo()->inTransaction(), 'successful retry leaves no open transaction');
    $before = $record->fresh()->payload_hash;
    $revision = Cache::get('public:events:revision');
    try {
        $run('exhausted', [...$row, 'title' => 'Must not partially publish']);
        $exhausted = false;
    } catch (QueryException$error) {
        $previous = $error->getPrevious();
        $exhausted = str_contains($error->getMessage(), 'database is locked') && $previous instanceof PDOException && in_array((int) ($previous->errorInfo[1] ?? 0), [5, 517], true);
    }
    $assert($exhausted && $attempts === 3 && $rollbacks === 3, 'persistent real SQLite contention stops after exactly three attempts and preserves the actual error');
    $assert($effects === [] && $event->fresh()->title === $incoming['title'] && $record->fresh()->payload_hash === $before && Cache::get('public:events:revision') === $revision, 'exhausted retry publishes no partial event/provenance or afterCommit cache side effects');
    $assert(DB::transactionLevel() === 0 && ! DB::connection()->getPdo()->inTransaction(), 'exhaustion rolls back all attempted transactions');
    $report = $run('paid-protection', [...$row, 'title' => 'Importer must not change paid ownership']);
    $assert($report['protected'] === 1 && $attempts === 2 && $rollbacks === 1, 'paid-event protection is re-evaluated in the fresh retry snapshot');
    $assert($event->fresh()->title === 'Concurrent paid owner title' && $event->fresh()->tickets_sold === 1, 'the import never overwrites concurrently changed paid event facts');
    $assert($effects === [2], 'protected provenance update also commits its side effect exactly once');
    DB::table('events')->where('id', $event->id)->update(['tickets_sold' => 0]);
    $report = $run('native-protection', [...$row, 'title' => 'Importer must not change native ownership']);
    $assert($report['protected'] === 1 && $attempts === 2 && $rollbacks === 1, 'native ownership is re-read rather than reusing the stale first attempt');
    $assert($event->fresh()->title === 'Concurrent native owner title' && $event->fresh()->company_id === 1, 'native owned event title and ownership remain intact');
    DB::table('events')->where('id', $event->id)->update(['company_id' => null]);
    try {
        $run('ordinary-error', [...$row, 'title' => 'Ordinary failure must not retry']);
        $ordinary = false;
    } catch (RuntimeException$error) {
        $ordinary = $error->getMessage() === 'Ordinary non-concurrency fixture failure.';
    }
    $assert($ordinary && $attempts === 1 && $rollbacks === 1 && $effects === [], 'non-concurrency errors are not retried or suppressed');
    $assert($observedTimeouts === [5] && (int) DB::scalar('PRAGMA busy_timeout') === 5, 'an already lower SQLite lock timeout is left unchanged');
    DB::connection()->getPdo()->exec('PRAGMA busy_timeout=60000');
    $report = $run('recover-once', [...$row, 'title' => 'High timeout safely clamped']);
    $assert($report['updated'] === 1 && $observedTimeouts === [250, 250], 'both retry attempts use the250ms clamp instead of the original60second wait');
    $assert((int) DB::scalar('PRAGMA busy_timeout') === 60000, 'successful import restores the actual original PRAGMA');
    try {
        $run('ordinary-error', $row);
    } catch (RuntimeException$error) {
    }
    $assert($observedTimeouts === [250] && (int) DB::scalar('PRAGMA busy_timeout') === 60000, 'ordinary exception also restores the original SQLite timeout');
    try {
        $importer->import('missing-fixture-source', []);
    } catch (InvalidArgumentException$error) {
    }
    $assert((int) DB::scalar('PRAGMA busy_timeout') === 60000, 'an exception before row import still restores the original timeout');

    // In rollback-journal mode an exclusive writer blocks the first row SELECT.
    // Acquire only after Laravel begins, so each real failed attempt waits at the
    // clamped timeout, rather than a WAL snapshot upgrade returning immediately.
    $writer = null;
    DB::connection()->getPdo()->exec('PRAGMA journal_mode=DELETE');
    $writer = new PDO('sqlite:'.$database, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $writer->exec('PRAGMA busy_timeout=5');
    $app['events']->listen(TransactionBeginning::class, function () use (&$mode, &$busyAttempts, &$writerHeld, &$writer) {
        if ($mode !== 'persistent-writer') {
            return;
        }
        $busyAttempts++;
        if (! $writerHeld) {
            $writer->exec('BEGIN EXCLUSIVE');
            $writerHeld = true;
        }
    });
    $started = microtime(true);
    $persistentBusy = false;
    try {
        $run('persistent-writer', [...$row, 'title' => 'Held writer must not publish']);
    } catch (QueryException$error) {
        $persistentBusy = str_contains($error->getMessage(), 'database is locked');
    } finally {
        if ($writerHeld) {
            $writer->exec('ROLLBACK');
            $writerHeld = false;
        }
    }
    $waited = microtime(true) - $started;
    $assert($persistentBusy && $busyAttempts === 3 && $rollbacks === 3, 'a real exclusive writer causes exactly three bounded SQLite failures');
    $assert($waited >= 0.65 && $waited < 1.5, 'three actual lock waits total about750ms, never the original180second wait');
    $assert((int) DB::scalar('PRAGMA busy_timeout') === 60000 && DB::transactionLevel() === 0, 'persistent-busy exhaustion restores the original setting and closes transactions');
    $assert($event->fresh()->title === 'High timeout safely clamped' && $effects === [], 'bounded writer exhaustion does not partially publish or fire commit effects');

    // A real SQLite-backed connection reports a different driver solely to test
    // the portability branch without contacting any other database server.
    $portablePdo = new PDO('sqlite:'.$database, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $portablePdo->exec('PRAGMA busy_timeout=4321');
    config(['database.connections.portability-fixture' => ['driver' => 'portability-fixture', 'database' => $database]]);
    DB::extend('portability-fixture', fn () => new SQLiteConnection($portablePdo, $database, '', ['driver' => 'portability-fixture', 'name' => 'portability-fixture']));
    DB::setDefaultConnection('portability-fixture');
    $report = $run('non-sqlite', [...$row, 'title' => 'Portable driver unchanged']);
    $assert($report['updated'] === 1 && $observedTimeouts === [4321], 'non-SQLite driver bypasses the PRAGMA clamp entirely');
    $assert((int) $portablePdo->query('PRAGMA busy_timeout')->fetchColumn() === 4321, 'non-SQLite connection settings remain unchanged');
    DB::disconnect('portability-fixture');
    DB::setDefaultConnection('sqlite');
    $portablePdo = null;
    $assert(max($durations) < 1.5, 'all isolated scenarios remain bounded, including three real250ms waits');
    Http::assertNothingSent();
    Mail::assertNothingSent();
    Mail::assertNothingQueued();
    $assert(true, 'no production contact, HTTP or mail');
    echo json_encode(['checks' => $checks, 'seconds_per_scenario' => array_map(fn ($seconds) => round($seconds, 4), $durations), 'fixture_initial_busy_timeout_ms' => 5, 'restoration_test_original_ms' => 60000, 'max_attempt_busy_timeout_ms' => 250, 'max_attempts' => 3, 'production_contacted' => false], JSON_PRETTY_PRINT)."\n";
} finally {
    $mode = null;
    if ($writerHeld && $writer) {
        $writer->exec('ROLLBACK');
    }$writer = null;
    DB::disconnect('portability-fixture');
    DB::disconnect('sqlite');
    foreach (glob($directory.'/*') as $file) {
        if (is_file($file)) {
            unlink($file);
        }
    }rmdir($directory);
    CarbonImmutable::setTestNow();
    Carbon::setTestNow();
}
