<?php

// Rotating, bounded source refresh tests. SQLite memory, fake public DNS and HTTP only.
use App\Models\Event;
use App\Models\EventSource;
use App\Models\EventSourceRecord;
use App\Services\EventSources\EventFeedParser;
use App\Services\EventSources\EventSourceFetcher;
use App\Services\EventSources\PublicHostResolver;
use App\Services\EventSources\SourcePagePending;
use App\Services\EventSources\SourceProviderCooldown;
use App\Services\EventSources\SourceRefreshCheckpoint;
use App\Services\EventSources\VenueCalendarIndex;
use App\Services\Operations\OperationsAgent;
use App\Services\Operations\TechnicalIncidentFeed;
use App\Support\InProcessSchedule;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;

$root = getenv('TRYBE_APP_ROOT') ?: dirname(__DIR__, 2);
require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
set_exception_handler(static function (Throwable $exception): void {
    fwrite(STDERR, 'FAIL '.get_class($exception).': '.$exception->getMessage()."\n");
    exit(1);
});
config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:', 'cache.default' => 'array']);
DB::purge('sqlite');
DB::setDefaultConnection('sqlite');
$setClock = static function (int $minute): void {
    Carbon::setTestNow('2026-12-06 12:'.str_pad((string) $minute, 2, '0', STR_PAD_LEFT).':00 UTC');
    CarbonImmutable::setTestNow(Carbon::now());
};
$setClock(0);
Schema::create('companies', fn (Blueprint $table) => $table->id());
Schema::create('admins', fn (Blueprint $table) => $table->id());
foreach (['2025_10_29_000001_create_events_table.php', '2025_11_27_112953_make_company_id_nullable_in_events_table.php', '2025_11_12_150000_add_external_event_fields_to_events_table.php', '2025_10_31_112216_add_region_to_events_table.php', '2026_12_06_120000_add_event_source_imports.php', '2026_12_06_130000_create_operations_agent_tables.php', '2026_12_15_040000_create_event_discovery_state.php'] as $migration) {
    (require database_path('migrations/'.$migration))->up();
}
foreach (['event_tickets', 'event_orders'] as $table) {
    Schema::create($table, function (Blueprint $table) {
        $table->id();
        $table->foreignId('event_id');
    });
}
Event::getEventDispatcher()->forget('eloquent.created: '.Event::class);
Event::getEventDispatcher()->forget('eloquent.updated: '.Event::class);
$app->instance(PublicHostResolver::class, new class extends PublicHostResolver
{
    public function resolve(string $host): array
    {
        return ['8.8.8.8'];
    }
});
$checks = 0;
$assert = static function (bool $condition, string $message) use (&$checks): void {
    if (! $condition) {
        throw new RuntimeException($message);
    } $checks++;
};
$definition = ['enabled' => true, 'fetch_enabled' => true, 'name' => 'Official calendar', 'url' => 'https://calendar.example.com/feed', 'format' => 'json', 'official' => true, 'verified_at' => '2026-12-01T00:00:00Z', 'auto_publish' => true, 'allowed_hosts' => ['calendar.example.com'], 'ticket_hosts' => [], 'artwork_hosts' => []];
$row = static fn (string $id) => ['id' => $id, 'source_url' => 'https://calendar.example.com/events/'.$id, 'title' => 'Official '.$id, 'start_date' => '2026-12-20T20:00:00Z', 'end_date' => '2026-12-21T02:00:00Z', 'timezone' => 'Africa/Accra', 'venue_name' => 'Official Venue'];
$definitions = ['a-many' => [...$definition, 'pages' => array_map(static fn ($index) => 'https://calendar.example.com/many/'.$index, range(1, 11))]];
foreach (['b-fast', 'c-fast', 'd-fast', 'e-fast', 'f-fast'] as $key) {
    $definitions[$key] = [...$definition, 'url' => 'https://calendar.example.com/'.$key];
}
config(['event_sources.sources' => $definitions, 'event_sources.max_events_per_source' => 200]);
$requests = [];
Http::preventStrayRequests();
Http::fake(function ($request, $options) use ($row, &$requests) {
    $id = trim(str_replace('/', '-', parse_url($request->url(), PHP_URL_PATH)), '-');
    $requests[] = ['url' => $request->url(), 'timeout' => $options['timeout'], 'connect_timeout' => $options['connect_timeout']];

    return Http::response(['events' => [$row($id)]]);
});
$assert(Artisan::call('events:refresh-sources') === 0, 'First bounded refresh failed: '.Artisan::output());
$assert(EventSource::count() === 4 && count($requests) === 6 && EventSourceRecord::count() === 6, 'Default pass exceeded four sources or three pages per source.');
$assert(EventSource::where('key', 'a-many')->firstOrFail()->last_succeeded_at === null && EventSource::where('key', 'b-fast')->firstOrFail()->last_succeeded_at !== null, 'A partial 11-page source claimed completion.');
$assert(max(array_column(array_slice($requests, 0, 3), 'timeout')) <= 35 / 4 && max(array_column($requests, 'connect_timeout')) <= 5, 'An initial source consumed another source’s time allocation.');
$stable = EventSourceRecord::where('external_id', 'b-fast')->firstOrFail()->event;
$stableTimestamp = $stable->updated_at->toIso8601String();
for ($pass = 1; $pass <= 3; $pass++) {
    $setClock($pass * 5);
    $assert(Artisan::call('events:refresh-sources') === 0, 'Rotating refresh failed.');
    if ($pass === 1) {
        $assert(EventSource::count() === 6, 'Older/unseen sources starved behind the multi-page source.');
    }
}
$assert(EventSourceRecord::where('external_id', 'like', 'many-%')->count() === 11 && EventSource::where('key', 'a-many')->firstOrFail()->last_succeeded_at !== null, 'Eleven source pages did not complete across bounded passes.');
$assert($stable->fresh()->updated_at->toIso8601String() === $stableTimestamp, 'Rotation republished an unchanged event.');
$assert(count(array_unique(array_column($requests, 'url'))) === 16, 'A configured source or page was never refreshed.');

