<?php

use App\Services\EventSources\AnnouncedEventNormalizer;
use App\Services\EventSources\ConfiguredEventSources;
use App\Services\EventSources\CowPalaceCalendar;
use App\Services\EventSources\EventFeedParser;
use App\Services\EventSources\EventSourceFetcher;
use Illuminate\Contracts\Console\Kernel;

$root = getenv('TRYBE_APP_ROOT') ?: dirname(__DIR__, 2);
require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
set_exception_handler(static function (Throwable $error): void {
    fwrite(STDERR, 'FAIL '.get_class($error).': '.$error->getMessage()."\n");
    exit(1);
});
$assert = static function (bool $condition, string $message): void {
    if (! $condition) throw new RuntimeException($message);
};
$url = 'https://www.cowpalace.com/event/fixture-show/';
$image = 'https://www.cowpalace.com/wp-content/uploads/2026/11/fixture-show-1080x1080.jpg';
$date = (new DateTimeImmutable('now', new DateTimeZone('America/Los_Angeles')))->modify('+30 days')->setTime(19, 0);
$event = [
    '@type' => 'Event', 'name' => 'Fixture Show', 'url' => $url,
    'image' => $image, 'startDate' => $date->format(DATE_ATOM),
    'endDate' => $date->format(DATE_ATOM), 'eventStatus' => 'https://schema.org/EventScheduled',
];
$address = '<footer>2600 Geneva Ave, Daly City, CA 94014</footer>';
$script = static fn (array $data): string => '<script type="application/ld+json">'.json_encode($data, JSON_THROW_ON_ERROR).'</script>';
$index = '<html><head>'.$script([$event, [...$event, 'url' => 'https://elsewhere.example/event/bad/']]).'</head><body>'.$address.'</body></html>';
// The detail must independently repeat the exact event, artwork, venue category and visible date.
$detail = static function (array $event, string $image, string $address) use ($script, $date): string {
    return '<html><head>'.$script(['@graph' => [$event]]).'<meta property="og:image" content="'.$image.'"></head>'
        .'<body class="tribe_events_cat-venue-event"><abbr class="tribe-events-start-date" title="'.$date->format('Y-m-d').'"></abbr>'
        .$address.'</body></html>';
};
$good = $detail($event, $image, $address);
$adapter = app(CowPalaceCalendar::class);
$rows = $adapter->fromPages($index, [$url => $good]);
$assert(count($rows) === 1 && count($adapter->reviewIssues()) >= 1, 'Off-origin calendar item was accepted.');
$assert($rows[0]['source_url'] === $url && $rows[0]['artwork_url'] === $image
    && $rows[0]['start_date'] === $date->format(DATE_ATOM), 'Reviewed event facts changed.');
foreach ([
    $detail([...$event, 'name' => 'Different Show'], $image, $address),
    $detail($event, 'https://evil.example/other.jpg', $address),
    $detail($event, $image, '<footer>Another venue</footer>'),
    str_replace('tribe_events_cat-venue-event', 'offsite-event', $good),
] as $bad) {
    $assert($adapter->fromPages($index, [$url => $bad]) === [], 'A conflicting detail passed review.');
}
$source = app(ConfiguredEventSources::class)->definition('venue-q604015-28d75d9d');
$assert($source['enabled'] === true && $source['fetch_enabled'] === true && $source['auto_publish'] === true
    && ! empty($source['verified_at']), 'The reviewed source is not configured to refresh.');
$facts = app(AnnouncedEventNormalizer::class)->normalize($rows[0], $source);
$assert($facts['city'] === 'Daly City' && $facts['country_code'] === 'US'
    && $facts['artwork_url'] === $image && $facts['time_to_be_confirmed'] === false,
    'Publication normalization lost official venue facts.');
$fetcher = new class($index, $good, $url) extends EventSourceFetcher {
    public array $calls = [];
    public function __construct(private string $index, private string $good, private string $show) {}
    public function fetch(array $definition): string {
        $this->calls[] = $definition['url'];
        if ($definition['url'] === CowPalaceCalendar::URL) return $this->index;
        if ($definition['url'] === $this->show) return $this->good;
        throw new RuntimeException('A fake HTTP request left the reviewed venue.');
    }
};
$projection = $adapter->fetch([...$source, '_dry_run' => true], $fetcher);
$assert($fetcher->calls === [CowPalaceCalendar::URL, $url], 'Unexpected fetch calls.');
$defaults = ['timezone' => 'America/Los_Angeles', 'country_code' => 'US', 'city' => 'Daly City', 'venue_name' => 'Cow Palace'];
$parsed = app(EventFeedParser::class)->parse($projection, 'cow-palace-public', CowPalaceCalendar::URL, $defaults);
$assert(count($parsed) === 1 && $parsed[0]['source_url'] === $url, 'Standard parser lost the vetted event.');
$tampered = json_decode($projection, true, 16, JSON_THROW_ON_ERROR);
$tampered['events'][0]['artwork_url'] = 'https://evil.example/wrong.jpg';
try {
    app(EventFeedParser::class)->parse(json_encode($tampered, JSON_THROW_ON_ERROR), 'cow-palace-public', CowPalaceCalendar::URL, $defaults);
    throw new RuntimeException('Tampered artwork was accepted.');
} catch (RuntimeException $error) {
    $assert(str_contains($error->getMessage(), 'reviewed identity'), 'Tamper failed for the wrong reason.');
}
echo "PASS Cow Palace official calendar and detail guards\n";
