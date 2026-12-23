<?php

use App\Services\EventSources\AegOfficialCalendar;
use App\Services\EventSources\AegVenueDiscovery;
use App\Services\EventSources\AnnouncedEventNormalizer;
use App\Services\EventSources\DiscoveredSourceTrust;
use App\Services\EventSources\EventSourceFetcher;
use App\Services\EventSources\VerifiedVenueTimezone;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

$root = getenv('TRYBE_APP_ROOT') ?: dirname(__DIR__, 2);
require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:',
    'cache.default' => 'array', 'app.key' => 'unit-test-aeg-discovery-key']);
DB::purge('sqlite');
DB::setDefaultConnection('sqlite');
$checks = 0;
$assert = static function (bool $condition, string $message) use (&$checks): void {
    $checks++;
    if (! $condition) throw new RuntimeException($message);
};
$reject = static function (callable $action, string $message) use ($assert): void {
    try { $action(); $assert(false, $message); }
    catch (RuntimeException $exception) {
        if ($exception->getMessage() === $message) throw $exception;
        $assert(true, $message);
    }
};
$calendarUrl = 'https://novo.example.com/';
$feedUrl = 'https://aegwebprod.blob.core.windows.net/json/events/17/events.json';
$page = '<html><title>The Novo</title><ul class="js-axs-events-section" data-file="'.$feedUrl.'"></ul></html>';
$venue = ['id' => 'Q777', 'name' => 'The Novo', 'aliases' => [], 'website' => $calendarUrl,
    'country_code' => 'US', 'country_name' => 'United States', 'latitude' => 34.04467,
    'longitude' => -118.26536];
$identity = ['names' => ['thenovo'], 'name' => 'The Novo', 'country_code' => 'US',
    'country_names' => ['us', 'unitedstates'], 'city' => 'Los Angeles',
    'latitude' => $venue['latitude'], 'longitude' => $venue['longitude'],
    'document_url' => 'https://novo.example.com/faq/',
    'verified_address' => ['street' => 'West Olympic Boulevard', 'housenumber' => '800',
        'postcode' => '90015', 'state_code' => 'CA']];
$start = now('America/Los_Angeles')->addMonths(2)->startOfDay()->setTime(20, 0);
$makeEvent = static function (string $id, string $title, string $extension) use ($start): array {
    return ['eventId' => $id, 'active' => true, 'publishStatus' => 1, 'private' => false,
        'title' => ['eventTitleText' => $title],
        'eventDateTimeISO' => $start->format('Y-m-d\TH:i:sP'),
        'eventDateTimeUTC' => $start->copy()->utc()->format('Y-m-d\TH:i:s'),
        'eventDateTimeZone' => 'America/Los_Angeles',
        'venue' => ['venueId' => '101912', 'title' => 'The Novo',
            'address_line' => '800 W Olympic Blvd, Los Angeles, CA 90015',
            'city' => 'Los Angeles', 'countryCode' => 'US', 'timezone' => 'America/Los_Angeles'],
        'ticketing' => ['eventUrl' => 'https://www.axs.com/events/'.$id.'/reviewed-show-tickets'],
        'media' => ['18' => ['file_name' => 'https://images.discovery-prod.axs.com/2026/12/show_'.$id.'.'.$extension]],
    ];
};
$feed = json_encode(['meta' => ['total' => 2], 'events' => [
    $makeEvent('1700634', 'First Live Show', 'png'),
    $makeEvent('1700635', 'Second Live Show', 'jpg'),
]], JSON_THROW_ON_ERROR);
$fetcher = new class($feed) extends EventSourceFetcher {
    public array $requests = [];
    public function __construct(private string $feed) {}
    public function fetch(array $definition): string
    {
        $this->requests[] = $definition;
        return $this->feed;
    }
};
$timezone = new class extends VerifiedVenueTimezone {
    public string $zone = 'America/Los_Angeles';
    public function resolve(float $lat, float $lon, float $deadline): array
    {
        return ['name' => $this->zone, 'provider' => 'fake-independent-test'];
    }
};
$discovery = new AegVenueDiscovery($fetcher, new AegOfficialCalendar, $timezone,
    app(AnnouncedEventNormalizer::class));
