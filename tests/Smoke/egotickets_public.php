<?php

/** Isolated eGotickets reader/parser/continuation checks; --captured uses saved primary pages only. */
use App\Models\EventSource;
use App\Services\EventSources\AnnouncedEventImporter;
use App\Services\EventSources\AnnouncedEventNormalizer;
use App\Services\EventSources\EgoticketsPublicCalendar;
use App\Services\EventSources\EventFeedParser;
use App\Services\EventSources\EventSourceFetcher;
use App\Services\EventSources\SourcePagePending;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Carbon;

$root = getenv('TRYBE_APP_ROOT') ?: dirname(__DIR__, 2);
require $root.'/vendor/autoload.php';
foreach (['APP_ENV' => 'testing', 'DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => ':memory:', 'CACHE_STORE' => 'array', 'MAIL_MAILER' => 'array', 'LOG_CHANNEL' => 'null'] as $key => $value) {
    putenv($key.'='.$value);
}
$app = require $root.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
Carbon::setTestNow('2026-12-06 12:00:00 UTC');
config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:', 'cache.default' => 'array', 'mail.default' => 'array', 'event_sources.max_events_per_source' => 200]);
DB::purge();
Http::preventStrayRequests();
set_exception_handler(static function (Throwable $e) {
    fwrite(STDERR, 'FAIL '.$e->getMessage()."\n");
    exit(1);
});
$checks = 0;
$check = function (bool $ok, string $label) use (&$checks) {
    if (! $ok) {
        throw new RuntimeException($label);
    }$checks++;
};
$reader = app(EgoticketsPublicCalendar::class);
$parser = app(EventFeedParser::class);
$normalizer = app(AnnouncedEventNormalizer::class);
$defaults = ['timezone' => 'Africa/Accra', 'country_code' => 'GH', 'city' => 'Accra'];
$url = 'https://egotickets.com/events?city=accra&country=gh&startdate=this-month';
$definition = ['url' => $url, 'format' => 'egotickets-public', 'allowed_hosts' => ['egotickets.com'], 'ticket_hosts' => ['egotickets.com'], 'artwork_hosts' => ['egotickets-core-cdn.s3.eu-north-1.amazonaws.com'], '_timeout' => 20];
$event = fn ($n) => ['@type' => 'Event', 'name' => 'Published night '.$n, 'url' => 'https://egotickets.com/events/night-'.$n, 'startDate' => '2026-12-10T20:00:00+00:00', 'location' => ['@type' => 'Place', 'name' => 'Example Club', 'address' => ['addressLocality' => 'Accra', 'addressCountry' => 'GH']]];
$html = function (array $events, ?string $next = null) {
    $s = '<script type="application/ld+json">'.json_encode(['@type' => 'ItemList', 'itemListElement' => array_map(fn ($e) => ['item' => $e], $events)]).'</script>';
    foreach ($events as $i => $e) {
        $s .= '<a href="'.parse_url($e['url'], PHP_URL_PATH).'"><img src="https://egotickets-core-cdn.s3.eu-north-1.amazonaws.com/production/uploads/event/banner_photo/'.($i + 1).'/social-flyer.jpg"></a>';
    }if ($next) {
        $s .= '<link rel="next" href="'.htmlspecialchars(parse_url($next, PHP_URL_PATH).'?'.parse_url($next, PHP_URL_QUERY), ENT_QUOTES).'">';
    }

    return $s;
};
$ics = fn ($n) => "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nBEGIN:VEVENT\r\nUID:egotickets.com-$n\r\nDTSTART:20261210T200000Z\r\nDTEND:20261210T230000Z\r\nSUMMARY:Published night $n\r\nDESCRIPTION:PRIVATE_UNUSED_BODY\r\nLOCATION:Example Club\\, Accra\\, GH\r\nURL:https://egtks.com/e/$n\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n";
$enzoUrl = 'https://egotickets.com/enzoaccra';
$enzoEvent = $event(3);
$enzoEvent['location']['name'] = 'Enzo';
$enzoHtml = function (array $events) {
    $body = '<h1>ENZO</h1><p>@enzoaccra · Venue · Accra, Ghana</p><script type="application/ld+json">'.json_encode($events).'</script>';
    foreach ($events as $i => $item) {
        $body .= '<a href="'.parse_url($item['url'], PHP_URL_PATH).'"><img src="https://egotickets-core-cdn.s3.eu-north-1.amazonaws.com/production/uploads/event/banner_photo/'.($i + 1).'/social-flyer.jpg"></a>';
    }

    return $body;
};
$check($reader->canonicalIndex($enzoUrl) === $enzoUrl, 'the fixed reviewed ENZO venue calendar is allowed');
foreach ([$enzoUrl.'/past-events', $enzoUrl.'?month=2027-01', 'https://egotickets.com/otherclub', 'http://egotickets.com/enzoaccra'] as $bad) {
    try {
        $reader->canonicalIndex($bad);
        $check(false, 'unreviewed venue calendar accepted');
    } catch (InvalidArgumentException) {
        $check(true, 'unreviewed venue path or query rejected');
    }
}
$enzoPage = $reader->index($enzoHtml([$enzoEvent]), $enzoUrl);
$check(count($enzoPage['candidates']) === 1 && $enzoPage['next_pages'] === [], 'venue page produces one bounded same-card announcement');
$check($enzoPage['candidates'][0]['artwork_url'] === 'https://egotickets-core-cdn.s3.eu-north-1.amazonaws.com/production/uploads/event/banner_photo/1/social-flyer.jpg', 'venue event keeps its own flyer');
$otherVenue = $enzoEvent;
$otherVenue['location']['name'] = 'Another Club';
$check($reader->index($enzoHtml([$otherVenue]), $enzoUrl)['candidates'] === [], 'unrelated venue on ENZO page is held');
try {
    $reader->index(str_replace('@enzoaccra', '@anotherclub', $enzoHtml([$enzoEvent])), $enzoUrl);
    $check(false, 'venue identity change accepted');
} catch (RuntimeException) {
    $check(true, 'venue identity change prevents import');
}
$check($reader->index(str_replace('social-flyer.jpg', 'placeholder.jpg', $enzoHtml([$enzoEvent])), $enzoUrl)['candidates'] === [], 'venue card without specific artwork is held');
$next = $url.'&last_day=2026-12-10&page=2';
$unfiltered = 'https://egotickets.com/events?city=accra&country=gh';
$check($reader->canonicalIndex($unfiltered) === $unfiltered, 'upcoming source has no month or date filter');
$futureNext = $unfiltered.'&last_day=2027-03-20&page=30';
$check($reader->canonicalIndex($futureNext) === $futureNext, 'a published next page can continue into later announced months');
$check($reader->index($html([$event(1)], $futureNext), $unfiltered)['next_pages'] === [], 'next link cannot jump over unobserved pages');
$check($reader->index($html([$event(1)], $url.'&last_day=2026-12-10&page=2'), $unfiltered)['next_pages'] === [], 'unfiltered source cannot silently switch to this-month discovery');
$page = $reader->index($html([$event(1), $event(2)], $next), $url);
$check(count($page['candidates']) === 2 && $page['next_pages'] === [$next], 'same-card candidates and one canonical nextlink preserved');
$check($page['candidates'][0]['artwork_url'] !== $page['candidates'][1]['artwork_url'], 'each event retains its own exact card flyer');
foreach (['http://egotickets.com/events?city=accra&country=gh&startdate=this-month', 'https://evil.test/events?city=accra&country=gh&startdate=this-month', 'https://egotickets.com/admin?city=accra&country=gh&startdate=this-month', $url.'&page=101', $url.'&page=2&token=secret', str_replace('city=accra', 'city=kumasi', $url), 'https://user@egotickets.com/events?city=accra&country=gh&startdate=this-month', $url.'&last_day=2026-02-30'] as $bad) {
    try {
        $reader->canonicalIndex($bad);
        $check(false, 'unsafe index accepted');
    } catch (InvalidArgumentException) {
        $check(true, 'unsafe index/cursor rejected');
    }
}
$bad = $event(1);
$bad['location']['address']['addressCountry'] = 'NG';
$check($reader->index($html([$bad]), $url)['candidates'] === [], 'explicit foreign country notmasked');
$bad = $event(1);
$bad['location']['name'] = 'Kumasi Stadium';
$check($reader->index($html([$bad]), $url)['candidates'] === [], 'conflictingvenuecity reviewed');
$bad = $event(1);
$bad['name'] = 'Probe Fund Test Event';
$check($reader->index($html([$bad]), $url)['candidates'] === [], 'synthetic test listing excluded');
$bad['name'] = 'Kodzi Reawakened Cultural Village Vendors Space Tickets';
$check($reader->index($html([$bad]), $url)['candidates'] === [], 'vendor space sales do not become public nightlife performances');
$badHtml = str_replace('social-flyer.jpg', 'placeholder.jpg', $html([$event(1)]));
$check($reader->index($badHtml, $url)['candidates'] === [], 'generic poster excluded');
$badHtml = str_replace('egotickets-core-cdn.s3.eu-north-1.amazonaws.com', '127.0.0.1', $html([$event(1)]));
$check($reader->index($badHtml, $url)['candidates'] === [], 'private imagehost cannot be fetched or projected');
$row = $reader->withCalendar($page['candidates'][0], $ics(1));
$n = $normalizer->normalize($row, $definition);
$check($n['id'] === 'egotickets.com-1' && $n['end_date'] === '2026-12-10T23:00:00+00:00', 'native ICSidentity and announcedfinish retained');
$check(! str_contains(json_encode($n), 'PRIVATE') && ! isset($n['recurrence']), 'calendarbody/inferredrecurrence notprojected');
$longCalendar = str_replace('DTEND:20261210T230000Z', 'DTEND:20270319T230000Z', $ics(1));
try {
    $reader->withCalendar($page['candidates'][0], $longCalendar);
    $check(false, 'multi-month listing accepted as a single dated event');
} catch (RuntimeException) {
    $check(true, 'multi-month calendar spans held instead of pretending every night is a performance');
}
$festival = $reader->withCalendar($page['candidates'][0], str_replace('DTEND:20261210T230000Z', 'DTEND:20261226T230000Z', $ics(1)));
$check((new DateTimeImmutable($festival['end_date']))->getTimestamp() === (new DateTimeImmutable('2026-12-26T23:00:00+00:00'))->getTimestamp(), 'a genuine bounded multi-day festival retains its announced dates');
$series = $page['candidates'][0];
$series['_announced_series'] = true;
try {
    $reader->withCalendar($series, str_replace('20261210T230000Z', '20270310T230000Z', $ics(1)));
    $check(false, 'badge must not turn a spanning series into a continuous event');
} catch (RuntimeException) {
    $check(true, 'long series needs exact occurrence evidence; badge does not generate dates');
}
foreach ([str_replace('200000Z', '210000Z', $ics(1)), str_replace('Published night 1', 'Another event', $ics(1)), str_replace('egotickets.com-1', 'unknownid', $ics(1))] as $bad) {
    try {
        $reader->withCalendar($page['candidates'][0], $bad);
        $check(false, 'conflicting calendar accepted');
    } catch (RuntimeException) {
        $check(true, 'conflicting calendar identity/title/date reviewed');
    }
}
class EgoFixtureFetcher extends EventSourceFetcher
{
    public array $requests = [];

    public array $fixtures = [];

    public array $failures = [];

    public float $delay = 0;

    public function __construct() {}

    public function fetch(array $d): string
    {
        $u = $d['url'];
        $this->requests[] = $u;
        if (($this->failures[$u] ?? 0) > 0) {
            $this->failures[$u]--;
            throw new RuntimeException('unavailable');
        }if ($this->delay) {
            usleep((int) ($this->delay * 1_000_000));
        }

        return $this->fixtures[$u] ?? throw new RuntimeException('Missingfixture');
    }
}
$f = new EgoFixtureFetcher;
$f->fixtures = [$url => $html([$event(1), $event(2)], $next), $event(1)['url'] => $ics(1), $event(2)['url'] => $ics(2)];
$enzoFetcher = new EgoFixtureFetcher;
$enzoFetcher->fixtures = [$enzoUrl => $enzoHtml([$enzoEvent]), $enzoEvent['url'] => $ics(3)];
$enzoDefinition = $definition;
$enzoDefinition['url'] = $enzoUrl;
$enzoRows = $parser->parse($reader->fetch($enzoDefinition + ['_dry_run' => true], $enzoFetcher), 'egotickets-public', $enzoUrl, $defaults);
$check(count($enzoRows) === 1 && $enzoRows[0]['id'] === 'egotickets.com-3' && $enzoRows[0]['venue_name'] === 'Enzo', 'fixed venue index and matching ICS yield one dated Accra event');
$check($enzoFetcher->requests === [$enzoUrl, $enzoEvent['url']], 'venue adapter fetches only its fixed index and linked detail');
$f->failures[$event(2)['url']] = 1;
try {
    $reader->fetch($definition, $f);
    $check(false, 'temporary failure shouldresume');
} catch (SourcePagePending$e) {
    $check($e->failed, 'unavailable detail saves progress with errorstatus');
}
$body = $reader->fetch($definition, $f);
$rows = $parser->parse($body, 'egotickets-public', $url, $defaults);
$check(count($rows) === 2 && $parser->nextPageUrls() === [$next], 'resumed page returns allvalidrows andnextlink');
$excludedRows = $parser->parse($body, 'egotickets-public', $url, $defaults + ['excluded_event_ids' => ['egotickets.com-1']]);
$check(count($excludedRows) === 1 && $excludedRows[0]['id'] === 'egotickets.com-2', 'exact reviewed identity exclusions preserve other events and future unrelated titles');
$aggregate = json_decode($body, true);
$aggregate['_review_issues'] = ['Several incomplete announcements share one bounded review reason.'];
$aggregate['_reviewed_exclusions'] = 4;
$parser->parse(json_encode($aggregate), 'egotickets-public', $url, $defaults);
$check($parser->reviewedExclusions() === 4 && count($parser->reviewIssues()) === 1, 'aggregated review text retains the exact exclusion count');
$counts = array_count_values($f->requests);
$check($counts[$url] === 1 && $counts[$event(1)['url']] === 1 && $counts[$event(2)['url']] === 2, 'completed index/details are not refetched on resume');
$parser->parse(json_encode(['events' => [], '_next_pages' => [], '_review_issues' => []]), 'egotickets-public', $url, $defaults);
$check($parser->nextPageUrls() === [] && $parser->reviewedExclusions() === 0, 'nextpage and reviewed exclusion state reset for each parse');
$f->requests = [];
$f->failures = [$event(1)['url'] => 3];
for ($i = 0; $i < 2; $i++) {
    try {
        $reader->fetch($definition, $f);
    } catch (SourcePagePending) {
    }
}
$rows = $reader->parse($reader->fetch($definition, $f), $defaults);
$check(count($rows) === 1 && $reader->reviewIssues() !== [], 'one repeatedlyunavailable detail doesnotblockallotherannouncements');
Cache::flush();
$f->requests = [];
$f->failures = [$event(2)['url'] => 1];
try {
    $reader->fetch($definition + ['_dry_run' => true], $f);
} catch (SourcePagePending) {
}$reader->fetch($definition + ['_dry_run' => true], $f);
$counts = array_count_values($f->requests);
$check($counts[$url] === 2 && $counts[$event(1)['url']] === 2, 'dryrun writesno resumableprogress');
Cache::flush();
Carbon::setTestNow('2026-12-06 23:58:00 UTC');
$overnight = new EgoFixtureFetcher;
$overnight->fixtures = [$url => $html([$event(1), $event(2)], $next), $event(1)['url'] => $ics(1), $event(2)['url'] => $ics(2)];
$overnight->failures[$event(2)['url']] = 1;
try {
    $reader->fetch($definition, $overnight);
    $check(false, 'detail failure should save its exact cursor before midnight');
} catch (SourcePagePending $e) {
    $check($e->failed, 'detail failure remains visible before midnight');
}
$overnightKey = 'events:ego:public-page:v2:'.hash('sha256', $url);
$check((Cache::get($overnightKey)['offset'] ?? null) === 1, 'page cursor was not saved before midnight');
Carbon::setTestNow('2026-12-07 00:05:00 UTC');
$overnightRows = $parser->parse($reader->fetch($definition, $overnight), 'egotickets-public', $url, $defaults);
$counts = array_count_values($overnight->requests);
$check(count($overnightRows) === 2 && $counts[$url] === 1 && $counts[$event(1)['url']] === 1
    && $counts[$event(2)['url']] === 2, 'UTC date change refetched completed page/details instead of resuming');
Carbon::setTestNow('2026-12-06 12:00:00 UTC');
Cache::flush();
if (in_array('--captured', $argv, true)) {
    $base = dirname(__DIR__, 2).'/work/operations-agent/accra-expansion';
    $total = 0;
    $matched = [];
    $issues = [];
    foreach (glob($base.'/ego-index-*.html') as $path) {
        $htmlBody = file_get_contents($path);
        $p = $reader->index($htmlBody, $url);
        foreach ($p['candidates'] as $c) {
            $file = $base.'/ego-detail-'.basename(parse_url($c['source_url'], PHP_URL_PATH)).'.html';
            if (! is_file($file)) {
                continue;
            }try {
                $r = $reader->withCalendar($c, file_get_contents($file));
                $normalizer->normalize($r, $definition);
                $matched[$r['id']] = true;
                $total++;
            } catch (Throwable$e) {
                $issues[] = $c['source_url'].': '.$e->getMessage();
            }
        }
    }$snapshot = json_decode(file_get_contents($base.'/normalized-new-events.json'), true)['events'];
    $ids = array_column(array_filter($snapshot, fn ($r) => $r['source_key'] === 'egotickets-accra'), 'id');
    $difference = array_values(array_diff($ids, array_keys($matched)));
    sort($difference);
    $check($difference === ['egotickets.com-70455', 'egotickets.com-70635'], 'manual source IDs match primary ICS; the two extra ENZO records came from separately verified venue day cards');
    $check($total > 100 && $issues === [], 'over100 capturedannouncements passprimaryJSONLD/card/ICS normalization');
    $futureRows = json_decode(file_get_contents($base.'/future-normalized-events.json'), true)['events'];
    foreach ($futureRows as $future) {
        $check($normalizer->normalize($future, $definition)['start_date'] === $future['start_date'], 'actual January, February and March dates survive normalization without invented slots');
    }
    echo 'Captured primary calendar rows: '.$total."\n";
}

// The application command resumes dynamically discovered pages within its existing budget.
Schema::create('event_sources', function (Blueprint $table) {
    $table->id();
    $table->string('key')->unique();
    $table->string('name');
    $table->text('url');
    $table->string('format');
    $table->boolean('enabled');
    $table->boolean('is_official');
    $table->boolean('auto_publish');
    $table->timestamp('verified_at')->nullable();
    $table->timestamp('last_fetched_at')->nullable();
    $table->timestamp('last_succeeded_at')->nullable();
    $table->text('last_error')->nullable();
    $table->timestamps();
});
class EgoFixtureImporter extends AnnouncedEventImporter
{
    public array $ids = [];

    public function __construct() {}

    public function import(string $key, array $rows, bool $dryRun = false): array
    {
        foreach ($rows as $row) {
            if (! $dryRun) {
                $this->ids[] = $row['id'];
            }
        }

        return ['created' => count($rows), 'updated' => 0, 'review' => 0, 'duplicates' => 0, 'protected' => 0, 'occurrences' => 0, 'errors' => []];
    }
}
class EgoDelegatingFixtureFetcher extends EgoFixtureFetcher
{
    public function fetch(array $definition): string
    {
        return ($definition['format'] ?? '') === 'egotickets-public'
            ? app(EgoticketsPublicCalendar::class)->fetch($definition, $this)
            : parent::fetch($definition);
    }
}
Cache::flush();
$dynamic = new EgoDelegatingFixtureFetcher;
$importer = new EgoFixtureImporter;
for ($pageNumber = 1; $pageNumber <= 4; $pageNumber++) {
    $pageUrl = $pageNumber === 1 ? $url : $url.'&last_day=2026-12-10&page='.$pageNumber;
    $nextUrl = $pageNumber < 4 ? $url.'&last_day=2026-12-10&page='.($pageNumber + 1) : null;
    $dynamic->fixtures[$pageUrl] = $html([$event($pageNumber)], $nextUrl);
    $dynamic->fixtures[$event($pageNumber)['url']] = $ics($pageNumber);
}
$app->instance(EventSourceFetcher::class, $dynamic);
$app->instance(AnnouncedEventImporter::class, $importer);
config(['event_sources.sources.dynamic-ego' => $definition + ['enabled' => true, 'fetch_enabled' => true, 'name' => 'Public Accra programme', 'official' => true, 'auto_publish' => true, 'verified_at' => '2026-12-01', 'default_timezone' => 'Africa/Accra', 'default_country_code' => 'GH', 'default_city' => 'Accra']]);
$check(Artisan::call('events:refresh-sources', ['--source' => 'dynamic-ego']) === 0, 'dynamic source command succeeds');
$stateKey = 'events:source-refresh:'.hash('sha256', 'dynamic-ego');
$state = Cache::get($stateKey);
$check(count($importer->ids) === 3 && count($state['pages']) === 4 && $state['next_page'] === 3, 'only three dynamically discovered pages run before the cursor resumes');
$check(EventSource::where('key', 'dynamic-ego')->value('last_succeeded_at') === null, 'partial dynamic source never claims full completion');
$check(Artisan::call('events:refresh-sources', ['--source' => 'dynamic-ego']) === 0 && count($importer->ids) === 4, 'next pass imports the fourth page exactly once');
$check(EventSource::where('key', 'dynamic-ego')->value('last_succeeded_at') !== null && count(Cache::get($stateKey)['pages']) === 1, 'completed cycle records success and starts fresh discovery from the configured index');
Cache::flush();
$dynamic->requests = [];
$dynamic->failures = [$event(2)['url'] => 1];
$before = count($importer->ids);
$check(Artisan::call('events:refresh-sources', ['--source' => 'dynamic-ego']) !== 0 && Cache::get($stateKey)['next_page'] === 1, 'temporary detail failure keeps the same source page instead of skipping it');
$check(Artisan::call('events:refresh-sources', ['--source' => 'dynamic-ego']) === 0 && count($importer->ids) === $before + 4, 'saved detail and command cursors complete the same cycle without losing rows');
$counts = array_count_values($dynamic->requests);
$check($counts[$url] === 1 && $counts[$url.'&last_day=2026-12-10&page=2'] === 1, 'resumption does not refetch completed indexes');
Http::assertNothingSent();
$check(true, 'noexternalrequestsorrealimports');
echo 'PASS '.$checks." eGotickets publiccalendarchecks\n";
