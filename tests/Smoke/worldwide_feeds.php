<?php

/** Run: php tests/Smoke/worldwide_feeds.php [--captured] [--live]. Never imports events. */

use App\Services\EventSources\AnnouncedEventNormalizer;
use App\Services\EventSources\ConfiguredEventSources;
use App\Services\EventSources\EventFeedParser;
use App\Services\EventSources\EventSourceFetcher;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;

$root = dirname(__DIR__, 2);
require $root.'/vendor/autoload.php';
foreach (['APP_ENV' => 'testing', 'DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => ':memory:', 'CACHE_STORE' => 'array', 'LOG_CHANNEL' => 'null', 'MAIL_MAILER' => 'array'] as $key => $value) {
    putenv($key.'='.$value);
}
$app = require $root.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:', 'cache.default' => 'array', 'logging.default' => 'null', 'event_sources.max_events_per_source' => 200]);
Http::preventStrayRequests();
$checks = 0;
$check = function (bool $condition, string $label) use (&$checks): void {
    if (! $condition) {
        throw new RuntimeException('FAIL: '.$label);
    }
    $checks++;
};
$parser = app(EventFeedParser::class);
$normalizer = app(AnnouncedEventNormalizer::class);
$policy = ['allowed_hosts' => ['venue.example.org'], 'ticket_hosts' => ['venue.example.org'], 'artwork_hosts' => ['venue.example.org']];
$defaults = ['timezone' => 'Europe/London', 'country_code' => 'GB', 'city' => 'London', 'venue_name' => 'Fixture Venue'];
$ical = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nX-WR-CALNAME:Fixture Venue\r\nBEGIN:VEVENT\r\nUID:announced-1\r\nDTSTART;TZID=UTC+0:20261211T194500\r\nDTEND;TZID=UTC+0:20261211T223000\r\nSUMMARY:Fixture\\, published event\r\nDESCRIPTION:First line\\nSecond line\r\nURL:https://venue.example.org/event/one\r\nLOCATION:11 Published Square\\, London\r\nGEO:51.5487082;-0.0764992\r\nATTACH;FMTTYPE=image/jpeg:https://venue.example.org/poster.jpg\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n";
$rows = $parser->parse($ical, 'ics', 'https://venue.example.org/calendar', $defaults);
$row = $normalizer->normalize($rows[0], $policy);
$check(count($rows) === 1 && $row['start_date'] === '2026-12-11T19:45:00+00:00', 'ICS preserves explicit start offset');
$check($row['end_date'] === '2026-12-11T22:30:00+00:00' && $row['artwork_url'] === 'https://venue.example.org/poster.jpg', 'ICS preserves exact finish and attached official artwork');
$check($row['city'] === 'London' && $row['venue_latitude'] === 51.5487082, 'ICS uses vetted location defaults and published geo');
$check($row['title'] === 'Fixture, published event' && str_contains($row['summary'], 'Second line'), 'ICS escaping is decoded as text');
$missingEnd = preg_replace('/DTEND[^\r]+\r\n/', '', $ical);
$rows = $parser->parse($missingEnd, 'ics', 'https://venue.example.org/calendar', $defaults);
$check($rows[0]['end_date'] === '2026-12-11' && $rows[0]['end_time_to_be_confirmed'], 'missing finish remains a date bound with TBC flag');
$allDay = str_replace(['DTSTART;TZID=UTC+0:20261211T194500', 'DTEND;TZID=UTC+0:20261211T223000'], ['DTSTART;VALUE=DATE:20261211', 'DTEND;VALUE=DATE:20261212'], $ical);
$rows = $parser->parse($allDay, 'ics', 'https://venue.example.org/calendar', $defaults);
$check($rows[0]['start_date'] === '2026-12-11' && $rows[0]['end_date'] === '2026-12-11', 'ICS exclusive all-day end is converted to inclusive calendar date');
$recurring = str_replace('END:VEVENT', "RRULE:FREQ=WEEKLY\r\nEND:VEVENT", $ical);
$check($parser->parse($recurring, 'ics', 'https://venue.example.org/calendar', $defaults) === [] && count($parser->reviewIssues()) === 1, 'unbounded recurrence is held for review rather than inventing occurrences');
$parser->parse($ical, 'ics', 'https://venue.example.org/calendar', $defaults);
$check($parser->reviewIssues() === [], 'review issues reset for each parse');
$summerWrongOffset = str_replace(['20261211T194500', '20261211T223000'], ['20270511T194500', '20270511T223000'], $ical);
$check($parser->parse($summerWrongOffset, 'ics', 'https://venue.example.org/calendar', $defaults) === [], 'fixed-offset calendar conflicts with IANA DST are held for review');
$utcSummer = str_replace(['DTSTART;TZID=UTC+0:20261211T194500', 'DTEND;TZID=UTC+0:20261211T223000'], ['DTSTART:20270511T184500Z', 'DTEND:20270511T213000Z'], $ical);
$check(count($parser->parse($utcSummer, 'ics', 'https://venue.example.org/calendar', $defaults)) === 1, 'explicit UTC instants remain authoritative across DST');

$event = ['@type' => 'Event', '@id' => 'published-id', 'name' => 'Fixture concert', 'url' => 'https://venue.example.org/event/one', 'startDate' => '2026-12-6T18:00+1:00', 'endDate' => '2026-12-6T23:50+1:00', 'image' => 'https://venue.example.org/©%20concert.jpg', 'location' => ['@type' => 'Place', 'name' => 'Fixture Venue', 'address' => 'Published Address']];
$berlin = ['timezone' => 'Europe/Berlin', 'country_code' => 'DE', 'city' => 'Berlin', 'exclude_patterns' => ['~HEUTE GESCHLOSSEN|TODAY CLOSED~iu']];
$rows = $parser->parse(json_encode([$event]), 'eventon', 'https://venue.example.org', $berlin);
$check($rows[0]['start_date'] === '2026-12-06T18:00:00+01:00', 'EventON padding canonicalization preserves announced date and offset');
$check($rows[0]['artwork_url'] === 'https://venue.example.org/%C2%A9%20concert.jpg', 'literal Unicode paths are URI encoded exactly once');
$normalizer->normalize($rows[0], $policy);
$wrong = [...$event, 'startDate' => '2027-03-29T20:30+1:00', 'endDate' => '2027-03-29T23:50+1:00'];
$check($parser->parse(json_encode([$wrong]), 'eventon', 'https://venue.example.org', $berlin) === [] && str_contains(implode(' ', $parser->reviewIssues()), 'offset conflicts'), 'Germany summer offset conflicts are explicitly excluded for review');
$closed = [...$event, 'name' => 'HEUTE GESCHLOSSEN / TODAY CLOSED'];
$check($parser->parse(json_encode([$closed]), 'eventon', 'https://venue.example.org', $berlin) === [], 'configured closure notices do not become concerts');
$overlong = [...$event, '@id' => str_repeat('x', 192)];
$check($parser->parse(json_encode([$overlong]), 'eventon', 'https://venue.example.org', $berlin) === [] && str_contains(implode(' ', $parser->reviewIssues()), 'not truncated'), 'overlong source IDs remain excluded rather than truncated');

$item = ['title' => 'Fixture Australian show', 'link' => 'https://venue.example.org/event/au', 'moshtix:eventid' => 'announced-2', 'moshtix:eventstartdatetime' => 'Sun, 10 Jan 2027 19:00', 'moshtix:eventfinishdatetime' => 'Sun, 10 Jan 2027 23:00', 'moshtix:venuetitle' => 'Fixture Venue', 'moshtix:venueaddress' => '38 Published St', 'moshtix:venuesuburb' => 'Darlinghurst', 'moshtix:venuestate' => 'NSW', 'moshtix:venuePostcode' => '2010', 'moshtix:eventstatus' => 'live', 'enclosure' => ['@url' => 'https://venue.example.org/au-poster.jpg']];
$mosh = fn ($item) => json_encode(['rss' => ['channel' => ['item' => [$item]]]]);
$sydney = ['timezone' => 'Australia/Sydney', 'country_code' => 'AU', 'city' => 'Sydney'];
$rows = $parser->parse($mosh($item), 'moshtix', 'https://venue.example.org/feed', $sydney);
$check($rows[0]['start_date'] === '2027-01-10T19:00:00+11:00' && $rows[0]['city'] === 'Sydney', 'Moshtix local dates use the vetted DST-aware timezone and city');
$normalizer->normalize($rows[0], $policy);
$winter = [...$item, 'moshtix:eventstartdatetime' => 'Thu, 10 Jun 2027 19:00', 'moshtix:eventfinishdatetime' => 'Thu, 10 Jun 2027 23:00'];
$rows = $parser->parse($mosh($winter), 'moshtix', 'https://venue.example.org/feed', $sydney);
$check(str_ends_with($rows[0]['start_date'], '+10:00'), 'Sydney winter dates use standard time rather than a hardcoded offset');
foreach ([['Sun, 04 Apr 2027 02:30', 'Sun, 04 Apr 2027 04:00'], ['Sun, 04 Oct 2026 02:30', 'Sun, 04 Oct 2026 04:00']] as [$start, $end]) {
    $ambiguous = [...$item, 'moshtix:eventstartdatetime' => $start, 'moshtix:eventfinishdatetime' => $end];
    $check($parser->parse($mosh($ambiguous), 'moshtix', 'https://venue.example.org/feed', $sydney) === [] && count($parser->reviewIssues()) === 1, 'ambiguous or nonexistent DST wall time is quarantined');
}
$limits = false;
try {
    $parser->parse(str_replace('END:VCALENDAR', str_repeat(substr($ical, strpos($ical, 'BEGIN:VEVENT'), strpos($ical, 'END:VCALENDAR') - strpos($ical, 'BEGIN:VEVENT')), 200).'END:VCALENDAR', $ical), 'ics', 'https://venue.example.org/calendar', $defaults);
} catch (RuntimeException) {
    $limits = true;
}
$check($limits, 'ICS source is capped at 200 announcements');
$check(count(Http::recorded()) === 0, 'parsing never fetches event, ticket or image URLs');
$configured = app(ConfiguredEventSources::class);
foreach (['ics', 'moshtix', 'eventon'] as $format) {
    config(['event_sources.sources.fixture' => [...$policy, 'url' => 'https://venue.example.org/calendar', 'format' => $format, 'default_timezone' => 'Europe/London', 'default_country_code' => 'GB']]);
    $check($configured->definition('fixture')['format'] === $format, 'new adapter format is accepted with vetted defaults');
}
config(['event_sources.sources.fixture.default_timezone' => 'UTC+3']);
try {
    $configured->definition('fixture');
    $check(false, 'unvetted timezone must be rejected');
} catch (InvalidArgumentException) {
    $check(true, 'unvetted timezone is rejected');
}

if (in_array('--captured', $argv, true) || in_array('--live', $argv, true)) {
    $base = $root.'/work/operations-agent/worldwide/';
    $configs = json_decode(file_get_contents($base.'candidate-configs.json'), true);
    $cases = [
        'vortex-london' => ['file' => 'www-vortexjazz-co-uk-3ac1a840.html', 'format' => 'ics', 'url' => 'https://www.vortexjazz.co.uk/events/?ical=1', 'city' => 'London', 'venue_name' => 'Vortex Jazz Club'],
        'oaf-sydney' => ['file' => 'www-moshtix-com-au-3a7b2b58.html', 'format' => 'moshtix', 'url' => 'https://www.moshtix.com.au/mosh2/rss/GenerateFeed.aspx?feedCode=638494711715045124', 'city' => 'Sydney'],
        'atrane-berlin' => ['file' => 'a-trane-de-399a6286.html', 'format' => 'eventon', 'url' => 'https://a-trane.de/programm/', 'city' => 'Berlin', 'exclude_patterns' => ['~HEUTE GESCHLOSSEN|TODAY CLOSED~iu']],
    ];
    if (in_array('--live', $argv, true)) {
        Http::swap(new Factory);
    }
    foreach ($cases as $key => $case) {
        $selection = array_values(array_filter($argv, fn ($argument) => str_starts_with($argument, '--only=')));
        if ($selection !== [] && substr($selection[0], 7) !== $key) {
            continue;
        }
        $definition = [...$configs[$key], 'format' => $case['format'], 'url' => $case['url']];
        $definition['ticket_hosts'] = array_values(array_unique([...$definition['ticket_hosts'], ...$definition['allowed_hosts']]));
        $body = in_array('--live', $argv, true) ? app(EventSourceFetcher::class)->fetch($definition) : file_get_contents($base.$case['file']);
        $defaults = ['timezone' => $definition['default_timezone'], 'country_code' => $definition['default_country_code'], ...array_intersect_key($case, array_flip(['city', 'venue_name', 'exclude_patterns']))];
        $rows = $parser->parse($body, $case['format'], $case['url'], $defaults);
        foreach ($rows as $row) {
            $normalizer->normalize($row, $definition);
        }
        $check(count($rows) > 0, 'real official feed has validated announcements: '.$key);
        echo $key.': '.count($rows).' normalized; '.count($parser->reviewIssues())." review issues.\n";
        file_put_contents($base.$key.'-adapter-validation.json', json_encode(['validated_at' => gmdate('c'), 'live_fetch' => in_array('--live', $argv, true), 'parsed' => count($rows), 'review_issues' => $parser->reviewIssues()], JSON_PRETTY_PRINT));
    }
}
echo "PASS {$checks} worldwide feed checks. No event imports, mail sends or application database writes.\n";