$proof = $discovery->verify($venue, $identity, $calendarUrl, $page, $feedUrl, microtime(true) + 20);
$assert(count($proof['rows']) === 2 && $proof['definition']['format'] === 'aeg-official-calendar'
    && $proof['definition']['aeg_venue_id'] === '101912'
    && $proof['definition']['aeg_feed_address_line'] === '800 W Olympic Blvd, Los Angeles, CA 90015',
    'The independently verified linked AEG venue was not admitted.');
$assert(count($fetcher->requests) === 1 && $fetcher->requests[0]['url'] === $feedUrl
    && $fetcher->requests[0]['allowed_hosts'] === ['aegwebprod.blob.core.windows.net'],
    'AEG discovery fetched outside the exact feed host.');
$reject(fn () => $discovery->verify($venue, $identity, $calendarUrl, '<html>unlinked</html>', $feedUrl,
    microtime(true) + 20), 'An unlinked AEG file was accepted.');
$reject(fn () => $discovery->verify($venue, [...$identity, 'verified_address' => [
    ...$identity['verified_address'], 'housenumber' => '802']], $calendarUrl, $page, $feedUrl,
    microtime(true) + 20), 'A different map address was accepted.');
$reject(fn () => $discovery->verify($venue, [...$identity, 'verified_address' => [
    ...$identity['verified_address'], 'postcode' => '90016']], $calendarUrl, $page, $feedUrl,
    microtime(true) + 20), 'A different map postcode was accepted.');
$timezone->zone = 'America/New_York';
$reject(fn () => $discovery->verify($venue, $identity, $calendarUrl, $page, $feedUrl,
    microtime(true) + 20), 'An independent timezone conflict was accepted.');
$timezone->zone = 'America/Los_Angeles';
$single = new (get_class($fetcher))(json_encode(['meta' => ['total' => 1],
    'events' => [$makeEvent('1700634', 'Only Show', 'png')]], JSON_THROW_ON_ERROR));
$singleDiscovery = new AegVenueDiscovery($single, new AegOfficialCalendar, $timezone,
    app(AnnouncedEventNormalizer::class));
$reject(fn () => $singleDiscovery->verify($venue, $identity, $calendarUrl, $page, $feedUrl,
    microtime(true) + 20), 'A one-event page was counted as a repeatable calendar.');

Schema::create('event_sources', function (Blueprint $table): void {
    $table->id(); $table->string('key'); $table->boolean('enabled');
    $table->boolean('auto_publish'); $table->boolean('is_official');
    $table->timestamp('verified_at'); $table->string('discovery_status');
    $table->json('discovery_definition'); $table->json('verification_evidence');
    $table->string('discovery_signature');
});
$trust = app(DiscoveredSourceTrust::class);
DB::table('event_sources')->insert(['key' => 'venue-q777-aeg', 'enabled' => true,
    'auto_publish' => true, 'is_official' => true, 'verified_at' => now(),
    'discovery_status' => 'verified',
    'discovery_definition' => json_encode($proof['definition'], JSON_THROW_ON_ERROR),
    'verification_evidence' => json_encode($proof['evidence'], JSON_THROW_ON_ERROR),
    'discovery_signature' => $trust->signature($proof['definition'], $proof['evidence'])]);
$assert(isset($trust->definitions()['venue-q777-aeg']),
    'A signed, independently verified AEG source could not be refreshed later.');
DB::table('event_sources')->update(['discovery_definition' => json_encode([
    ...$proof['definition'], 'aeg_venue_id' => '999999'], JSON_THROW_ON_ERROR)]);
$assert(! isset($trust->definitions()['venue-q777-aeg']),
    'A tampered AEG venue ID retained signed source authority.');
echo 'PASS '.$checks.' AEG venue discovery checks'.PHP_EOL;
