<?php

use App\Services\EventSources\AnnouncedEventNormalizer;
use App\Services\EventSources\ConfiguredEventSources;
use App\Services\EventSources\EventFeedParser;
use App\Services\EventSources\EventSourceFetcher;
use App\Services\EventSources\HausBedaCalendar;

$root = getenv('TRYBE_APP_ROOT') ?: dirname(__DIR__, 2);
require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
set_exception_handler(static function (Throwable $error): void {
    fwrite(STDERR, 'FAIL '.get_class($error).': '.$error->getMessage()."\n");
    exit(1);
});
config(['cache.default' => 'array', 'database.default' => 'sqlite',
    'database.connections.sqlite.database' => ':memory:']);
Illuminate\Support\Facades\DB::purge('sqlite');

$url = HausBedaCalendar::URL;
$poster = 'https://www.haus-beda.de/wp-content/uploads/2026/12/Opus13.jpg';
$poster2 = 'https://www.haus-beda.de/wp-content/uploads/2026/12/Schulz.jpg';
$ics1 = 'https://www.haus-beda.de/wp-content/uploads/ical_files/ical_file_'.str_repeat('a', 32).'.ics';
$ics2 = 'https://www.haus-beda.de/wp-content/uploads/ical_files/ical_file_'.str_repeat('b', 32).'.ics';
$icsBad = 'https://www.haus-beda.de/wp-content/uploads/ical_files/ical_file_'.str_repeat('c', 32).'.ics';
$card = static fn (string $date, string $title, string $ical, string $image): string =>
    '<div class="event-block jsFilterBlock active"><div class="event-block__info">'
    .'<div class="event-block__date">'.$date.'</div><div class="event-block__position">Festsaal</div>'
    .'<div class="event-block__ical"><a href="'.$ical.'">Calendar</a></div></div>'
    .'<div class="event-block__image"><img src="'.$image.'"></div>'
    .'<div class="event-block__title"><a>'.$title.'</a></div></div>';
$index = '<html><head><link rel="canonical" href="'.$url.'"></head><body>'
    .$card('Fr., 22. 1. 2027<span>19:00 Uhr</span>', 'Klassikkonzert mit OPUS 13', $ics1, $poster)
    .$card('Do., 25. 2. 2027<span>19:00 Uhr</span>', 'Stephan Falk &amp; Schwester Ursula Hertewich', $ics2, $poster2)
    .$card('So., 24. 1. 2027<span>16:00 Uhr</span>', 'Puppentheater', $icsBad, $poster2)
    .$card('5. Januar — 17. Januar 2027', 'Exhibition', $icsBad, $poster2)
    .'</body></html>';
$ical = static fn (string $uid, string $title, string $start, string $end): string =>
    "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nBEGIN:VEVENT\r\nUID:{$uid}\r\nSUMMARY:{$title}\r\n"
    ."DTSTART:{$start}\r\nDTEND:{$end}\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n";