$stateKey = 'events:source-refresh:'.hash('sha256', 'a-many');
$stateBefore = Cache::get($stateKey);
$sourceBefore = EventSource::where('key', 'a-many')->firstOrFail()->updated_at->toIso8601String();
$eventCount = Event::count();
$setClock(20);
$assert(Artisan::call('events:refresh-sources', ['--source' => 'a-many', '--dry-run' => true]) === 0 && Cache::get($stateKey) === $stateBefore && Event::count() === $eventCount && EventSource::where('key', 'a-many')->firstOrFail()->updated_at->toIso8601String() === $sourceBefore, 'Dry run changed progress or source/event records.');

$resetHttp = static function (): void {
    Http::swap(new Factory);
    Http::preventStrayRequests();
};
config(['event_sources.sources.fail' => [...$definition, 'pages' => ['https://calendar.example.com/fail/1', 'https://calendar.example.com/fail/2', 'https://calendar.example.com/fail/3']]]);
$resetHttp();
Http::fake(['calendar.example.com/fail/1' => Http::response([], 503), 'calendar.example.com/fail/2' => Http::response(['events' => [$row('fail-2')]]), 'calendar.example.com/fail/3' => Http::response(['events' => [$row('fail-3')]])]);
$assert(Artisan::call('events:refresh-sources', ['--source' => 'fail']) !== 0 && EventSourceRecord::whereIn('external_id', ['fail-2', 'fail-3'])->count() === 2, 'One failed page prevented later valid pages from importing.');
$failedSource = EventSource::where('key', 'fail')->firstOrFail();
$assert($failedSource->last_succeeded_at === null && str_contains($failedSource->last_error, 'Configured page 1'), 'Source failure was hidden or claimed a completed successful cycle.');
$retry = Cache::get('events:source-refresh:retry:'.hash('sha256', 'fail'));
$assert(($retry['streak'] ?? 0) === 1 && ($retry['until'] ?? 0) > now()->timestamp,
    'A failed source was not given a bounded automatic retry delay.');
$beforeRotation = count($requests);
$allDefinitions = config('event_sources.sources');
config(['event_sources.sources' => ['fail' => $allDefinitions['fail'], 'b-fast' => $allDefinitions['b-fast']]]);
$resetHttp();
Http::fake(fn () => Http::response(['events' => [$row('healthy-while-fail-delayed')]]));
$assert(Artisan::call('events:refresh-sources') === 0 && ! str_contains(Artisan::output(), 'fail:')
    && EventSourceRecord::where('external_id', 'healthy-while-fail-delayed')->exists(),
    'The automatic rotation did not keep refreshing healthy sources while a failed source waits.');
config(['event_sources.sources' => $allDefinitions]);
// An aggregate scheduled failure can predate source-specific incident records.
$job = 'events:refresh-sources';
app(OperationsAgent::class)->incident('scheduled-job', 'A scheduled job failed.', ['job' => $job, 'exit_code' => 1]);
$aggregate = fn () => DB::table('operations_incidents')->where('category', 'scheduled-job')->first();
$sourceIncident = fn (string $key) => DB::table('operations_incidents')->where('category', 'source-refresh')
    ->get()->first(fn ($r) => json_decode($r->context, true)['job'] === $job.' --source='.$key);
