<?php

use App\Services\EventSources\AnnouncedEventNormalizer;
use App\Services\EventSources\EsplanadeHuayiCalendar;
use App\Services\EventSources\EventFeedParser;
use App\Services\EventSources\EventSourceFetcher;

$root = getenv('TRYBE_APP_ROOT') ?: dirname(__DIR__, 2);
require $root.'/vendor/autoload.php';
// The local smoke may borrow another checkout's vendor directory. Resolve App from this worktree.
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

$url = EsplanadeHuayiCalendar::URL.'/fixture-show';
$image = 'https://edge.sitecorecloud.io/theesplanad5789-esplanade9e9b-prod2dbd-27bc/media/project/esplanade/images/whats-on/festival-and-series/2027/huayi/events/fixture-show-01.jpg';
$start = '2027-02-19T11:30:00Z';
$end = '2027-02-19T13:00:00Z';
$tag = 'f17d804a-92a7-e711-8104-c4346bacae18';
$path = '/en/whats-on/festivals-and-series/huayi-chinese-festival-of-arts/2027/fixture-show';
$wrap = static fn (array $data): string => '<html><script id="__NEXT_DATA__" type="application/json">'
    .json_encode($data, JSON_THROW_ON_ERROR | JSON_HEX_TAG).'</script></html>';
$indexData = ['query' => ['path' => ['_site_espweb', 'whats-on', 'festivals-and-series',
    'huayi-chinese-festival-of-arts', '2027']], 'props' => ['pageProps' => [
    'page' => ['layout' => ['sitecore' => ['route' => ['name' => '2027',
        'fields' => ['Page Title' => ['value' => 'Huayi – Chinese Festival of Arts 2027']]]]]],
    'componentProps' => ['festival' => ['eventsData' => ['page' => 1, 'totalPages' => 2, 'total' => 1,
        'events' => [['url' => $path, 'title' => 'Fixture Show', 'image' => $image,
            'startDate' => $start, 'venueTagKeys' => [$tag]]]]]],
]]];
$detailData = ['query' => ['path' => ['_site_espweb', 'whats-on', 'festivals-and-series',
    'huayi-chinese-festival-of-arts', '2027', 'fixture-show']],
    'props' => ['pageProps' => [
        'page' => ['layout' => ['sitecore' => ['route' => ['name' => 'Fixture Show',
            'published' => '2026-12-16T09:16:08Z', 'fields' => [
                'Page Title' => ['value' => 'Fixture Show'],
                'Festival And Series Name' => ['value' => 'Huayi - Chinese Festival of Arts'],
                'Page Thumbnail Image' => ['value' => ['src' => $image.'?h=1080&w=1920']],
                'Default Venue Name Display Tag' => [['fields' => [
                    'Default Venue Name Tag Key' => ['value' => $tag],
                    'Default Venue Name Title' => ['value' => 'Esplanade Concert Hall'],
                ]]],
            ]]]]],
        'componentProps' => ['show' => ['fields' => ['content' => [
            'EventTitle' => 'Fixture Show', 'DateScheduleByDays' => [
                '2027-02-19' => [['startDate' => $start, 'startDateTime' => $start,
                    'endDateTime' => $end, 'time' => '7:30 PM', 'venue' => 'Esplanade Concert Hall',
                    'isAllDayWithTime' => false, 'isAllDayNoTime' => false]],
            ],
        ]]]],
    ]]];
