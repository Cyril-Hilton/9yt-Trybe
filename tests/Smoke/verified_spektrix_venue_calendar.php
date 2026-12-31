<?php

$root = getenv('TRYBE_APP_ROOT') ?: dirname(__DIR__, 2);
require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();

set_exception_handler(static function (Throwable $error): void {
    fwrite(STDERR, 'FAIL '.get_class($error).': '.$error->getMessage()."\n");
    exit(1);
});
use App\Services\EventSources\AnnouncedEventNormalizer;
use App\Services\EventSources\EventFeedParser;
use App\Services\EventSources\EventSourceFetcher;
use App\Services\EventSources\VerifiedSpektrixVenueCalendar;

$start = (new DateTimeImmutable('now', new DateTimeZone('Europe/London')))->modify('+30 days')->setTime(19, 30);
$eventId = '270801ACJKLTTJJPKHPSDRDSVDJDCKDQQ';
$instanceId = '454202ADRTGDGNBRDNBBCMSCPQDPQVBMV';
$image = 'https://system.spektrix.com/beaconartscentre/files/21e95be2-1f15-4267-8954-2c6b5aa26931.jpg';
$detail = 'https://www.beaconartscentre.co.uk/event/sample-show-270801/';
$index = '<html><body><spektrix-basket-summary client-name="beaconartscentre"></spektrix-basket-summary>'
    .'<div class="card"><h4 class="card-title">Sample Show</h4><a href="'.$detail.'">Book Now</a></div></body></html>';
$event = ['id' => $eventId, 'name' => 'Sample Show', 'imageUrl' => $image,
    'lastInstanceDateTime' => $start->format('Y-m-d\TH:i:s'),
    'htmlDescription' => str_repeat('Publisher description that must not be repeated. ', 3000)];
$instance = ['id' => $instanceId, 'event' => ['id' => $eventId],
    'planId' => '801ARDQDDMGGJKKRTNTJBMCCMMBCPQKCR',
    'start' => $start->format('Y-m-d\TH:i:s'),
    'startUtc' => $start->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s'),
    'cancelled' => false, 'isOnSale' => true];
$venue = ['id' => '201AGBHDRLQHNHPHKKMPKLGPMDRDTDMVL',
    'name' => 'Beacon Arts Centre', 'address' => 'Custom House Quay, Greenock, PA15 1HJ'];