$failedIncident = $sourceIncident('fail');
$assert($failedIncident !== null && $failedIncident->status === 'open' && json_decode($failedIncident->context, true) === ['job' => $job.' --source=fail'], 'Source failure must leave a redacted, source-specific incident.');
$publicIncident = collect(app(TechnicalIncidentFeed::class)->payload()['incidents'])->firstWhere('id', $failedIncident->id);
$assert($publicIncident['job'] === $job && ! array_key_exists('summary', $publicIncident) && ! array_key_exists('context', $publicIncident), 'The signed incident feed exposed internal source metadata.');
$savedDefinitions = config('event_sources.sources');
config(['event_sources.sources' => ['b-fast' => $savedDefinitions['b-fast']]]);
$resetHttp();
Http::fake(fn () => Http::response(['events' => [$row('b-fast')]]));
InProcessSchedule::command($job)->run($app);
$assert($aggregate()->status === 'open' && $sourceIncident('fail')->status === 'open', 'An unrelated clean scheduled rotation closed the failing source.');
config(['event_sources.sources' => []]);
InProcessSchedule::command($job)->run($app);
config(['event_sources.sources' => ['fail' => [...$savedDefinitions['fail'], 'fetch_enabled' => false]]]);
Artisan::call($job, ['--source' => 'fail']);
$assert($aggregate()->status === 'open' && $sourceIncident('fail')->status === 'open', 'An empty rotation or skipped source counted as recovery.');
config(['event_sources.sources' => $savedDefinitions]);
$resetHttp();
Http::fake(fn ($request) => Http::response(['events' => [$row('recovered-'.basename(parse_url($request->url(), PHP_URL_PATH)))]]));
$setClock(25); // The provider's default 503 cooldown has elapsed before recovery.
Artisan::call($job, ['--source' => 'fail', '--dry-run' => true]);
$assert($aggregate()->status === 'open' && $sourceIncident('fail')->status === 'open', 'A dry-run changed live incident health.');
$overlapLock = Cache::lock($job, 90);
$overlapLock->get();
try {
    InProcessSchedule::command($job)->run($app);
    $assert($aggregate()->status === 'open', 'An overlapping rotation reported recovery.');
} finally {
    $overlapLock->release();
}
$assert(Artisan::call('events:refresh-sources', ['--source' => 'fail']) === 0 && $failedSource->fresh()->last_succeeded_at !== null && $failedSource->fresh()->last_error === null, 'Source did not recover after a fully successful cycle.');
$assert(Cache::get('events:source-refresh:retry:'.hash('sha256', 'fail')) === null,
    'A confirmed source recovery did not clear its automatic retry delay.');

$resolvedSource = $sourceIncident('fail');
$assert($aggregate()->status === 'resolved' && $resolvedSource->status === 'resolved' && $resolvedSource->id === $failedIncident->id && $resolvedSource->first_seen_at === $failedIncident->first_seen_at && $resolvedSource->occurrences === $failedIncident->occurrences, 'Verified recovery lost the failure history or left an alert open.');

$realParser = app(EventFeedParser::class);
$app->instance(EventFeedParser::class, new class($row('review-row')) extends EventFeedParser
{
    public function __construct(private array $row) {}

    public function parse(string $body, string $format, string $sourceUrl, array $sourceDefaults = []): array
    {
        return [$this->row];
    }

    public function reviewIssues(): array
    {
        return ['An announced title exceeds the supported length and needs review.'];
    }
});
config(['event_sources.sources.review' => $definition]);
$assert(Artisan::call('events:refresh-sources', ['--source' => 'review']) === 0 && EventSourceRecord::where('external_id', 'review-row')->exists() && EventSource::where('key', 'review')->value('last_error') === null && str_contains(Artisan::output(), 'completed_with_review'), 'Expected parser holds must preserve valid rows and complete without an execution failure.');
$app->instance(EventFeedParser::class, $realParser);

// A real parser hold and a normalizer hold remain review outcomes; only valid data publishes.
config(['event_sources.sources.mixed-review' => $definition]);
$resetHttp();
$oversized = [...$row('oversized-held'), 'title' => str_repeat('X', 220)];
$badDates = [...$row('date-held'), 'end_date' => '2026-12-20T19:00:00Z'];
Http::fake(fn () => Http::response(['events' => [$row('mixed-valid'), $oversized, $badDates]]));
$assert(Artisan::call('events:refresh-sources', ['--source' => 'mixed-review']) === 0, 'Reviewed exclusions incorrectly failed successful imports.');
preg_match('/mixed-review: (\{.*\})/', Artisan::output(), $mixedMatch);
$mixedReport = json_decode($mixedMatch[1], true);
$assert($mixedReport['status'] === 'completed_with_review' && $mixedReport['errors'] === [] && $mixedReport['reviewed_exclusions'] === 2 && count($mixedReport['review_issues']) === 2, 'Worker did not separate and count parser and row review outcomes.');
$assert(EventSourceRecord::where('external_id', 'mixed-valid')->whereNotNull('event_id')->exists() && ! EventSourceRecord::where('external_id', 'oversized-held')->exists() && EventSourceRecord::where('external_id', 'date-held')->value('event_id') === null, 'Held data was published or valid data was lost.');
$mixedHealth = Cache::get('events:source-refresh:diagnostics:'.hash('sha256', 'mixed-review'));
$assert($mixedHealth['last_completed']['reviewed_exclusions'] === 2 && $mixedHealth['errors'] === [] && EventSource::where('key', 'mixed-review')->value('last_error') === null && EventSource::where('key', 'mixed-review')->value('last_succeeded_at') !== null, 'Expected holds contaminated execution error health or were not retained privately.');