$index = $wrap($indexData);
$detail = $wrap($detailData);
$definition = config('event_sources.sources.esplanade-huayi-2027-official');
if (($definition['enabled'] ?? null) !== false || ($definition['fetch_enabled'] ?? null) !== false
    || ($definition['auto_publish'] ?? null) !== false || isset($definition['verified_at'])) {
    throw new RuntimeException('The candidate Esplanade source must remain disabled and unverified.');
}
if (app(\App\Services\EventSources\ConfiguredEventSources::class)->definition('esplanade-huayi-2027-official')['format'] !== 'esplanade-huayi-public'
    || in_array('esplanade-huayi-2027-official', app(\App\Services\EventSources\ConfiguredEventSources::class)->enabledKeys(), true)) {
    throw new RuntimeException('The candidate source is not registered safely.');
}
$adapter = app(EsplanadeHuayiCalendar::class);
$now = new DateTimeImmutable('2026-12-25T00:00:00Z');
$rows = $adapter->fromPages($index, [$url => $detail], $now);
if (count($rows) !== 1 || $rows[0]['source_url'] !== $url || $rows[0]['artwork_url'] !== $image
    || $rows[0]['start_date'] !== $start || $rows[0]['end_date'] !== $end
    || $rows[0]['venue_name'] !== 'Esplanade Concert Hall') {
    throw new RuntimeException('The official index and timed detail did not join.');
}
$normalized = app(AnnouncedEventNormalizer::class)->normalize($rows[0], $definition);
if ($normalized['venue_address'] !== EsplanadeHuayiCalendar::ADDRESS || $normalized['country_code'] !== 'SG'
    || $normalized['time_to_be_confirmed'] || $normalized['end_time_to_be_confirmed']) {
    throw new RuntimeException('A complete Huayi session failed shared normalization.');
}
$bad = $detailData;
$bad['props']['pageProps']['componentProps']['show']['fields']['content']['DateScheduleByDays']['2027-02-19'][0]['time'] = '8:30 PM';
if ($adapter->fromPages($index, [$url => $wrap($bad)], $now) !== [] || $adapter->reviewIssues() === []) {
    throw new RuntimeException('A conflicting visible clock was accepted.');
}
$bad = $detailData;
$bad['props']['pageProps']['page']['layout']['sitecore']['route']['fields']['Page Thumbnail Image']['value']['src'] = 'https://outside.example/poster.jpg';
if ($adapter->fromPages($index, [$url => $wrap($bad)], $now) !== []) {
    throw new RuntimeException('A conflicting or off-host image was accepted.');
}
$bad = $detailData;
$bad['props']['pageProps']['componentProps']['show']['fields']['content']['DateScheduleByDays']['2027-02-19'][0]['venue'] = 'Another venue';
if ($adapter->fromPages($index, [$url => $wrap($bad)], $now) !== []) {
    throw new RuntimeException('An offsite session was accepted.');
}
$fetcher = new class($index, $detail, $url) extends EventSourceFetcher {
    public array $calls = [];
    public function __construct(private string $index, private string $detail, private string $detailUrl) {}
    public function fetch(array $definition): string
    {
        $url = $definition['url'];
        $this->calls[] = $url;
        if ($url === EsplanadeHuayiCalendar::URL) return $this->index;
        if ($url === $this->detailUrl) return $this->detail;
        throw new RuntimeException('Unexpected official page request.');
    }
};
$projection = $adapter->fetch([...$definition, '_dry_run' => true], $fetcher);
if ($fetcher->calls !== [EsplanadeHuayiCalendar::URL, $url]) {
    throw new RuntimeException('Huayi fetch exceeded its bounded first-party page set.');
}
$wideIndex = $indexData;
for ($i = 1; $i <= 5; $i++) {
    $card = $wideIndex['props']['pageProps']['componentProps']['festival']['eventsData']['events'][0];
    $card['url'] .= '-'.$i;
    $wideIndex['props']['pageProps']['componentProps']['festival']['eventsData']['events'][] = $card;
}
$wideIndex['props']['pageProps']['componentProps']['festival']['eventsData']['total'] = 6;
$bounded = new class($wrap($wideIndex), $detail) extends EventSourceFetcher {
    public array $calls = [];
    public function __construct(private string $index, private string $detail) {}
    public function fetch(array $definition): string
    {
        $this->calls[] = $definition['url'];
        if ($definition['url'] === EsplanadeHuayiCalendar::URL) return $this->index;
        if (str_starts_with($definition['url'], EsplanadeHuayiCalendar::URL.'/fixture-show')) return $this->detail;
        throw new RuntimeException('Unexpected official page request.');
    }
};
$adapter->fetch([...$definition, '_dry_run' => true], $bounded);
if (count($bounded->calls) !== 5 || $bounded->calls[0] !== EsplanadeHuayiCalendar::URL) {
    throw new RuntimeException('Huayi fetched more than four details in one pass.');
}
$partial = $wideIndex;
$partial['props']['pageProps']['componentProps']['festival']['eventsData']['total'] = 7;
try {
    $adapter->fromPages($wrap($partial), [$url => $detail], $now);
    throw new RuntimeException('An incomplete publisher listing was accepted.');
} catch (RuntimeException $error) {
    if (! str_contains($error->getMessage(), 'unreviewed pagination')) throw $error;
}
$parser = app(EventFeedParser::class);
$parsed = $parser->parse($projection, 'esplanade-huayi-public', EsplanadeHuayiCalendar::URL, $definition);
if (count($parsed) !== 1 || $parsed[0]['id'] !== $rows[0]['id']) {
    throw new RuntimeException('Huayi projection failed the shared parser.');
}
$tampered = json_decode($projection, true, 32, JSON_THROW_ON_ERROR);
$tampered['events'][0]['artwork_url'] = 'https://outside.example/poster.jpg';
try {
    $parser->parse(json_encode($tampered, JSON_THROW_ON_ERROR), 'esplanade-huayi-public', EsplanadeHuayiCalendar::URL, $definition);
    throw new RuntimeException('A tampered projection was accepted.');
} catch (RuntimeException $error) {
    if (! str_contains($error->getMessage(), 'corroborated timed session')) throw $error;
}
echo "PASS Esplanade Huayi timed first-party sessions and bounded fake HTTP fetch\n";