$plan = ['venue' => ['id' => $venue['id']]];
$fetcher = new class($index, $event, $instance, $plan, $venue) extends EventSourceFetcher {
    public array $requests = [];
    public function __construct(private string $index, private array $event, private array $instance,
        private array $plan, private array $venue) {}
    public function fetch(array $definition): string
    {
        $url = $definition['url'] ?? '';
        $this->requests[] = $url;
        if (($definition['format'] ?? null) !== 'jsonld') {
            throw new RuntimeException('Reader used an unreviewed request format.');
        }
        if ($url === 'https://www.beaconartscentre.co.uk/whats-on/') return $this->index;
        if (str_contains($url, '/api/v3/events?')) return json_encode([$this->event], JSON_THROW_ON_ERROR);
        if (str_contains($url, '/api/v3/venues/')) return json_encode($this->venue, JSON_THROW_ON_ERROR);
        if (str_contains($url, '/api/v3/events/'.$this->event['id'].'/instances?')) return json_encode([$this->instance], JSON_THROW_ON_ERROR);
        if (str_contains($url, '/api/v3/plans/')) return json_encode($this->plan, JSON_THROW_ON_ERROR);
        throw new RuntimeException('Reader requested an unreviewed URL: '.$url);
    }
};
$definition = config('event_sources.sources.beacon-arts-centre-spektrix');
if (($definition['enabled'] ?? false) !== true || ($definition['auto_publish'] ?? false) !== true) {
    throw new RuntimeException('Verified Spektrix source was not enabled.');
}
$adapter = app(VerifiedSpektrixVenueCalendar::class);
$body = $adapter->fetch([...$definition, '_dry_run' => true], $fetcher);
if (strlen($body) > 10_000 || str_contains($body, 'htmlDescription')) {
    throw new RuntimeException('Spektrix response repeated unused publisher content.');
}
$defaults = [
    'timezone' => $definition['default_timezone'], 'country_code' => $definition['default_country_code'],
    'city' => $definition['default_city'], 'venue_name' => $definition['default_venue_name'],
    'spektrix_client' => $definition['spektrix_client'], 'spektrix_venue_id' => $definition['spektrix_venue_id'],
    'spektrix_venue_address' => $definition['spektrix_venue_address'],
];
$rows = $adapter->parse($body, $definition['url'], $defaults);
if (count($rows) !== 1 || $rows[0]['start_date'] !== $start->format(DATE_ATOM)
    || $rows[0]['source_url'] !== $detail || $rows[0]['artwork_url'] !== $image
    || count($fetcher->requests) !== 5) {
    throw new RuntimeException('Verified Spektrix fake HTTP path did not retain the exact venue event.');
}
$facts = app(AnnouncedEventNormalizer::class)->normalize($rows[0], $definition);
if ($facts['city'] !== 'Greenock' || $facts['artwork_url'] !== $image
    || $facts['external_ticket_url'] !== $detail || $facts['time_to_be_confirmed']) {
    throw new RuntimeException('Verified Spektrix event failed the shared publication guard.');
}
$soldOut = json_decode($body, true, 32, JSON_THROW_ON_ERROR);
$soldOut['records'][0]['instance']['isOnSale'] = false;
$soldOutRows = $adapter->parse(json_encode($soldOut, JSON_THROW_ON_ERROR), $definition['url'], $defaults);
if (count($soldOutRows) !== 1 || $soldOutRows[0]['source_url'] !== $detail
    || $soldOutRows[0]['external_ticket_url'] !== null) {
    throw new RuntimeException('A sold-out show was omitted or incorrectly marked as bookable.');
}
$parser = app(EventFeedParser::class);
if (count($parser->parse($body, 'verified-spektrix-venue', $definition['url'], $defaults)) !== 1) {
    throw new RuntimeException('Verified Spektrix event did not pass the source parser.');
}
$payload = json_decode($body, true, 32, JSON_THROW_ON_ERROR);
foreach ([
    ['event', 'imageUrl', ''],
    ['venue', 'address', 'Other Street'],
    ['instance', 'startUtc', '2030-01-01T00:00:00'],
    ['instance', 'cancelled', true],
    ['record', 'detail', 'https://unrelated.example/event/sample-show-270801/'],
] as [$section, $key, $value]) {
    $altered = $payload;
    if ($section === 'record') $altered['records'][0][$key] = $value;
    else $altered['records'][0][$section][$key] = $value;
    try {
        $adapter->parse(json_encode($altered, JSON_THROW_ON_ERROR), $definition['url'], $defaults);
        throw new RuntimeException('An ambiguous venue, artwork, time or link was accepted.');
    } catch (RuntimeException $exception) {
        if (! str_contains($exception->getMessage(), 'No complete upcoming venue-bound')) throw $exception;
    }
}
$citizens = config('event_sources.sources.citizens-theatre-spektrix');
if (($citizens['enabled'] ?? false) !== true || ($citizens['auto_publish'] ?? false) !== true) {
    throw new RuntimeException('The second verified Spektrix source was not enabled.');
}
$citizensPayload = $payload;
$citizensPayload['client'] = 'citizenstheatre';
$citizensPayload['site_client'] = 'citizenstheatre';
$citizensPayload['page'] = $citizens['url'];
$citizensPayload['venue_id'] = $citizens['spektrix_venue_id'];
$citizensPayload['records'][0]['event']['imageUrl'] =
    'https://system.spektrix.com/citizenstheatre/files/d3c487cb-3f53-4e09-9b94-fd719a333644.jpg';
$citizensPayload['records'][0]['plan']['venue']['id'] = $citizens['spektrix_venue_id'];
$citizensPayload['records'][0]['venue'] = ['id' => $citizens['spektrix_venue_id'],
    'name' => 'Citizens Theatre', 'address' => $citizens['spektrix_venue_address']];
$citizensPayload['records'][0]['detail'] = 'https://citz.co.uk/whats-on/sample-show/';
$citizensDefaults = ['timezone' => 'Europe/London', 'country_code' => 'GB',
    'city' => 'Glasgow', 'venue_name' => 'Citizens Theatre',
    'spektrix_client' => 'citizenstheatre', 'spektrix_venue_id' => $citizens['spektrix_venue_id'],
    'spektrix_venue_address' => $citizens['spektrix_venue_address']];