$realFetcher = app(EventSourceFetcher::class);
$slowFetcher = new class($row('pending-row')) extends EventSourceFetcher
{
    public int $calls = 0;

    public function __construct(private array $row) {}

    public function fetch(array $definition): string
    {
        $this->calls++;
        usleep(4800000);

        return json_encode(['events' => [$this->row]], JSON_THROW_ON_ERROR);
    }
};
$app->instance(EventSourceFetcher::class, $slowFetcher);
config(['event_sources.sources.pending' => $definition]);
$assert(Artisan::call('events:refresh-sources', ['--source' => 'pending', '--max-seconds' => '5']) === 0 && ! EventSourceRecord::where('external_id', 'pending-row')->exists(), 'Expired page budget began another import batch.');
$pendingState = Cache::get('events:source-refresh:'.hash('sha256', 'pending'));
$assert($pendingState['pending']['offset'] === 0 && count($pendingState['pending']['rows']) === 1 && EventSource::where('key', 'pending')->firstOrFail()->last_succeeded_at === null, 'Parsed rows were lost when the time budget ended.');
$legacy = $pendingState;
unset($legacy['cycle_error_notes'], $legacy['cycle_review_notes'], $legacy['cycle_reviewed_exclusions']);
$legacy['cycle_notes'] = ['Configured page 1: A parser exclusion needs review.'];
app(SourceRefreshCheckpoint::class)->put('events:source-refresh:'.hash('sha256', 'pending'), $legacy);
$assert(Artisan::call('events:refresh-sources', ['--source' => 'pending']) === 0 && EventSourceRecord::where('external_id', 'pending-row')->exists() && $slowFetcher->calls === 1, 'Pending rows were fetched again instead of resuming their import.');
$assert(str_contains(Artisan::output(), 'completed_with_review') && EventSource::where('key', 'pending')->value('last_error') === null, 'Legacy review migration lost the cursor or retained a false fetch failure.');
$app->instance(EventSourceFetcher::class, $realFetcher);

// A transient SQLite writer must leave the exact parsed row pending. The
// next pass resumes it without refetching or claiming source success early.
$realImporter = app(\App\Services\EventSources\AnnouncedEventImporter::class);
$busyImporter = new class($realImporter) extends \App\Services\EventSources\AnnouncedEventImporter
{
    public int $calls = 0;

    public function __construct(private \App\Services\EventSources\AnnouncedEventImporter $real) {}

    public function import(string $key, array $rows, bool $dryRun = false): array
    {
        if (++$this->calls === 1) {
            $previous = new \PDOException('database is locked');
            $previous->errorInfo = ['HY000', 5, 'database is locked'];
            throw new \Illuminate\Database\QueryException('sqlite', 'insert into event_source_records', [], $previous);
        }

        return $this->real->import($key, $rows, $dryRun);
    }
};
$app->instance(\App\Services\EventSources\AnnouncedEventImporter::class, $busyImporter);
config(['event_sources.sources.busy-resume' => $definition]);
$resetHttp();
Http::fake(fn () => Http::response(['events' => [$row('busy-resume-row')]]));
$assert(Artisan::call('events:refresh-sources', ['--source' => 'busy-resume']) === 0
    && ! EventSourceRecord::where('external_id', 'busy-resume-row')->exists(),
    'Transient SQLite contention incorrectly lost or published the pending event.');
$busyState = Cache::get('events:source-refresh:'.hash('sha256', 'busy-resume'));
$assert($busyState['pending']['offset'] === 0 && $busyState['lock_retries'][0] === 1
    && EventSource::where('key', 'busy-resume')->firstOrFail()->last_succeeded_at === null,
    'SQLite contention skipped the row or claimed a completed source cycle.');
