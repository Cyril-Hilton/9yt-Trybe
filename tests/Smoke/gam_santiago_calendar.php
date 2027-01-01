<?php

use App\Services\EventSources\AnnouncedEventNormalizer;
use App\Services\EventSources\EventFeedParser;
use App\Services\EventSources\EventSourceFetcher;
use App\Services\EventSources\GamSantiagoCalendar;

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

$url = 'https://gam.cl/es/que-hacer-en-gam/musica-popular/calenda-maia/';
$cardImage = '/media/images/Calenda.2e16d0ba.fill-614x410.png';
$artwork = 'https://gam.cl/media/images/Calenda.2e16d0ba.fill-1200x630.png';
$index = '<html><head><title>Festival Internacional Teatro a Mil 2027 | GAM</title></head><body>'
    .'<article class="g-card g-card--box"><a class="g-card__media" href="'.$url.'">'
    .'<img src="'.$cardImage.'"></a><div><h3 class="g-card__title"><a href="'.$url.'">Calenda Maia</a>'
    .'</h3><div class="g-card__meta"><span>23 Ene 2027</span><span>Sá 20 h</span></div></div></article></body></html>';
$event = ['@context' => 'https://schema.org', '@type' => 'Event',
    'name' => 'Calenda Maia: FITAM 2027', 'image' => [$artwork],
    'startDate' => '2027-01-23T20:00:00', 'endDate' => '2027-01-23T20:00:00',
    'eventStatus' => 'https://schema.org/EventScheduled',
    'eventAttendanceMode' => 'https://schema.org/OfflineEventAttendanceMode',
    'location' => ['@type' => 'Place', 'name' => 'Centro Gabriela Mistral - GAM - <p><b>Sala A1</b></p>',
        'address' => ['@type' => 'PostalAddress', 'streetAddress' => "Av. Libertador Bernardo O'Higgins 227",
            'addressLocality' => 'Santiago', 'addressCountry' => 'CL']],
    'organizer' => ['@type' => 'Organization', 'name' => 'Centro Gabriela Mistral - GAM']];
$detail = static fn (array $data, string $extra = 'Duración: 60 min'): string =>
    '<html><head><link rel="canonical" href="'.$url.'"><meta property="og:image" content="'.$artwork.'"></head><body><h1>Calenda Maia</h1>'
    .'<script type="application/ld+json">'.json_encode($data, JSON_THROW_ON_ERROR | JSON_HEX_TAG).'</script>'
    .'<div class="g-aside__block g-aside__rich g-aside__box"><p>'.$extra.'</p><h2>Accesibilidad</h2></div></body></html>';

$definition = config('event_sources.sources.gam-santiago-fitam-2027-official');
if (($definition['enabled'] ?? null) !== true || ($definition['fetch_enabled'] ?? null) !== true
    || ($definition['auto_publish'] ?? null) !== true || ! isset($definition['verified_at'])) {
    throw new RuntimeException('Reviewed GAM source must be enabled and verified.');
}
if (app(\App\Services\EventSources\ConfiguredEventSources::class)->definition('gam-santiago-fitam-2027-official')['format'] !== 'gam-santiago-public'
    || ! in_array('gam-santiago-fitam-2027-official', app(\App\Services\EventSources\ConfiguredEventSources::class)->enabledKeys(), true)) {
    throw new RuntimeException('Reviewed GAM source is not registered for refresh.');
}
$adapter = app(GamSantiagoCalendar::class);
$now = new DateTimeImmutable('2026-12-25T00:00:00Z');
$rows = $adapter->fromPages($index, [$url => $detail($event)], $now);
if (count($rows) !== 1 || $rows[0]['source_url'] !== $url
    || $rows[0]['start_date'] !== '2027-01-23T23:00:00Z'
    || $rows[0]['end_date'] !== '2027-01-24T00:00:00Z'
    || $rows[0]['artwork_url'] !== $artwork) {
    throw new RuntimeException('GAM first timed session or artwork did not join.');
}
$publisherPrefixedIndex = str_replace('<title>Festival Internacional Teatro a Mil 2027 | GAM</title>',
    '<title>GAM | Festival Internacional Teatro a Mil 2027</title>', $index);
