<?php

use App\Services\EventSources\AnnouncedEventNormalizer;
use App\Services\EventSources\EventFeedParser;
use App\Services\EventSources\EventSourceFetcher;
use App\Services\EventSources\MelkwegAmsterdamCalendar;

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
    fwrite(STDERR, 'FAIL '.get_class($error).': '.$error->getMessage()."\n");
    exit(1);
});
config(['cache.default' => 'array', 'database.default' => 'sqlite',
    'database.connections.sqlite.database' => ':memory:']);
\Illuminate\Support\Facades\DB::purge('sqlite');

$fixtureNow = new DateTimeImmutable('now', new DateTimeZone('UTC'));
$fixtureStart = $fixtureNow->modify('+14 days')->setTime(22, 0);
$url = 'https://www.melkweg.nl/en/agenda/cheeky-monday-jessee-'.$fixtureStart->format('d-m-Y').'/';
$artwork = 'https://assets.melkweg.nl/eventpages/871fa526-c2d1-47b6-a37a-68126c619172/CLUB-BANNER.jpg';
$start = $fixtureStart->format('Y-m-d\TH:i:s.000000\Z');
$end = $fixtureStart->modify('+5 hours')->format('Y-m-d\TH:i:s.000000\Z');
$entry = ['type' => 'events', 'id' => '28838', 'attributes' => [
    'name' => 'Cheeky Monday: JESSEE!', 'url' => rtrim((string) parse_url($url, PHP_URL_PATH), '/'),
    'startDate' => $start, 'startTime' => $start, 'endDate' => $end,
    'profile' => 'Clubnacht', 'isPublished' => true, 'isCancelled' => false,
    'isMovedToNewDate' => false, 'isPrivateEvent' => false,
    'media' => ['featuredImage' => [['filename' => $artwork]]],
]];
$html = static fn (array $page, string $og = ''): string =>
    '<html><head><meta property="og:image" content="'.$og.'"></head><body>'
    .'<script id="__NEXT_DATA__" type="application/json">'
    .json_encode(['props' => ['pageProps' => ['pageData' => $page]]], JSON_THROW_ON_ERROR | JSON_HEX_TAG)
    .'</script></body></html>';