$app->instance(\App\Services\EventSources\AnnouncedEventImporter::class, $realImporter);
$assert(Artisan::call('events:refresh-sources', ['--source' => 'busy-resume']) === 0
    && EventSourceRecord::where('external_id', 'busy-resume-row')->whereNotNull('event_id')->exists()
    && EventSource::where('key', 'busy-resume')->firstOrFail()->last_succeeded_at !== null
    && Cache::get('events:source-refresh:'.hash('sha256', 'busy-resume'))['pending'] === null,
    'Pending SQLite row did not safely resume on the next pass.');

// Genuine failed SourcePagePending remains an execution failure and keeps its page.
$pendingFailure = new class($row('pending-recovery')) extends EventSourceFetcher
{
    public int $calls = 0;

    public function __construct(private array $row) {}

    public function fetch(array $definition): string
    {
        if (++$this->calls === 1) {
            throw new SourcePagePending(true);
        }

        return json_encode(['events' => [$this->row]]);
    }
};
$app->instance(EventSourceFetcher::class, $pendingFailure);
config(['event_sources.sources.pending-failure' => $definition]);
$assert(Artisan::call('events:refresh-sources', ['--source' => 'pending-failure']) !== 0 && Cache::get('events:source-refresh:'.hash('sha256', 'pending-failure'))['next_page'] === 0, 'A genuine detail failure was relabelled as review or skipped its page.');
$failedHealth = Cache::get('events:source-refresh:diagnostics:'.hash('sha256', 'pending-failure'));
$assert($failedHealth['errors'] !== [] && $failedHealth['reviewed_exclusions'] === 0 && EventSource::where('key', 'pending-failure')->value('last_error') !== null, 'Failed pending details were erased from execution diagnostics.');
$legacy = Cache::get('events:source-refresh:'.hash('sha256', 'pending-failure'));
unset($legacy['cycle_error_notes'], $legacy['cycle_review_notes'], $legacy['cycle_reviewed_exclusions']);
$legacy['cycle_notes'] = $failedHealth['errors'];
app(SourceRefreshCheckpoint::class)->put('events:source-refresh:'.hash('sha256', 'pending-failure'), $legacy);
$assert(Artisan::call('events:refresh-sources', ['--source' => 'pending-failure']) === 0 && EventSourceRecord::where('external_id', 'pending-recovery')->whereNotNull('event_id')->exists() && str_contains(Artisan::output(), 'completed_with_errors'), 'Legacy genuine pending error lost its actual history during successful resumption.');
$assert(EventSource::where('key', 'pending-failure')->value('last_error') !== null, 'A genuine prior detail failure was cleared as if it were merely a parser hold.');
$assert($sourceIncident('pending-failure')->status === 'open', 'A resumed cycle with recorded errors was marked recovered.');
$assert(Artisan::call('events:refresh-sources', ['--source' => 'pending-failure']) === 0 && EventSource::where('key', 'pending-failure')->value('last_error') === null, 'A subsequent fully clean source cycle did not recover genuine failure health.');
$app->instance(EventSourceFetcher::class, $realFetcher);

// Even invalid newly configured sources rotate out instead of monopolizing every pass.
foreach (['bad-a', 'bad-b', 'bad-c', 'bad-d'] as $key) {
    config(['event_sources.sources.'.$key => [...$definition, 'format' => 'unsupported']]);
}
config(['event_sources.sources.good-new' => [...$definition, 'url' => 'https://calendar.example.com/good-new']]);
$resetHttp();
Http::fake(fn () => Http::response(['events' => [$row('good-new')]]));
$assert(Artisan::call('events:refresh-sources') !== 0 && ! EventSource::where('key', 'good-new')->exists(), 'Invalid-source fairness fixture did not exercise four failed definitions.');
$setClock(25);
$assert(Artisan::call('events:refresh-sources', ['--max-sources' => '1']) === 0 && EventSource::where('key', 'good-new')->exists(), 'Invalid source definitions starved an unseen valid source.');

// A bad definition can fail before an EventSource model exists. Its incident remains
// independent of a second failing source, until the same definition succeeds.
$assert($sourceIncident('bad-a')->status === 'open' && ! EventSource::where('key', 'bad-a')->exists(), 'A pre-model source failure was dropped.');
app(OperationsAgent::class)->incident('scheduled-job', 'A scheduled job failed.', ['job' => $job, 'exit_code' => 1]);
config(['event_sources.sources.bad-a' => $definition]);
Artisan::call($job, ['--source' => 'bad-a']);
$assert($sourceIncident('bad-a')->status === 'resolved' && $sourceIncident('bad-b')->status === 'open' && $aggregate()->status === 'open', 'Recovering one bad definition cleared other failures.');
foreach (['bad-b', 'bad-c', 'bad-d'] as $key) {
    config(['event_sources.sources.'.$key => $definition]);
    Artisan::call($job, ['--source' => $key]);
}
$assert($aggregate()->status === 'resolved', 'The aggregate remained open after all failed definitions recovered.');
$incidentCount = DB::table('operations_incidents')->count();
Artisan::call($job, ['--source' => 'unknown@example.test']);
$assert(DB::table('operations_incidents')->count() === $incidentCount, 'Untrusted CLI input created an incident.');

