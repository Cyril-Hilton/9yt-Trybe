<?php

use App\Services\EventSources\AnnouncedEventNormalizer;
use App\Services\EventSources\CineMoonScreenings;
use App\Services\EventSources\ConfiguredEventSources;
use App\Services\EventSources\EventFeedParser;
use App\Services\EventSources\EventSourceFetcher;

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

$url = CineMoonScreenings::URL;
$day = $url.'?data=2027-01-02';
$poster = 'https://cinesis.s3.amazonaws.com/movie-theater/movies/Angry-Birds-3.webp_6e4e64c7';
$movieUrl = 'https://cinemooncinemas.com.br/jequie/filme/654866/angry-birds-3-o-filme';
$sessionUrl = 'https://cinemooncinemas.com.br/sessao/654866/angry-birds-3-o-filme';
$venue = ['@type' => 'MovieTheater', '@id' => $url.'#cinema', 'name' => 'Cine Moon',
    'address' => ['streetAddress' => 'Av. Dep. Luiz Eduardo Magalhães, s/n — Golden Mall',
        'addressLocality' => 'Jequié', 'addressCountry' => 'BR']];
$movie = ['@type' => 'Movie', '@id' => $movieUrl.'#filme', 'url' => $movieUrl,
    'name' => 'Angry Birds 3: O Filme', 'image' => $poster];
$screening = ['@type' => 'ScreeningEvent', '@id' => $sessionUrl.'#evento', 'url' => $sessionUrl,
    'name' => 'Angry Birds 3: O Filme — VIP, Dublado',
    'startDate' => '2027-01-02T14:30:00-03:00', 'endDate' => '2027-01-02T16:06:00-03:00',
    'eventStatus' => 'https://schema.org/EventScheduled',
    'eventAttendanceMode' => 'https://schema.org/OfflineEventAttendanceMode',
    'location' => $venue, 'workPresented' => $movie, 'image' => $poster];
$index = '<html><head><link rel="canonical" href="'.$url.'"></head><body><nav class="pm-days__track">'
    .'<a class="pm-day is-empty" href="/jequie/programacao?data=2027-01-01">01</a>'
    .'<a class="pm-day" href="/jequie/programacao?data=2027-01-02">02</a>'
    .'</nav></body></html>';
$page = static fn (array $nodes): string => '<html><head><link rel="canonical" href="'.CineMoonScreenings::URL.'">'
    .'<script type="application/ld+json">'.json_encode(['@context' => 'https://schema.org',
        '@graph' => $nodes], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE).'</script></head><body></body></html>';
$valid = $page([$venue, ['@type' => 'ItemList', 'itemListElement' => [['@type' => 'ListItem',
    'item' => $movie]]], $screening]);
$definition = config('event_sources.sources.venue-q142087640-bdf4bd6d');
if (($definition['format'] ?? null) !== 'cine-moon-public'
    || app(ConfiguredEventSources::class)->definition('venue-q142087640-bdf4bd6d')['format'] !== 'cine-moon-public'
    || ! in_array('venue-q142087640-bdf4bd6d', app(ConfiguredEventSources::class)->enabledKeys(), true)) {
    throw new RuntimeException('The Cine Moon source did not replace the undated generic feed.');
}
$adapter = app(CineMoonScreenings::class);
$now = new DateTimeImmutable('2027-01-01T00:00:00Z');
$rows = $adapter->fromPages($index, [$day => $valid], $now);
if (count($rows) !== 1 || $rows[0]['title'] !== $screening['name']
    || $rows[0]['start_date'] !== '2027-01-02T17:30:00Z' || $rows[0]['artwork_url'] !== $poster) {
    throw new RuntimeException('The exact dated movie, cinema and session failed to produce one future screening: '
        .json_encode(['rows' => $rows, 'issues' => $adapter->reviewIssues()], JSON_THROW_ON_ERROR));
}
$normalized = app(AnnouncedEventNormalizer::class)->normalize($rows[0], $definition);
if ($normalized['country_code'] !== 'BR' || $normalized['city'] !== 'Jequié'
    || $normalized['venue_latitude'] !== -13.8368155 || $normalized['venue_longitude'] !== -40.0745292
    || $normalized['artwork_url'] !== $poster || $normalized['external_ticket_url'] !== null) {
    throw new RuntimeException('The screening lost its independently verified place or publisher artwork.');
}
$badVenue = $screening;
$badVenue['location']['address']['addressLocality'] = 'Salvador';
if ($adapter->fromPages($index, [$day => $page([$venue, ['@type' => 'ItemList',
    'itemListElement' => [['item' => $movie]]], $badVenue])], $now) !== []) {
    throw new RuntimeException('A screening at another city was accepted.');
}
$badDate = $screening;
$badDate['startDate'] = '2027-01-03T14:30:00-03:00';
if ($adapter->fromPages($index, [$day => $page([$venue, ['@type' => 'ItemList',
    'itemListElement' => [['item' => $movie]]], $badDate])], $now) !== []) {
    throw new RuntimeException('A screening from another programme day was accepted.');
}
$badPoster = $screening;
$badPoster['image'] = 'https://outside.example.com/logo.png';
if ($adapter->fromPages($index, [$day => $page([$venue, ['@type' => 'ItemList',
    'itemListElement' => [['item' => $movie]]], $badPoster])], $now) !== []) {
    throw new RuntimeException('Offsite or mismatched screening artwork was accepted.');
}
$fetcher = new class($index, $valid) extends EventSourceFetcher {
    public array $calls = [];
    public function __construct(private string $index, private string $day) {}
    public function fetch(array $definition): string
    {
        $this->calls[] = $definition['url'];
        if ($definition['url'] === CineMoonScreenings::URL) return $this->index;
        if ($definition['url'] === CineMoonScreenings::URL.'?data=2027-01-02') return $this->day;
        throw new RuntimeException('Unreviewed cinema URL requested.');
    }
};
$projection = $adapter->fetch([...$definition, '_dry_run' => true], $fetcher);
if ($fetcher->calls !== [$url, $day]) throw new RuntimeException('The dated fetch crossed its reviewed links.');
$parserDefaults = ['timezone' => 'America/Bahia', 'country_code' => 'BR', 'city' => 'Jequié',
    'venue_name' => 'Cine Moon', 'allowed_hosts' => ['cinemooncinemas.com.br'],
    'artwork_hosts' => ['cinesis.s3.amazonaws.com'], 'ticket_hosts' => []];
$parsed = app(EventFeedParser::class)->parse($projection, 'cine-moon-public', $url, $parserDefaults);
if (count($parsed) !== 1 || $parsed[0]['id'] !== $rows[0]['id']) {
    throw new RuntimeException('The official cinema projection failed shared parsing.');
}
$tampered = json_decode($projection, true, 32, JSON_THROW_ON_ERROR);
$tampered['events'][0]['source_url'] = 'https://outside.example.com/session';
try {
    $adapter->parse(json_encode($tampered, JSON_THROW_ON_ERROR), $url, $parserDefaults);
    throw new RuntimeException('Offsite cinema projection was accepted.');
} catch (RuntimeException $error) {
    if (! str_contains($error->getMessage(), 'projection lost')) throw $error;
}
echo "PASS Cine Moon dated official screening, artwork, venue, and fake HTTP checks.\n";
