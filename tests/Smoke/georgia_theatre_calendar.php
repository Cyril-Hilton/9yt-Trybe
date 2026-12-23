<?php

use App\Services\EventSources\AnnouncedEventNormalizer;
use App\Services\EventSources\ConfiguredEventSources;
use App\Services\EventSources\EventFeedParser;
use App\Services\EventSources\EventSourceFetcher;
use App\Services\EventSources\GeorgiaTheatreCalendar;
use Illuminate\Contracts\Console\Kernel;

$root = getenv('TRYBE_APP_ROOT') ?: dirname(__DIR__, 2);
require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$checks = 0;
$assert = static function (bool $condition, string $message) use (&$checks): void {
    $checks++;
    if (! $condition) {
        throw new RuntimeException($message);
    }
};
$source = app(ConfiguredEventSources::class)->definition('georgia-theatre-athens');
$start = now('America/New_York')->addMonth()->startOfDay()->setTime(20, 0);
$event = [
    'eventId' => '1721122', 'active' => true, 'publishStatus' => 1, 'private' => false,
    'title' => ['eventTitleText' => 'Reviewed Show'],
    'eventDateTimeISO' => $start->format('Y-m-d\TH:i:sP'),
    'eventDateTimeUTC' => $start->copy()->utc()->format('Y-m-d\TH:i:s'),
    'eventDateTimeZone' => 'America/New_York',
    'venue' => ['venueId' => '125072', 'title' => 'Georgia Theatre',
        'address_line' => '215 North Lumpkin Street, Athens, GA 30601',
        'city' => 'Athens', 'countryCode' => 'US', 'timezone' => 'America/New_York'],
    'ticketing' => ['eventUrl' => 'https://www.axs.com/events/1721122/reviewed-show-tickets'],
    'media' => ['18' => ['file_name' => 'https://images.discovery-prod.axs.com/2026/11/reviewedimage_123.jpg']],
];
$feed = json_encode(['meta' => ['total' => 2], 'events' => [$event, [...$event, 'eventId' => '1721123',
    'venue' => [...$event['venue'], 'title' => 'Another Venue']]]], JSON_THROW_ON_ERROR);
$defaults = ['timezone' => 'America/New_York', 'country_code' => 'US', 'venue_name' => 'Georgia Theatre'];
$parser = app(EventFeedParser::class);
$rows = $parser->parse($feed, 'georgia-theatre-axs', GeorgiaTheatreCalendar::CALENDAR, $defaults);
$assert(count($rows) === 1 && count($parser->reviewIssues()) === 1,
    'A wrong-venue event was accepted or the reviewed event was lost.');
$assert(($rows[0]['start_date'] ?? null) === $event['eventDateTimeISO']
    && ($rows[0]['end_time_to_be_confirmed'] ?? null) === true,
    'The official local event clock or unknown end time changed.');
$facts = app(AnnouncedEventNormalizer::class)->normalize($rows[0], $source);
$assert(($facts['city'] ?? null) === 'Athens' && ($facts['country_code'] ?? null) === 'US'
    && ($facts['artwork_url'] ?? null) === $event['media']['18']['file_name']
    && ($facts['external_ticket_url'] ?? null) === $event['ticketing']['eventUrl'],
    'Venue, artwork or exact AXS ticket facts failed normalization.');
foreach ([
    ['eventDateTimeUTC' => '2027-01-01T00:00:00'],
    ['ticketing' => ['eventUrl' => 'https://www.axs.com/events/9999999/other-tickets']],
    ['media' => []],
    ['venue' => [...$event['venue'], 'address_line' => 'Other Street']],
] as $change) {
    $bad = $parser->parse(json_encode(['meta' => ['total' => 2], 'events' => [$event, [...$event, ...$change]]], JSON_THROW_ON_ERROR),
        'georgia-theatre-axs', GeorgiaTheatreCalendar::CALENDAR, $defaults);
    $assert(count($bad) === 1 && count($parser->reviewIssues()) === 1,
        'A contradictory or incomplete AXS event was accepted.');
}
$fetcher = new class($feed) extends EventSourceFetcher {
    public array $urls = [];
    public function __construct(private string $feed) {}
    public function fetch(array $definition): string
    {
        $this->urls[] = $definition['url'];
        return count($this->urls) === 1
            ? '<div class="c-axs-events__container js-axs-events-section" data-file="https://aegwebprod.blob.core.windows.net/json/events/210/events.json"></div>'
            : $this->feed;
    }
};
$body = app(GeorgiaTheatreCalendar::class)->fetch($source, $fetcher);
$assert($body === $feed && count($fetcher->urls) === 2
    && $fetcher->urls[0] === GeorgiaTheatreCalendar::CALENDAR,
    'The feed was fetched without checking its official calendar link.');
try {
    $parser->parse($feed, 'georgia-theatre-axs', 'https://evil.example/events', $defaults);
    $assert(false, 'An off-origin Georgia Theatre feed was accepted.');
} catch (RuntimeException $exception) {
    $assert(str_contains($exception->getMessage(), 'reviewed venue'),
        'The off-origin feed failed for an unrelated reason.');
}
echo 'PASS '.$checks.' Georgia Theatre calendar checks'.PHP_EOL;