$assert(Artisan::call('events:refresh-sources', ['--max-sources' => '999']) !== 0 && Artisan::call('events:refresh-sources', ['--max-seconds' => '999']) !== 0, 'Unbounded refresh options were accepted.');
// A provider cooldown must retain its page and prior genuine error. It cannot
// turn a waiting page into a new failure or a completed healthy source cycle.
$cooldownFetcher = new class($row('cooldown-recovered')) extends EventSourceFetcher
{
    public int $calls = 0;

    public function __construct(private array $row) {}

    public function fetch(array $definition): string
    {
        $this->calls++;
        if ($this->calls === 1) throw new RuntimeException('Transient official host failure.');
        if ($this->calls === 2) throw new SourceProviderCooldown(now()->timestamp + 3600);

        return json_encode(['events' => [$this->row]], JSON_THROW_ON_ERROR);
    }
};
$app->instance(EventSourceFetcher::class, $cooldownFetcher);
config(['event_sources.sources' => ['cooldown-fixture' => [...$definition,
    'pages' => ['https://calendar.example.com/cooldown/1', 'https://calendar.example.com/cooldown/2']]]]);
$assert(Artisan::call($job, ['--source' => 'cooldown-fixture']) !== 0, 'A prior genuine error was erased by provider cooldown.');
$held = Cache::get('events:source-refresh:'.hash('sha256', 'cooldown-fixture'));
$retry = Cache::get('events:source-refresh:retry:'.hash('sha256', 'cooldown-fixture'));
$assert($held['next_page'] === 1 && count($held['cycle_error_notes']) === 1
    && str_contains(EventSource::where('key', 'cooldown-fixture')->value('last_error'), 'Configured page 1')
    && ($retry['until'] ?? 0) >= now()->timestamp + 3600,
    'Provider cooldown advanced the saved page, changed the genuine error, or lost Retry-After.');
$calls = $cooldownFetcher->calls;
$assert(Artisan::call($job) === 0 && $cooldownFetcher->calls === $calls,
    'Automatic rotation contacted a provider before its cooldown ended.');
Carbon::setTestNow('2026-12-06 13:10:00 UTC');
CarbonImmutable::setTestNow(Carbon::now());
$assert(Artisan::call($job, ['--source' => 'cooldown-fixture']) === 0
    && EventSourceRecord::where('external_id', 'cooldown-recovered')->exists()
    && EventSource::where('key', 'cooldown-fixture')->value('last_error') !== null,
    'Resuming the held page discarded the earlier real failure.');
$assert(Artisan::call($job, ['--source' => 'cooldown-fixture']) === 0
    && EventSource::where('key', 'cooldown-fixture')->value('last_error') === null,
    'A subsequent entirely clean cycle did not clear source failure health.');
$budgetFetcher = new class($row('budget-floor')) extends EventSourceFetcher
{
    public int $calls = 0;

    public function __construct(private array $row) {}

    public function fetch(array $definition): string
    {
        $this->calls++;
        if ($this->calls === 1) usleep(2200000);

        return json_encode(['events' => [$this->row]], JSON_THROW_ON_ERROR);
    }
};
$app->instance(EventSourceFetcher::class, $budgetFetcher);
config(['event_sources.sources' => ['budget-floor-fixture' => [...$definition,
    'pages' => ['https://calendar.example.com/budget-floor/1', 'https://calendar.example.com/budget-floor/2']]]]);
$assert(Artisan::call($job, ['--source' => 'budget-floor-fixture', '--max-seconds' => '5']) === 0
    && $budgetFetcher->calls === 1
    && EventSource::where('key', 'budget-floor-fixture')->value('last_error') === null
    && Cache::get('events:source-refresh:'.hash('sha256', 'budget-floor-fixture'))['next_page'] === 1,
    'A near-deadline page was fetched or marked failed instead of saved for the next pass.');
$assert(Artisan::call($job, ['--source' => 'budget-floor-fixture', '--max-seconds' => '10']) === 0
    && $budgetFetcher->calls === 2
    && EventSource::where('key', 'budget-floor-fixture')->value('last_succeeded_at') !== null,
    'A page deferred for the local time budget did not resume and complete.');