$citizensRows = $adapter->parse(json_encode($citizensPayload, JSON_THROW_ON_ERROR),
    $citizens['url'], $citizensDefaults);
if (count($citizensRows) !== 1 || $citizensRows[0]['city'] !== 'Glasgow'
    || $citizensRows[0]['source_url'] !== 'https://citz.co.uk/whats-on/sample-show/') {
    throw new RuntimeException('The Citizens Theatre venue proof was not retained.');
}
$batchTwo = $citizens['url'].'#spektrix-batch-2';
$citizensPayload['next_page'] = $batchTwo;
$adapter->parse(json_encode($citizensPayload, JSON_THROW_ON_ERROR), $citizens['url'], $citizensDefaults);
if ($adapter->nextPageUrls() !== [$batchTwo]) {
    throw new RuntimeException('The Spektrix continuation was lost.');
}
$badNext = $citizensPayload;
$badNext['next_page'] = $citizens['url'].'#spektrix-batch-3';
try {
    $adapter->parse(json_encode($badNext, JSON_THROW_ON_ERROR), $citizens['url'], $citizensDefaults);
    throw new RuntimeException('A skipped Spektrix batch was accepted.');
} catch (RuntimeException $exception) {
    if (! str_contains($exception->getMessage(), 'batch cursor')) throw $exception;
}
$events = []; $instances = []; $links = '';
for ($i = 1; $i <= 7; $i++) {
    $id = str_pad('E'.$i, 30, 'A');
    $events[] = ['id' => $id, 'name' => 'Show '.$i,
        'imageUrl' => $citizensPayload['records'][0]['event']['imageUrl'],
        'lastInstanceDateTime' => $start->format('Y-m-d\TH:i:s')];
    $instances[$id] = [[...$instance, 'id' => str_pad('I'.$i, 30, 'A'),
        'event' => ['id' => $id]]];
    $links .= '<a class="c-event-card__permalink" href="https://citz.co.uk/whats-on/show-'.$i.'/">Show '.$i.'</a>';
}
$index = '<div client-name="citizenstheatre">'.$links.'</div>';
$pageFetcher = new class($index, $events, $instances,
    ['venue' => ['id' => $citizens['spektrix_venue_id']]], $citizensPayload['records'][0]['venue']) extends EventSourceFetcher {
    public array $urls = [];
    public function __construct(private string $index, private array $events, private array $instances,
        private array $plan, private array $venue) {}
    public function fetch(array $definition): string
    {
        $url = $definition['url']; $this->urls[] = $url;
        if ($url === 'https://citz.co.uk/whats-on/') return $this->index;
        if (str_contains($url, '/api/v3/events?')) return json_encode($this->events, JSON_THROW_ON_ERROR);
        if (str_contains($url, '/api/v3/venues/')) return json_encode($this->venue, JSON_THROW_ON_ERROR);
        if (str_contains($url, '/api/v3/plans/')) return json_encode($this->plan, JSON_THROW_ON_ERROR);
        foreach ($this->instances as $id => $value) {
            if (str_contains($url, '/api/v3/events/'.$id.'/instances?')) return json_encode($value, JSON_THROW_ON_ERROR);
        }
        throw new RuntimeException('Unreviewed Spektrix test request.');
    }
};
$first = $adapter->fetch($citizens, $pageFetcher);
$firstRows = $adapter->parse($first, $citizens['url'], $citizensDefaults);
if (count($firstRows) !== 6 || $adapter->nextPageUrls() !== [$batchTwo]) {
    throw new RuntimeException('The first bounded Spektrix batch did not advance safely.');
}
$second = $adapter->fetch([...$citizens, 'url' => $batchTwo], $pageFetcher);
$secondRows = $adapter->parse($second, $batchTwo, $citizensDefaults);
if (count($secondRows) !== 1 || $adapter->nextPageUrls() !== []
    || in_array($secondRows[0]['id'], array_column($firstRows, 'id'), true)
    || in_array($batchTwo, $pageFetcher->urls, true)) {
    throw new RuntimeException('The saved Spektrix batch repeated records or requested a cursor as a public page.');
}
echo "PASS guarded Spektrix official programme and fake HTTP publication proof\n";