$index = static fn (array $events): string => $html(['type' => 'pages', 'attributes' => [
    'template' => 'agenda', 'url' => '/en/agenda', 'content' => [[
        'layout' => 'agenda', 'attributes' => ['initialEvents' => $events],
    ]],
]]);
$detail = static fn (array $metadata, ?string $image = null): string => $html([
    'type' => 'pages', 'attributes' => [
        'template' => 'event', 'url' => rtrim((string) parse_url($url, PHP_URL_PATH), '/'),
        'title' => 'Cheeky Monday: JESSEE!',
        'content' => [['layout' => 'event_info', 'attributes' => ['metadata' => $metadata]]],
    ],
], $image ?? $artwork);
$meta = ['name' => 'Cheeky Monday: JESSEE!', 'starttime' => $start, 'locations' => ['OZ']];
$definition = config('event_sources.sources.melkweg-amsterdam-official');
if (($definition['enabled'] ?? null) !== false || ($definition['fetch_enabled'] ?? null) !== false
    || ($definition['auto_publish'] ?? null) !== false || ! isset($definition['verified_at'])) {
    throw new RuntimeException('Unreviewed Melkweg source must remain disabled.');
}
if (app(\App\Services\EventSources\ConfiguredEventSources::class)->definition('melkweg-amsterdam-official')['format'] !== 'melkweg-amsterdam-public'
    || in_array('melkweg-amsterdam-official', app(\App\Services\EventSources\ConfiguredEventSources::class)->enabledKeys(), true)) {
    throw new RuntimeException('Unreviewed Melkweg source was enabled.');
}
$adapter = app(MelkwegAmsterdamCalendar::class);
$now = $fixtureNow;
$rows = $adapter->fromPages($index([$entry]), [$url => $detail($meta)], $now);
if (count($rows) !== 1 || $rows[0]['source_url'] !== $url
    || $rows[0]['start_date'] !== str_replace('.000000Z', 'Z', $start)
    || $rows[0]['end_date'] !== str_replace('.000000Z', 'Z', $end)
    || $rows[0]['venue_name'] !== 'Melkweg - OZ'
    || $rows[0]['venue_address'] !== 'Lijnbaansgracht 234a, 1017 PH Amsterdam'
    || $rows[0]['artwork_url'] !== $artwork) {
    throw new RuntimeException('Melkweg official timed club session or room did not join.');
}
$normalized = app(AnnouncedEventNormalizer::class)->normalize($rows[0], $definition);
if ($normalized['country_code'] !== 'NL' || $normalized['city'] !== 'Amsterdam'
    || $normalized['time_to_be_confirmed'] || $normalized['end_time_to_be_confirmed']) {
    throw new RuntimeException('Melkweg session failed shared normalization.');
}
$bad = $entry;
unset($bad['attributes']['endDate']);
try {
    $adapter->fromPages($index([$bad]), [$url => $detail($meta)], $now);
    throw new RuntimeException('Melkweg session without an official end time was accepted.');
} catch (RuntimeException $error) {
    if (! str_contains($error->getMessage(), 'No exact future')) throw $error;
}
$bad = $entry;
$bad['attributes']['isCancelled'] = true;
try {
    $adapter->fromPages($index([$bad]), [$url => $detail($meta)], $now);
    throw new RuntimeException('Cancelled Melkweg event was accepted.');
} catch (RuntimeException $error) {
    if (! str_contains($error->getMessage(), 'No exact future')) throw $error;
}
$badMeta = $meta;
$badMeta['locations'] = ['Other venue'];
if ($adapter->fromPages($index([$entry]), [$url => $detail($badMeta)], $now) !== []) {
    throw new RuntimeException('Off-site Melkweg event was assigned to Melkweg.');
}
$badMeta = $meta;
$badMeta['starttime'] = $fixtureStart->modify('-1 hour')->format('Y-m-d\TH:i:s.000000\Z');
if ($adapter->fromPages($index([$entry]), [$url => $detail($badMeta)], $now) !== []) {
    throw new RuntimeException('Mismatched index and detail times were accepted.');
}
if ($adapter->fromPages($index([$entry]), [$url => $detail($meta, 'https://other.example/poster.jpg')], $now) !== []) {
    throw new RuntimeException('Mismatched index and detail artwork was accepted.');
}
$ann = $meta;
$ann['locations'] = ['ANN / Annie'];
$annRows = $adapter->fromPages($index([$entry]), [$url => $detail($ann)], $now);
if (count($annRows) !== 1 || $annRows[0]['venue_address'] !== 'Lijnbaansgracht 238, 1017 PH Amsterdam') {
    throw new RuntimeException('Club Annie was assigned the main Melkweg address.');
}
$fetcher = new class($index([$entry]), $detail($meta), $url) extends EventSourceFetcher {
    public array $calls = [];
    public function __construct(private string $index, private string $detail, private string $detailUrl) {}
    public function fetch(array $definition): string
    {
        $this->calls[] = $definition['url'];
        if ($definition['url'] === MelkwegAmsterdamCalendar::URL) return $this->index;
        if ($definition['url'] === $this->detailUrl) return $this->detail;
        throw new RuntimeException('Unreviewed Melkweg URL requested.');
    }
};
$projection = $adapter->fetch([...$definition, '_dry_run' => true], $fetcher);
if ($fetcher->calls !== [MelkwegAmsterdamCalendar::URL, $url]) {
    throw new RuntimeException('Melkweg fetch exceeded its index and on-site detail.');
}
$parsed = app(EventFeedParser::class)->parse($projection, 'melkweg-amsterdam-public',
    MelkwegAmsterdamCalendar::URL, $definition);
if (count($parsed) !== 1 || $parsed[0]['id'] !== $rows[0]['id']) {
    throw new RuntimeException('Melkweg projection failed shared parsing.');
}
$emptyFetcher = new class extends EventSourceFetcher {
    public function __construct() {}
    public function fetch(array $definition): string { return ''; }
};
try {
    $adapter->fetch([...$definition, '_dry_run' => true], $emptyFetcher);
    throw new RuntimeException('An empty publisher response was accepted as a verified agenda.');
} catch (RuntimeException $error) {
    if (! str_contains($error->getMessage(), 'empty response')) throw $error;
}
$tampered = json_decode($projection, true, 32, JSON_THROW_ON_ERROR);
$tampered['events'][0]['venue_address'] = 'Outside Amsterdam';
try {
    app(EventFeedParser::class)->parse(json_encode($tampered, JSON_THROW_ON_ERROR),
        'melkweg-amsterdam-public', MelkwegAmsterdamCalendar::URL, $definition);
    throw new RuntimeException('Tampered Melkweg projection was accepted.');
} catch (RuntimeException $error) {
    if (! str_contains($error->getMessage(), 'corroborated on-site')) throw $error;
}
$tampered['events'][0]['venue_address'] = 'Lijnbaansgracht 238, 1017 PH Amsterdam';
try {
    app(EventFeedParser::class)->parse(json_encode($tampered, JSON_THROW_ON_ERROR),
        'melkweg-amsterdam-public', MelkwegAmsterdamCalendar::URL, $definition);
    throw new RuntimeException('Melkweg OZ was assigned Club Annie address.');
} catch (RuntimeException $error) {
    if (! str_contains($error->getMessage(), 'corroborated on-site')) throw $error;
}
echo "PASS Melkweg Amsterdam first-party timed event and bounded fake HTTP fetch\n";