$app->instance(EventSourceFetcher::class, $realFetcher);
$priorityFetcher = new class($row) extends EventSourceFetcher
{
    public array $urls = [];

    public function __construct(private \Closure $row) {}

    public function fetch(array $definition): string
    {
        $this->urls[] = $definition['url'];
        $id = trim(str_replace('/', '-', parse_url($definition['url'], PHP_URL_PATH)), '-');

        return json_encode(['events' => [($this->row)($id)]], JSON_THROW_ON_ERROR);
    }
};
$app->instance(EventSourceFetcher::class, $priorityFetcher);
$priorityDefinitions = ['a-priority-many' => [...$definition,
    'pages' => array_map(static fn ($index) => 'https://calendar.example.com/priority-many/'.$index, range(1, 8))]];
foreach (range(1, 12) as $index) {
    $key = 'b-priority-fast-'.str_pad((string) $index, 2, '0', STR_PAD_LEFT);
    $priorityDefinitions[$key] = [...$definition, 'url' => 'https://calendar.example.com/'.$key];
}
config(['event_sources.sources' => $priorityDefinitions]);
Carbon::setTestNow('2026-12-06 13:20:00 UTC');
CarbonImmutable::setTestNow(Carbon::now());
$assert(Artisan::call($job) === 0
    && Cache::get('events:source-refresh:'.hash('sha256', 'a-priority-many'))['next_page'] === 3,
    'A new multi-page source did not save its first bounded pass.');
$firstRequests = count($priorityFetcher->urls);
Carbon::setTestNow('2026-12-06 13:25:00 UTC');
CarbonImmutable::setTestNow(Carbon::now());
$assert(Artisan::call($job) === 0
    && in_array('https://calendar.example.com/priority-many/4', array_slice($priorityFetcher->urls, $firstRequests), true)
    && EventSource::where('key', 'like', 'b-priority-fast-%')->count() === 6,
    'An unfinished first refresh waited behind new sources or starved the fair rotation.');
$oldSuccess = EventSource::where('key', 'a-priority-many')->firstOrFail();
$oldSuccess->update(['last_succeeded_at' => '2026-12-05 23:00:00']);
$nextRequests = count($priorityFetcher->urls);
Carbon::setTestNow('2026-12-06 13:30:00 UTC');
CarbonImmutable::setTestNow(Carbon::now());
$assert(Artisan::call($job) === 0
    && in_array('https://calendar.example.com/priority-many/7', array_slice($priorityFetcher->urls, $nextRequests), true)
    && EventSource::where('key', 'a-priority-many')->firstOrFail()->last_succeeded_at->toDateTimeString() === '2026-12-06 13:30:00'
    && EventSource::where('key', 'like', 'b-priority-fast-%')->count() === 9,
    'A stale completed source did not finish its saved cycle beside the fair rotation.');
foreach (['c-partial-one', 'd-partial-two'] as $offset => $key) {
    $priorityDefinitions[$key] = [...$definition,
        'pages' => array_map(static fn ($index) => 'https://calendar.example.com/'.$key.'/'.$index, range(1, 8))];
    config(['event_sources.sources' => $priorityDefinitions]);
    Carbon::setTestNow('2026-12-06 13:3'.($offset + 1).':00 UTC');
    CarbonImmutable::setTestNow(Carbon::now());
    $assert(Artisan::call($job, ['--source' => $key]) === 0
        && Cache::get('events:source-refresh:'.hash('sha256', $key))['next_page'] === 3,
        'A due partial source did not retain its next verified page.');
}
$beforePartialRotation = count($priorityFetcher->urls);
Carbon::setTestNow('2026-12-06 13:38:00 UTC');
CarbonImmutable::setTestNow(Carbon::now());
$assert(Artisan::call($job) === 0
    && in_array('https://calendar.example.com/c-partial-one/4', array_slice($priorityFetcher->urls, $beforePartialRotation), true)
    && in_array('https://calendar.example.com/d-partial-two/4', array_slice($priorityFetcher->urls, $beforePartialRotation), true)
    && EventSource::where('key', 'like', 'b-priority-fast-%')->count() === 11,
    'Two due multi-page sources did not resume alongside the fair rotation.');
$app->instance(EventSourceFetcher::class, $realFetcher);
$heldLock = Cache::lock('events:refresh-sources', 90);
$heldLock->get();
try {
    $assert(Artisan::call('events:refresh-sources') === 0, 'An overlapping source pass was allowed.');
} finally {
    $heldLock->release();
}

$durableFetcher = new class($row) extends EventSourceFetcher
{
    public array $urls = [];

    public function __construct(private \Closure $row) {}

    public function fetch(array $definition): string
    {
        $url = $definition['url'];
        $this->urls[] = $url;
        $id = trim(str_replace('/', '-', parse_url($url, PHP_URL_PATH)), '-');

        return json_encode(['events' => [($this->row)($id)]], JSON_THROW_ON_ERROR);
    }
};
$app->instance(EventSourceFetcher::class, $durableFetcher);
config(['event_sources.sources' => ['durable-page' => [...$definition,
    'pages' => array_map(static fn ($i) => 'https://calendar.example.com/durable/'.$i, range(1, 5))]]]);
