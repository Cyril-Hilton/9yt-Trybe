<?php

use App\Services\EventSources\AegOfficialCalendar;
use App\Services\EventSources\AnnouncedEventNormalizer;
use App\Services\EventSources\ConfiguredEventSources;
use App\Services\EventSources\EventFeedParser;
use App\Services\EventSources\EventSourceFetcher;
use Illuminate\Contracts\Console\Kernel;

$root = getenv('TRYBE_APP_ROOT') ?: dirname(__DIR__, 2);
require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$checks = 0;
$assert = static function (bool $condition, string $message) use (&$checks): void {
    $checks++;
    if (! $condition) throw new RuntimeException($message);
};
$source = app(ConfiguredEventSources::class)->definition('fonda-theatre-los-angeles');
$start = now('America/Los_Angeles')->addMonth()->startOfDay()->setTime(20, 0);
$event = [
    'eventId' => '1700634', 'active' => true, 'publishStatus' => 1, 'private' => false,
    'title' => ['eventTitleText' => 'Reviewed Fonda Show'],
    'eventDateTimeISO' => $start->format('Y-m-d\TH:i:sP'),
    'eventDateTimeUTC' => $start->copy()->utc()->format('Y-m-d\TH:i:s'),
    'eventDateTimeZone' => 'America/Los_Angeles',
    'venue' => ['venueId' => '120969', 'title' => 'Fonda Theatre',
        'address_line' => '6126 Hollywood Boulevard, Los Angeles, CA 90028',
        'city' => 'Los Angeles', 'countryCode' => 'US', 'timezone' => 'America/Los_Angeles'],
    'ticketing' => ['eventUrl' => 'https://www.axs.com/events/1700634/reviewed-fonda-show-tickets'],
    'media' => ['18' => ['file_name' => 'https://images.discovery-prod.axs.com/2026/12/fonda-show_123.jpg']],
];
$feed = json_encode(['meta' => ['total' => 2], 'events' => [$event,
    [...$event, 'eventId' => '1700635', 'venue' => [...$event['venue'], 'venueId' => '999999']]]], JSON_THROW_ON_ERROR);
$defaults = ['aeg_calendar_url' => $source['url'], 'aeg_venue_id' => $source['aeg_venue_id'],
    'aeg_feed_address_line' => $source['aeg_feed_address_line'], 'timezone' => $source['default_timezone'],
    'country_code' => $source['default_country_code'], 'venue_name' => $source['default_venue_name'],
    'city' => $source['default_city']];
$parser = app(EventFeedParser::class);
$rows = $parser->parse($feed, 'aeg-official-calendar', $source['url'], $defaults);
$assert(count($rows) === 1 && count($parser->reviewIssues()) === 1,
    'A different venue ID was accepted or the Fonda event was lost.');
$assert(($rows[0]['start_date'] ?? null) === $event['eventDateTimeISO']
    && ($rows[0]['end_time_to_be_confirmed'] ?? null) === true,
    'The official local clock or unknown end time changed.');
$facts = app(AnnouncedEventNormalizer::class)->normalize($rows[0], $source);
$assert(($facts['city'] ?? null) === 'Los Angeles' && ($facts['country_code'] ?? null) === 'US'
    && ($facts['artwork_url'] ?? null) === $event['media']['18']['file_name']
    && ($facts['external_ticket_url'] ?? null) === $event['ticketing']['eventUrl'],
    'Venue, image or ticket facts failed normalization.');
$png = 'https://images.discovery-prod.axs.com/2026/12/fonda-show_123.png';
$pngRows = $parser->parse(json_encode(['meta' => ['total' => 1], 'events' => [[...$event,
    'media' => ['18' => ['file_name' => $png]]]]], JSON_THROW_ON_ERROR),
    'aeg-official-calendar', $source['url'], $defaults);
$assert(count($pngRows) === 1 && ($pngRows[0]['artwork_url'] ?? null) === $png,
    'An exact-host event-specific AXS PNG was rejected.');
$svgRows = $parser->parse(json_encode(['meta' => ['total' => 2], 'events' => [$event, [...$event,
    'eventId' => '1700636', 'media' => ['18' => ['file_name' => 'https://images.discovery-prod.axs.com/2026/12/fonda-show_123.svg']]]]], JSON_THROW_ON_ERROR),
    'aeg-official-calendar', $source['url'], $defaults);
$assert(count($svgRows) === 1 && count($parser->reviewIssues()) === 1,
    'An unsupported AXS image type was accepted.');
foreach ([
    ['eventDateTimeUTC' => '2027-01-01T00:00:00'],
    ['ticketing' => ['eventUrl' => 'https://www.axs.com/events/9999999/other-tickets']],
    ['media' => []],
    ['venue' => [...$event['venue'], 'address_line' => 'Other Street']],
    ['eventDateTimeZone' => 'America/New_York'],
] as $change) {
    $bad = $parser->parse(json_encode(['meta' => ['total' => 2], 'events' => [$event, [...$event, ...$change]]], JSON_THROW_ON_ERROR),
        'aeg-official-calendar', $source['url'], $defaults);
    $assert(count($bad) === 1 && count($parser->reviewIssues()) === 1,
        'A contradictory or incomplete AEG event was accepted.');
}
$fetcher = new class($feed) extends EventSourceFetcher {
    public array $urls = [];
    public function __construct(private string $feed, private string $tag = 'div') {}
    public function fetch(array $definition): string
    {
        $this->urls[] = $definition['url'];
        return count($this->urls) === 1
            ? '<'.$this->tag.' class="js-axs-events-section" data-file="https://aegwebprod.blob.core.windows.net/json/events/18/events.json"></'.$this->tag.'>'
            : $this->feed;
    }
};
$body = app(AegOfficialCalendar::class)->fetch($source, $fetcher);
$assert($body === $feed && $fetcher->urls === [$source['url'], $source['aeg_feed_url']],
    'An AEG file was fetched without a matching official-site link.');
$fetcherClass = get_class($fetcher);
$listFetcher = new $fetcherClass($feed, 'ul');
$assert(app(AegOfficialCalendar::class)->fetch($source, $listFetcher) === $feed
    && $listFetcher->urls === [$source['url'], $source['aeg_feed_url']],
    'An official AEG feed linked from an event-list element was missed.');
try {
    $parser->parse($feed, 'aeg-official-calendar', 'https://evil.example/calendar', $defaults);
    $assert(false, 'An off-origin AEG calendar was accepted.');
} catch (RuntimeException $exception) {
    $assert(str_contains($exception->getMessage(), 'reviewed calendar'),
        'The off-origin calendar failed for an unrelated reason.');
}
echo 'PASS '.$checks.' AEG official calendar checks'.PHP_EOL;
