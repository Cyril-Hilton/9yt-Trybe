<?php

$root = getenv('TRYBE_APP_ROOT') ?: dirname(__DIR__, 2);
require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();
set_exception_handler(static function (Throwable $exception): void {
    fwrite(STDERR, 'FAIL '.get_class($exception).': '.$exception->getMessage()."\n");
    exit(1);
});

use App\Services\EventSources\AnnouncedEventNormalizer;
use App\Services\EventSources\EventFeedParser;
use App\Services\EventSources\EventSourceFetcher;
use App\Services\EventSources\TeatroColonCalendar;

$source = config('event_sources.sources.teatro-colon-main-hall-official');
if (($source['enabled'] ?? true) !== false || ($source['fetch_enabled'] ?? true) !== false
    || ($source['auto_publish'] ?? true) !== false) {
    throw new RuntimeException('The unreviewed Teatro Colón candidate was activated.');
}
$url = static fn (int $n) => 'https://teatrocolon.org.ar/produccion/show-'.$n.'/';
$image = static fn (int $n, string $size) => 'https://teatrocolon.org.ar/wp-content/uploads/2026/12/Show-'.$n.'-'.$size.'.png';
$index = '<html><head><meta property="og:title" content="Temporada 2027 - Teatro Colón">'
    .'<meta property="og:url" content="'.TeatroColonCalendar::URL.'"></head><body>';
for ($n = 1; $n <= 5; $n++) {
    $index .= '<article class="event-card season-temporada-2027 places-sala-principal">'
        .'<div class="event-card-image"><a href="'.$url($n).'"><img src="'.$image($n, '2000x1125').'"></a></div>'
        .'<div class="event-card-title"><h1>Show '.$n.'</h1></div></article>';
}
$index .= '</body></html>';
$detail = static function (int $n) use ($url, $image): string {
    return '<html><head><meta property="og:url" content="'.$url($n).'">'
        .'<meta property="og:image" content="'.$image($n, '768x432').'"></head><body>'
        .'<main itemtype="https://schema.org/TheaterEvent">'
        .'<meta itemprop="startDate" content="15/01/2027"><meta itemprop="endDate" content="31/01/2027 12:00 am">'
        .'<div class="background season-temporada-2027 places-sala-principal">'
        .'<img itemprop="image" src="'.$image($n, '2000x1125').'"></div>'
        .'<h1 itemprop="name">Show '.$n.'</h1><div itemprop="location">'
        .'<meta itemprop="name" content="Teatro Colón"><span itemprop="streetAddress">Tucumán 1171</span>'
        .'<span itemprop="addressCountry">AR</span></div>'
        .'<section class="dates"><div class="months"><div class="head"><h4>enero</h4></div>'
        .'<div class="month-days"><div class="day"><p class="day-number">15</p>'
        .'<p class="day-hour">20:30 hs</p><span class="hide-desktop"><p>viernes 15/01, 20:30 hs</p></span></div>'
        .'<div class="day"><p class="day-number">16</p><p class="day-hour">19:00 hs</p>'
        .'<span class="hide-desktop"><p>sábado 16/01, 19:00 hs</p></span></div></div></div></section>'
        .'</main></body></html>';
};
$reader = new TeatroColonCalendar;
$reference = new DateTimeImmutable('2026-12-24 12:00:00', new DateTimeZone('America/Argentina/Buenos_Aires'));
$card = ['url' => $url(1), 'title' => 'Show 1', 'artwork_url' => $image(1, '2000x1125'), 'eligible' => true];
$rows = $reader->detail($detail(1), $card, $reference);
if (count($rows) !== 2 || $rows[0]['start_date'] !== '2027-01-15T20:30:00-03:00'
    || $rows[1]['start_date'] !== '2027-01-16T19:00:00-03:00'
    || $rows[0]['artwork_url'] !== $image(1, '768x432')
    || $rows[0]['venue_address'] !== 'Tucumán 1171, Ciudad Autónoma de Buenos Aires, Argentina') {
    throw new RuntimeException('The official Teatro Colón sessions lost a printed clock, venue or poster.');
}
foreach ([
    str_replace('Tucumán 1171', 'Another venue', $detail(1)),
    str_replace('places-sala-principal', 'places-another-hall', $detail(1)),
    str_replace('15/01, 20:30', '15/01, 21:30', $detail(1)),
    str_replace('Show-1-768x432.png', 'Generic-768x432.png', $detail(1)),
    str_replace('15/01/2027', '15/01/2026', $detail(1)),
] as $wrong) {
    if (count($reader->detail($wrong, $card, $reference)) === 2) {
        throw new RuntimeException('A venue, clock, artwork or season conflict was accepted.');
    }
}
$normal = app(AnnouncedEventNormalizer::class)->normalize($rows[0], $source);
if ($normal['country_code'] !== 'AR' || $normal['city'] !== 'Buenos Aires'
    || $normal['artwork_url'] !== $image(1, '768x432') || $normal['time_to_be_confirmed']) {
    throw new RuntimeException('The Teatro Colón session failed publication normalization.');
}
$fetcher = new class($index, $detail, $url) extends EventSourceFetcher {
    public array $calls = [];
    public function __construct(private string $index, private Closure $detail, private Closure $url) {}
    public function fetch(array $definition): string
    {
        $url = $definition['url'] ?? '';
        $this->calls[] = $url;
        if (($definition['format'] ?? '') !== 'jsonld') throw new RuntimeException('Unexpected Teatro Colón transport.');
        if ($url === TeatroColonCalendar::URL) return $this->index;
        for ($n = 1; $n <= 5; $n++) if ($url === ($this->url)($n)) return ($this->detail)($n);
        throw new RuntimeException('An unreviewed Teatro Colón URL was requested.');
    }
};
$parser = app(EventFeedParser::class);
$defaults = ['allowed_hosts' => ['teatrocolon.org.ar'],
    'timezone' => 'America/Argentina/Buenos_Aires', 'country_code' => 'AR'];
$first = $reader->fetch([...$source, 'enabled' => true, 'fetch_enabled' => true, '_timeout' => 12], $fetcher);
$firstRows = $parser->parse($first, 'teatro-colon-public', TeatroColonCalendar::URL, $defaults);
if (count($firstRows) !== 8 || $parser->nextPageUrls() !== [TeatroColonCalendar::URL.'#colon-batch-2']
    || count($fetcher->calls) !== 5) {
    throw new RuntimeException('The first four Teatro Colón detail cards did not continue safely.');
}
$secondUrl = TeatroColonCalendar::URL.'#colon-batch-2';
$second = $reader->fetch([...$source, 'url' => $secondUrl, 'enabled' => true, 'fetch_enabled' => true, '_timeout' => 12], $fetcher);
$secondRows = $parser->parse($second, 'teatro-colon-public', $secondUrl, $defaults);
if (count($secondRows) !== 2 || $parser->nextPageUrls() !== [] || count($fetcher->calls) !== 7) {
    throw new RuntimeException('The final Teatro Colón batch repeated or skipped a detail.');
}
foreach (['https://teatrocolon.org.ar/producciones-pasadas/',
    'https://teatrocolon.org.ar/temporada/temporada-2027/page/7/',
    'https://teatrocolon.org.ar/temporada/temporada-2027/?cat=opera'] as $wrong) {
    try { $reader->parse($first, $wrong, $defaults); }
    catch (RuntimeException) { continue; }
    throw new RuntimeException('An unreviewed Teatro Colón cursor was accepted.');
}
echo "PASS strict Teatro Colón batches, venue, clock, poster and normalization\n";