$assert(Artisan::call($job, ['--source' => 'durable-page']) === 0
    && count($durableFetcher->urls) === 3
    && EventSource::where('key', 'durable-page')->firstOrFail()->last_succeeded_at === null,
    'The durable fixture did not stop after its first three pages.');
$checkpointKey = 'events:source-refresh:'.hash('sha256', 'durable-page');
$savedCheckpoint = DB::table('event_discovery_state')->where('name', $checkpointKey)->value('payload');
$assert(is_string($savedCheckpoint)
    && (json_decode($savedCheckpoint, true)['value']['next_page'] ?? null) === 3,
    'The exact source page cursor was not saved outside cache.');
$assert(Artisan::call($job, ['--source' => 'durable-page', '--dry-run' => true]) === 0
    && DB::table('event_discovery_state')->where('name', $checkpointKey)->value('payload') === $savedCheckpoint,
    'A dry run changed the durable source checkpoint.');
Cache::flush();
$durableFetcher->urls = [];
$assert(Artisan::call($job, ['--source' => 'durable-page']) === 0
    && $durableFetcher->urls === ['https://calendar.example.com/durable/4', 'https://calendar.example.com/durable/5']
    && EventSource::where('key', 'durable-page')->firstOrFail()->last_succeeded_at !== null,
    'A cache clear restarted the verified source from page one instead of resuming its database cursor.');

$delayedFetcher = new class extends EventSourceFetcher
{
    public int $calls = 0;

    public function __construct() {}

    public function fetch(array $definition): string
    {
        $this->calls++;
        throw new SourceProviderCooldown(now()->timestamp + 3 * 86400);
    }
};
$app->instance(EventSourceFetcher::class, $delayedFetcher);
config(['event_sources.sources' => ['provider-delay' => [...$definition,
    'url' => 'https://calendar.example.com/provider-delay']]]);
$assert(Artisan::call($job, ['--source' => 'provider-delay']) === 0 && $delayedFetcher->calls === 1,
    'The provider Retry-After fixture was not saved.');
$retryKey = 'events:source-refresh:retry:'.hash('sha256', 'provider-delay');
$savedRetry = json_decode((string) DB::table('event_discovery_state')->where('name', $retryKey)->value('payload'), true);
$assert(($savedRetry['value']['until'] ?? 0) === now()->timestamp + 3 * 86400
    && ($savedRetry['expires_at'] ?? 0) > $savedRetry['value']['until'],
    'The durable retry expires before a three-day provider Retry-After.');
Cache::flush();
$manyRetryKeys = array_map(static fn ($i) => 'events:source-refresh:retry:'.hash('sha256', 'rotation-'.$i), range(1, 1000));
$manyRetryKeys[] = $retryKey;
$manyRetries = app(SourceRefreshCheckpoint::class)->getMany($manyRetryKeys, []);
$assert(count($manyRetries) === 1001 && ($manyRetries[$retryKey]['until'] ?? 0) === $savedRetry['value']['until'],
    'A 1,001-source retry rotation exceeded SQLite bind limits or lost a durable cooldown.');
$assert(Artisan::call($job) === 0 && $delayedFetcher->calls === 1,
    'A cache clear bypassed the provider Retry-After.');

$venueIndex = app(VenueCalendarIndex::class);
$beforeShow = CarbonImmutable::parse('2027-01-01T23:30:00Z'); // 00:30 on 2 January in Bonn.
$assert($venueIndex->isCurrentAnnouncement(['end_date' => '2027-01-02', 'timezone' => 'Europe/Berlin'], $beforeShow, 'UTC'),
    'A date-only unknown finish discarded a same-day future venue screening at local midnight.');
$assert(! $venueIndex->isCurrentAnnouncement(['end_date' => '2027-01-02', 'timezone' => 'Europe/Berlin'], CarbonImmutable::parse('2027-01-02T23:01:00Z'), 'UTC'),
    'A date-only announcement remained current after the venue local day ended.');
$assert(! $venueIndex->isCurrentAnnouncement(['end_date' => '2027-01-02T00:00:00+01:00', 'timezone' => 'Europe/Berlin'], $beforeShow, 'UTC'),
    'A specific past closing time was incorrectly expanded to the local day end.');
$assert($venueIndex->isCurrentAnnouncement(['end_date' => 'not-a-date'], $beforeShow, 'UTC'),
    'Malformed dates must reach the normalizer for explicit review.');

echo "PASS {$checks} checks: bounded source rotation, durable page and provider retry checkpoints, fairness, partial success/errors, parser review notes, remaining-network budgets, pending-row resumption, unchanged event timestamps, dry runs, locks and source-specific incident recovery. In-memory database and fake HTTP only.\n";