$details = [
    $ics1 => $ical(str_repeat('1', 32), 'Klassikkonzert mit OPUS 13', '20270122T190000', '20270122T220000'),
    $ics2 => $ical(str_repeat('2', 32), 'Stephan Falk &amp\\; Schwester Ursula Hertewich', '20270225T190000', '20270225T210000'),
    $icsBad => $ical(str_repeat('3', 32), 'Puppentheater', '20270124T160000', '20270115T180000'),
];
$definition = config('event_sources.sources.venue-q110249102-c144d2a9');
if (($definition['format'] ?? null) !== 'haus-beda-public'
    || app(ConfiguredEventSources::class)->definition('venue-q110249102-c144d2a9')['format'] !== 'haus-beda-public'
    || ! in_array('venue-q110249102-c144d2a9', app(ConfiguredEventSources::class)->enabledKeys(), true)) {
    throw new RuntimeException('The vetted Haus Beda calendar did not replace the expired one-event file.');
}
$adapter = app(HausBedaCalendar::class);
$now = new DateTimeImmutable('2027-01-01T00:00:00Z');
$rows = $adapter->fromPages($index, $details, $now);
if (count($rows) !== 2 || $rows[0]['artwork_url'] !== $poster
    || $rows[0]['start_date'] !== '2027-01-22T18:00:00Z'
    || $rows[1]['start_date'] !== '2027-02-25T18:00:00Z'
    || $rows[1]['artwork_url'] !== $poster2 || $adapter->reviewIssues() === []) {
    throw new RuntimeException('The exact official cards and per-event calendar files did not produce only timed, illustrated shows: '.json_encode([
        'rows' => $rows, 'issues' => $adapter->reviewIssues(),
    ], JSON_THROW_ON_ERROR));
}
$normalized = app(AnnouncedEventNormalizer::class)->normalize($rows[0], $definition);
if ($normalized['country_code'] !== 'DE' || $normalized['city'] !== 'Bitburg'
    || $normalized['venue_latitude'] !== 49.97125 || $normalized['venue_longitude'] !== 6.52065
    || $normalized['artwork_url'] !== $poster || $normalized['external_ticket_url'] !== null) {
    throw new RuntimeException('A matched Haus Beda show lost its attested venue or artwork facts.');
}
$mismatch = $details;
$mismatch[$ics1] = $ical(str_repeat('1', 32), 'Different concert', '20270122T190000', '20270122T220000');
if (count($adapter->fromPages($index, $mismatch, $now)) !== 1) {
    throw new RuntimeException('A mismatched calendar title was published.');
}
$mismatch[$ics1] = $ical(str_repeat('1', 32), 'Klassikkonzert mit OPUS 13', '20270122T210000', '20270122T230000');
if (count($adapter->fromPages($index, $mismatch, $now)) !== 1) {
    throw new RuntimeException('A mismatched calendar clock was published.');
}
$offsite = str_replace($ics1, 'https://outside.example.com/event.ics', $index);
if (count($adapter->fromPages($offsite, $details, $now)) !== 1) {
    throw new RuntimeException('An off-site calendar link was accepted.');
}
$fetcher = new class($index, $details) extends EventSourceFetcher {
    public array $calls = [];
    public function __construct(private string $index, private array $details) {}
    public function fetch(array $definition): string
    {
        $url = $definition['url'];
        $this->calls[] = $url;
        if ($url === HausBedaCalendar::URL) return $this->index;
        if (isset($this->details[$url])) return $this->details[$url];
        throw new RuntimeException('Unreviewed Haus Beda URL requested.');
    }
};
$projection = $adapter->fetch([...$definition, '_dry_run' => true], $fetcher);
if ($fetcher->calls !== [$url, $ics1, $ics2, $icsBad]) {
    throw new RuntimeException('Haus Beda fetch exceeded its bounded same-host calendar links.');
}
$parserDefaults = ['timezone' => 'Europe/Berlin', 'country_code' => 'DE', 'city' => 'Bitburg',
    'venue_name' => 'Haus Beda', 'allowed_hosts' => ['www.haus-beda.de'],
    'artwork_hosts' => ['www.haus-beda.de'], 'ticket_hosts' => []];
$parsed = app(EventFeedParser::class)->parse($projection, 'haus-beda-public', $url, $parserDefaults);
if (count($parsed) !== 2 || $parsed[0]['id'] !== $rows[0]['id']) {
    throw new RuntimeException('Haus Beda projection failed shared parsing.');
}
$tampered = json_decode($projection, true, 32, JSON_THROW_ON_ERROR);
$tampered['events'][0]['artwork_url'] = 'https://outside.example.com/poster.jpg';
try {
    $adapter->parse(json_encode($tampered, JSON_THROW_ON_ERROR), $url, $parserDefaults);
    throw new RuntimeException('Tampered off-host artwork was accepted.');
} catch (RuntimeException $error) {
    if (! str_contains($error->getMessage(), 'projection lost')) throw $error;
}
echo "PASS Haus Beda official calendar checks; fake HTTP, no event writes.\n";
