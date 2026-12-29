<?php

use App\Services\EventSources\AnnouncedEventNormalizer;
use App\Services\EventSources\EventFeedParser;
use App\Services\EventSources\EventSourceFetcher;
use App\Services\EventSources\RockhalLuxembourgCalendar;

$root = getenv('TRYBE_APP_ROOT') ?: dirname(__DIR__, 2);
require $root.'/vendor/autoload.php';
spl_autoload_register(static function (string $class) use ($root): void {
    if (str_starts_with($class, 'App\\')) {
        $file = $root.'/app/'.str_replace('\\', '/', substr($class, 4)).'.php';
        if (is_file($file)) require $file;
    }
}, true, true);
$app = require $root.'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
set_exception_handler(static function (Throwable $error): void {
    fwrite(STDERR, 'FAIL '.get_class($error).': '.$error->getMessage()."\n"); exit(1);
});
config(['cache.default' => 'array', 'database.default' => 'sqlite',
    'database.connections.sqlite.database' => ':memory:']);
\Illuminate\Support\Facades\DB::purge('sqlite');

$url = 'https://rockhal.lu/shows/fixture-show/';
$image = 'https://apps.ticketmatic.com/obj/filestore/prod/10491/events/11848/image.6abd174a35339.jpg';
$ticket = 'https://apps.ticketmatic.com/widgets/rockhal/addtickets?event=11848&skinid=10000';
$index = '<html><title>Agenda - Rockhal</title><a href="'.$url.'" class="agenda-item__link">Show</a></html>';
$event = ['@context' => 'https://schema.org', '@type' => 'Event', 'name' => 'Fixture Show',
    'startDate' => '2027-02-13T20:30:00', 'endDate' => ' 2027-02-13T23:00:00',
    'eventStatus' => 'https://schema.org/EventScheduled',
    'eventAttendanceMode' => 'https://schema.org/OfflineEventAttendanceMode',
    'location' => ['@type' => 'Place', 'name' => 'Rockhal',
        'address' => ['@type' => 'PostalAddress', 'streetAddress' => "5, avenue du Rock'n'Roll",
            'postalCode' => '4361', 'addressLocality' => 'Esch-sur-Alzette']],
    'image' => [$image], 'offers' => ['@type' => 'Offer', 'url' => $ticket],
    'organizer' => ['@type' => 'Organization', 'name' => 'Rockhal']];
$detail = static fn (array $data, string $room = 'Rockhal Club'): string =>
    '<html><head><link rel="canonical" href="'.$url.'"></head><body>'
    .'<script type="application/ld+json">'.json_encode($data, JSON_THROW_ON_ERROR).'</script>'
    .'<div><span>Venue:</span> '.$room.'<br></div></body></html>';

$definition = config('event_sources.sources.rockhal-luxembourg-official');
if (($definition['enabled'] ?? null) !== true || ($definition['fetch_enabled'] ?? null) !== true
    || ($definition['auto_publish'] ?? null) !== true || ($definition['verified_at'] ?? null) !== '2026-12-29') {
    throw new RuntimeException('Rockhal verified source is not enabled.');
}
if (! in_array('rockhal-luxembourg-official', app(\App\Services\EventSources\ConfiguredEventSources::class)->enabledKeys(), true)) {
    throw new RuntimeException('Verified Rockhal source is absent from the refresh rotation.');
}
$adapter = app(RockhalLuxembourgCalendar::class);
$now = new DateTimeImmutable('2026-12-25T00:00:00Z');
$rows = $adapter->fromPages($index, [$url => $detail($event)], $now);
if (count($rows) !== 1 || $rows[0]['source_url'] !== $url
    || $rows[0]['start_date'] !== '2027-02-13T19:30:00Z'
    || $rows[0]['end_date'] !== '2027-02-13T22:00:00Z'
    || $rows[0]['artwork_url'] !== $image || $rows[0]['venue_name'] !== 'Rockhal Club') {
    throw new RuntimeException('Rockhal official event detail did not join.');
}
$boxRows = $adapter->fromPages($index, [$url => $detail($event, 'Rockhal Box')], $now);
if (count($boxRows) !== 1 || $boxRows[0]['venue_name'] !== 'Rockhal Box') {
    throw new RuntimeException('Official on-site Rockhal Box room was excluded.');
}
$normalized = app(AnnouncedEventNormalizer::class)->normalize($rows[0], $definition);
if ($normalized['country_code'] !== 'LU' || $normalized['time_to_be_confirmed']
    || $normalized['end_time_to_be_confirmed']) {
    throw new RuntimeException('Rockhal session failed shared normalization.');
}
$bad = $event; $bad['offers']['url'] = str_replace('event=11848', 'event=99999', $ticket);
if ($adapter->fromPages($index, [$url => $detail($bad)], $now) !== []) {
    throw new RuntimeException('Ticket/artwork event ID mismatch was accepted.');
}
if ($adapter->fromPages($index, [$url => $detail($event, 'Philharmonie')], $now) !== []) {
    throw new RuntimeException('Off-site show was accepted.');
}
$bad = $event; $bad['endDate'] = ' 2027-02-13T20:30:00';
if ($adapter->fromPages($index, [$url => $detail($bad)], $now) !== []) {
    throw new RuntimeException('Untimed show was accepted.');
}
$fetcher = new class($index, $detail($event), $url) extends EventSourceFetcher {
    public array $calls = [];
    public function __construct(private string $index, private string $detail, private string $detailUrl) {}
    public function fetch(array $definition): string
    {
        $this->calls[] = $definition['url'];
        if ($definition['url'] === RockhalLuxembourgCalendar::URL) return $this->index;
        if ($definition['url'] === $this->detailUrl) return $this->detail;
        throw new RuntimeException('Unreviewed Rockhal URL requested.');
    }
};
$projection = $adapter->fetch([...$definition, '_dry_run' => true], $fetcher);
if ($fetcher->calls !== [RockhalLuxembourgCalendar::URL, $url]) {
    throw new RuntimeException('Rockhal fetch exceeded its reviewed pages.');
}
$defaults = ['timezone' => 'Europe/Luxembourg', 'country_code' => 'LU', 'city' => 'Esch-sur-Alzette',
    'allowed_hosts' => ['rockhal.lu'], 'artwork_hosts' => ['apps.ticketmatic.com'], 'ticket_hosts' => []];
$parsed = app(EventFeedParser::class)->parse($projection, 'rockhal-luxembourg-public', RockhalLuxembourgCalendar::URL, $defaults);
if (count($parsed) !== 1 || $parsed[0]['id'] !== $rows[0]['id']) {
    throw new RuntimeException('Rockhal projection failed shared parser.');
}
echo "PASS Rockhal exact official venue, schedule, flyer and bounded fake HTTP fetch\n";
