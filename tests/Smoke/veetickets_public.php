<?php

/** Isolated adapter checks. Optional real captured programme: --captured. No imports or network. */

use App\Services\EventSources\AnnouncedEventNormalizer;
use App\Services\EventSources\ConfiguredEventSources;
use App\Services\EventSources\EventFeedParser;
use App\Services\EventSources\VeeticketsPublicCalendar;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

$root = dirname(__DIR__, 2);
require $root.'/vendor/autoload.php';
foreach (['APP_ENV' => 'testing', 'DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => ':memory:', 'CACHE_STORE' => 'array', 'MAIL_MAILER' => 'array', 'LOG_CHANNEL' => 'null'] as $key => $value) {
    putenv($key.'='.$value);
}
$app = require $root.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:', 'cache.default' => 'array', 'mail.default' => 'array', 'event_sources.max_events_per_source' => 200]);
DB::purge();
Http::preventStrayRequests();
$checks = 0;
$check = function (bool $ok, string $label) use (&$checks): void {
    if (! $ok) {
        throw new RuntimeException('FAIL: '.$label);
    } $checks++;
};
$check(DB::connection()->getDatabaseName() === ':memory:', 'database is isolated');
$defaults = ['timezone' => 'Africa/Accra', 'country_code' => 'GH', 'city' => 'Accra'];
$definition = ['enabled' => true, 'fetch_enabled' => true, 'format' => 'veetickets-public', 'url' => 'https://www.veetickets.com/', 'default_timezone' => 'Africa/Accra', 'default_country_code' => 'GH', 'default_city' => 'Accra', 'allowed_hosts' => ['www.veetickets.com'], 'ticket_hosts' => ['www.veetickets.com'], 'artwork_hosts' => ['res.cloudinary.com']];
config(['event_sources.sources.fixture-vee' => $definition]);
$check(app(ConfiguredEventSources::class)->definition('fixture-vee')['format'] === 'veetickets-public', 'configured adapter is recognized');
$adapter = app(VeeticketsPublicCalendar::class);
$parser = app(EventFeedParser::class);
$normalizer = app(AnnouncedEventNormalizer::class);
$event = ['_id' => str_repeat('a', 24), 'name' => 'A real announced night', 'location' => ['coordinates' => [0, 0], 'address' => 'ENZO, Boundary Road, Accra, Ghana'], 'venueName' => 'ENZO', 'city' => 'Accra', 'description' => '<p>Published event description.</p>', 'startDate' => '2026-12-18T00:00:00.000Z', 'endDate' => '2026-12-19T00:00:00.000Z', 'startTime' => '19:00', 'endTime' => '06:00', 'photos' => [['url' => 'https://res.cloudinary.com/example/image/upload/events/official-flyer.jpg']], 'suffix' => 'announced-night', 'isActive' => true, 'showOnWeb' => true, 'rsvp' => [['email' => 'PRIVATE_CONTACT', 'phone' => 'PRIVATE_PHONE']], 'tickets' => [['customer' => 'PRIVATE_CUSTOMER']]];
$html = fn (array $events) => '<!doctype html><script>self.__next_f.push('.json_encode([1, 'a:'.json_encode(['events' => $events])."\n"], JSON_HEX_TAG).')</script>';
$parse = fn (array $events) => $parser->parse($html($events), 'veetickets-public', $definition['url'], $defaults);
$rows = $parse([$event, $event]);
$check(count($rows) === 1 && $rows[0]['id'] === $event['_id'], 'duplicate trending and upcoming cards retain one stable source identity');
$row = $normalizer->normalize($rows[0], $definition);
$check($row['start_date'] === '2026-12-18T19:00:00+00:00' && $row['end_date'] === '2026-12-19T06:00:00+00:00', 'separate published date and time fields are combined exactly');
$check($row['timezone'] === 'Africa/Accra' && $row['city'] === 'Accra' && $row['country_code'] === 'GH', 'reviewed local timezone and explicit city are retained');
$check($row['source_url'] === 'https://www.veetickets.com/events/announced-night' && $row['external_ticket_url'] === $row['source_url'], 'booking provenance uses a fixed official origin and published slug');
$check($row['artwork_url'] === $event['photos'][0]['url'] && $row['venue_latitude'] === null && $row['venue_longitude'] === null, 'actual flyer is preserved and generic zero coordinates are not inferred');
$check(! str_contains(json_encode($rows), 'PRIVATE') && ! isset($row['rsvp'], $row['tickets']), 'RSVP contact and ticket data are never projected');
$bad = $event;
$bad['endDate'] = $bad['startDate'];
$bad['endTime'] = '01:00';
$check($parse([$bad]) === [] && str_contains(implode(' ', $parser->reviewIssues()), 'no date was advanced'), 'conflicting overnight end is held for review without guessing tomorrow');
$bad = $event;
unset($bad['endTime']);
$rows = $parse([$bad]);
$row = $normalizer->normalize($rows[0], $definition);
$check($row['end_time_to_be_confirmed'] && $row['end_date'] === '2026-12-19T23:59:59+00:00', 'missing finish uses the announced calendar bound with explicit TBA');
$bad = $event;
$bad['city'] = 'Kumasi';
$bad['location']['address'] = 'Baba Yara Stadium, Kumasi, Ghana';
$check($parse([$bad]) === [], 'another Ghanaian city is not relabelled Accra');
$bad['city'] = 'Toronto';
$bad['location']['address'] = 'Toronto, Canada';
$check($parse([$bad]) === [], 'foreign country events are outside the scoped source');
$bad = $event;
$bad['country'] = 'Canada';
$check($parse([$bad]) === [] && $parser->reviewIssues() !== [], 'explicit conflicting country is held for review');
foreach ([['startDate', '2026-02-30T00:00:00.000Z'], ['startDate', '2026-12-18T12:00:00.000Z'], ['startTime', '25:00'], ['suffix', '../../admin'], ['suffix', 'https://evil.test'], ['name', 'Probe Fund Test Event']] as [$field, $value]) {
    $bad = $event;
    $bad[$field] = $value;
    $check($parse([$bad]) === [] && $parser->reviewIssues() !== [], 'invalid published field is reviewed: '.$field);
}
$bad = $event;
$bad['photos'] = [['url' => 'https://example.test/placeholder.jpg']];
$check($parse([$bad]) === [], 'generic placeholder cannot stand in for a flyer');
$bad = $event;
$bad['photos'][0]['url'] = 'https://127.0.0.1/private.jpg';
try {
    $normalizer->normalize($parse([$bad])[0], $definition);
    $check(false, 'private image host must fail');
} catch (InvalidArgumentException) {
    $check(true, 'private image host is rejected by the unchanged source policy');
}
$bad = $event;
$bad['isActive'] = false;
$check($parse([$bad]) === [], 'inactive record cannot publish');
$bad = $event;
$bad['showOnWeb'] = false;
$check($parse([$bad]) === [], 'nonpublic record cannot publish');
$bad = $event;
$bad['name'] = 'Conflicting title';
$check($parse([$event, $bad]) === [] && str_contains(implode(' ', $parser->reviewIssues()), 'conflicting repeated'), 'conflicting repeated identity is quarantined');
$rows = $parse([$event]);
$check(count($rows) === 1 && $parser->reviewIssues() === [], 'review issues reset on the next parse');
$excluded = $defaults + ['exclude_patterns' => ['~^A real announced night$~']];
$check($parser->parse($html([$event]), 'veetickets-public', $definition['url'], $excluded) === [], 'configured exact review exclusions still apply');
try {
    $adapter->parse($html([$event]), array_replace($defaults, ['timezone' => 'Europe/London']));
    $check(false, 'wrong defaults fail');
} catch (RuntimeException) {
    $check(true, 'unreviewed timezone defaults fail closed');
}
try {
    $adapter->parse('<script>fetch("https://evil.test")</script>', $defaults);
    $check(false, 'arbitrary JS is not a feed');
} catch (RuntimeException) {
    $check(true, 'no JavaScript is executed or treated as an announcement');
}
try {
    $adapter->parse(str_repeat('x', 2_000_001), $defaults);
    $check(false, 'oversized feed rejected');
} catch (RuntimeException) {
    $check(true, 'oversized programme fails closed');
}
$tooMany = [];
for ($i = 0; $i < 201; $i++) {
    $tooMany[] = array_replace($event, ['_id' => str_pad(dechex($i), 24, '0', STR_PAD_LEFT)]);
}
try {
    $parse($tooMany);
    $check(false, 'oversized announced record count rejected');
} catch (RuntimeException) {
    $check(true, 'announcements remain bounded to200');
}
if (in_array('--captured', $argv, true)) {
    $body = file_get_contents($root.'/work/operations-agent/accra-expansion/veetickets.html');
    $rows = $parser->parse($body, 'veetickets-public', $definition['url'], $defaults + ['exclude_patterns' => ['~^(?:BHIM Festival 2026|CREATIVE CONVOS)$~iu']]);
    $check(count($rows) === 26, 'actual captured public programme yields26 reviewed Accra announcements after livealias/finishconflict exclusions');
    foreach ($rows as $row) {
        $check((bool) $normalizer->normalize($row, $definition)['artwork_url'], 'captured announcement passes current normalizer with real image');
    }
    $snapshot = json_decode(file_get_contents($root.'/work/operations-agent/accra-expansion/normalized-new-events.json'), true)['events'];
    $ids = array_column(array_filter($snapshot, fn ($row) => $row['source_key'] === 'veetickets-accra'), 'id');
    $actual = array_column($rows, 'id');
    sort($ids);
    sort($actual);
    $check($ids === $actual, 'future automatic feed identity matches the reviewed manual batch exactly');
}
Http::assertNothingSent();
$check(true, 'parser makes no external requests');
echo 'PASS '.$checks." Veetickets public calendar checks; no imports, sends or external requests.\n";