if (count($adapter->fromPages($publisherPrefixedIndex, [$url => $detail($event)], $now)) !== 1) {
    throw new RuntimeException('An exact official GAM festival title with publisher prefix was rejected.');
}
try {
    $adapter->fromPages(str_replace('Festival Internacional Teatro a Mil 2027',
        'Unrelated festival 2027', $publisherPrefixedIndex), [$url => $detail($event)], $now);
    throw new RuntimeException('An unrelated publisher title was accepted as the reviewed festival.');
} catch (RuntimeException $error) {
    if (! str_contains($error->getMessage(), 'GAM official festival index changed')) throw $error;
}
$normalized = app(AnnouncedEventNormalizer::class)->normalize($rows[0], $definition);
if ($normalized['country_code'] !== 'CL' || $normalized['city'] !== 'Santiago'
    || $normalized['time_to_be_confirmed'] || $normalized['end_time_to_be_confirmed']) {
    throw new RuntimeException('GAM session failed shared normalization.');
}
$bad = $event;
$bad['location']['address']['addressCountry'] = 'US';
if ($adapter->fromPages($index, [$url => $detail($bad)], $now) !== [] || $adapter->reviewIssues() === []) {
    throw new RuntimeException('Off-country venue was accepted.');
}
$bad = $event;
$bad['image'] = ['https://outside.example/poster.jpg'];
if ($adapter->fromPages($index, [$url => $detail($bad)], $now) !== []) {
    throw new RuntimeException('Off-host image was accepted.');
}
if ($adapter->fromPages($index, [$url => $detail($event, 'No duration shown')], $now) !== []) {
    throw new RuntimeException('Unannounced performance duration was inferred.');
}
$separatedDuration = $detail($event, 'Duración: <b>60 min</b>');
if (count($adapter->fromPages($index, [$url => $separatedDuration], $now)) !== 1) {
    throw new RuntimeException('Visible duration split by markup was lost.');
}
$publisherWithoutColon = $detail($event, 'Duración 60 min.');
if (count($adapter->fromPages($index, [$url => $publisherWithoutColon], $now)) !== 1) {
    throw new RuntimeException('Visible GAM duration without a colon was lost.');
}
$wrongDate = str_replace('23 Ene 2027', '23 Ene 2026', $index);
try {
    $adapter->fromPages($wrongDate, [$url => $detail($event)], $now);
    throw new RuntimeException('A festival card with a conflicting year was accepted.');
} catch (RuntimeException $error) {
    if (! str_contains($error->getMessage(), 'No first-party GAM festival cards')) throw $error;
}
$wrongDay = str_replace('23 Ene 2027', '22 Ene 2027', $index);
if ($adapter->fromPages($wrongDay, [$url => $detail($event)], $now) !== []) {
    throw new RuntimeException('A festival card with a conflicting first day was accepted.');
}
$fetcher = new class($index, $detail($event), $url) extends EventSourceFetcher {
    public array $calls = [];
    public function __construct(private string $index, private string $detail, private string $detailUrl) {}
    public function fetch(array $definition): string
    {
        $this->calls[] = $definition['url'];
        if ($definition['url'] === GamSantiagoCalendar::URL) return $this->index;
        if ($definition['url'] === $this->detailUrl) return $this->detail;
        throw new RuntimeException('Unreviewed GAM URL requested.');
    }
};
$projection = $adapter->fetch([...$definition, '_dry_run' => true], $fetcher);
if ($fetcher->calls !== [GamSantiagoCalendar::URL, $url]) {
    throw new RuntimeException('GAM fetch exceeded its index and first-party detail.');
}
$parserDefaults = ['timezone' => 'America/Santiago', 'country_code' => 'CL',
    'city' => 'Santiago', 'venue_name' => 'Centro Gabriela Mistral - GAM',
    'allowed_hosts' => ['gam.cl'], 'artwork_hosts' => ['gam.cl'], 'ticket_hosts' => []];
$parsed = app(EventFeedParser::class)->parse($projection, 'gam-santiago-public', GamSantiagoCalendar::URL, $parserDefaults);
if (count($parsed) !== 1 || $parsed[0]['id'] !== $rows[0]['id']) {
    throw new RuntimeException('GAM projection failed shared parsing.');
}
$tampered = json_decode($projection, true, 32, JSON_THROW_ON_ERROR);
$tampered['events'][0]['artwork_url'] = 'https://outside.example/poster.jpg';
try {
    app(EventFeedParser::class)->parse(json_encode($tampered, JSON_THROW_ON_ERROR),
        'gam-santiago-public', GamSantiagoCalendar::URL, $parserDefaults);
    throw new RuntimeException('Tampered GAM projection was accepted.');
} catch (RuntimeException $error) {
    if (! str_contains($error->getMessage(), 'corroborated timed session')) throw $error;
}
echo "PASS GAM Santiago first-party timed festival session and bounded fake HTTP fetch\n";
