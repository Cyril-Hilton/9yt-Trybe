<?php

$root = getenv('TRYBE_APP_ROOT') ?: dirname(__DIR__, 2);
require $root.'/vendor/autoload.php';
if (getenv('TRYBE_TEST_CLASS')) require getenv('TRYBE_TEST_CLASS');
$app = require $root.'/bootstrap/app.php';
$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();
set_exception_handler(static function (Throwable $exception): void {
    fwrite(STDERR, 'FAIL '.get_class($exception).': '.$exception->getMessage()."\n");
    exit(1);
});

use App\Services\EventSources\AnnouncedEventNormalizer;
use App\Services\EventSources\AuditorioNacionalCalendar;
use App\Services\EventSources\EventFeedParser;
use App\Services\EventSources\EventSourceFetcher;

$source = config('event_sources.sources.auditorio-nacional-official');
if (($source['enabled'] ?? false) !== true || ($source['fetch_enabled'] ?? false) !== true
    || ($source['official'] ?? false) !== true || ($source['auto_publish'] ?? false) !== true) {
    throw new RuntimeException('The reviewed Auditorio calendar is not enabled for strict official refresh.');
}
$detailUrl = static fn (string $slug) => 'https://www.auditorio.com.mx/cartelera/2027/enero/'.$slug.'.html';
$urls = array_map($detailUrl, ['apocalyptica','sample-two','sample-three','manon','sample-five']);
$sample = static function (string $url, string $title, string $date, string $clock, string $machine,
    string $image, string $subtitle = '', string $venue = 'Auditorio Nacional') {
    $calendar = 'https://calendar.google.com/calendar/r/eventedit?dates='.str_replace('-', '', $date).'T'.str_replace(':', '', $clock).'00/'
        .str_replace('-', '', $date).'T220000&location='.rawurlencode('Auditorio Nacional, Av. Paseo de la Reforma 50, Polanco, CDMX');
    $day = (int) substr($date, 8, 2);
    return '<html><head><title>'.$title.' | Auditorio Nacional</title>'
        .'<meta property="og:url" content="'.$url.'"><meta property="og:image" content="'.$image.'">'
        .'<script type="application/ld+json">{"name":"Auditorio Nacional","address":{"streetAddress":"Paseo de la Reforma 50","addressCountry": "MX"}}</script>'
        .'</head><body><h1 itemprop="name">'.$title.'</h1><section class="info-evento">'
        .'<h2 class="titulo">'.$title.'</h2><h3 class="subtitulo">'.$subtitle.'</h3>'
        .'<div class="evento-location"><p itemprop="name">'.$venue.'</p></div>'
        .'<ul class="lista-fecha"><li itemprop="startDate" content="'.$machine.'" data-hora="'.$clock.'">'
        .'<p class="fecha">'.$day.' de Enero</p><p class="hora">'.$clock.' h.</p>'
        .'<a class="btn-agendar" href="'.$calendar.'">Agendar</a></li></ul>'
        .'<a href="https://www.ticketmaster.com.mx/">Compra tus boletos</a></section></body></html>';
};
$image = 'assets/images/cartelera/2027/Apocalyptica/Auditorio-Nacional-Apocalyptica-cartelera.jpg';
$pages = [];
foreach ($urls as $i => $url) {
    $pages[$url] = $sample($url, 'Show '.($i + 1), '2027-01-16', '20:00', '2027-01-16 22:00:00', $image,
        $i === 3 ? 'Transmisión en vivo desde el Met' : '');
}
$reader = new AuditorioNacionalCalendar;
$reference = new DateTimeImmutable('2026-12-24 12:00:00', new DateTimeZone('America/Mexico_City'));
$rows = $reader->detail($pages[$urls[0]], $urls[0], $reference);
if (count($rows) !== 1 || $rows[0]['start_date'] !== '2027-01-16T20:00:00-06:00'
    || $rows[0]['artwork_url'] !== 'https://www.auditorio.com.mx/'.$image
    || $rows[0]['external_ticket_url'] !== $urls[0]) {
    throw new RuntimeException('The first-party Auditorio date, venue, booking and poster were lost.');
}
$publisherImage = 'https://imagenes.auditorio.com.mx/assets/images/cartelera/2027/alex-ubago/Auditorio-Nacional-ALEX UBAGO-CARTELERA-01.jpg';
$publisherRows = $reader->detail(str_replace($image, $publisherImage, $pages[$urls[0]]), $urls[0], $reference);
if (count($publisherRows) !== 1 || $publisherRows[0]['artwork_url'] !== str_replace(' ', '%20', $publisherImage)) {
    throw new RuntimeException('The publisher image subdomain or its encoded poster path was lost.');
}
foreach ([
    str_replace('2027-01-16 22:00:00', '2027-01-16 21:00:00', $pages[$urls[0]]),
    str_replace('Auditorio Nacional</p>', 'Lunario</p>', $pages[$urls[0]]),
    str_replace('assets/images/cartelera/2027/Apocalyptica/', 'assets/images/global/', $pages[$urls[0]]),
    str_replace('T200000', 'T210000', $pages[$urls[0]]),
    str_replace($image, 'https://other.auditorio.com.mx/assets/images/cartelera/2027/alex-ubago/other.jpg', $pages[$urls[0]]),
    str_replace($image, 'https://imagenes.auditorio.com.mx/assets/images/global/Auditorio-Nacional-ALEX-UBAGO.jpg', $pages[$urls[0]]),
] as $wrong) {
    if ($reader->detail($wrong, $urls[0], $reference) !== []) {
        throw new RuntimeException('A conflicting clock, offsite venue, generic artwork or satellite screening was accepted.');
    }
}
if ($reader->detail($pages[$urls[3]], $urls[3], $reference) !== []) {
    throw new RuntimeException('A satellite screening was presented as an on-site performance.');
}
$normal = app(AnnouncedEventNormalizer::class)->normalize($rows[0], $source);
if ($normal['city'] !== 'Mexico City' || $normal['country_code'] !== 'MX'
    || $normal['artwork_url'] !== $rows[0]['artwork_url'] || $normal['time_to_be_confirmed']) {
    throw new RuntimeException('The Auditorio session failed shared publication normalization.');
}
$publisherNormal = app(AnnouncedEventNormalizer::class)->normalize($publisherRows[0], $source);
if ($publisherNormal['artwork_url'] !== $publisherRows[0]['artwork_url']) {
    throw new RuntimeException('The reviewed publisher subdomain poster failed shared publication normalization.');
}
$sitemap = '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">';
foreach ($urls as $url) $sitemap .= '<url><loc>'.$url.'</loc></url>';
$sitemap .= '</urlset>';
$fetcher = new class($sitemap, $pages) extends EventSourceFetcher {
    public array $calls = [];
    public function __construct(private string $sitemap, private array $pages) {}
    public function fetch(array $definition): string
    {
        $url = $definition['url'] ?? '';
        $this->calls[] = $url;
        if (($definition['format'] ?? '') !== 'jsonld') throw new RuntimeException('Unreviewed Auditorio transport format.');
        if ($url === AuditorioNacionalCalendar::URL) return $this->sitemap;
        if (isset($this->pages[$url])) return $this->pages[$url];
        throw new RuntimeException('An unreviewed Auditorio URL was requested.');
    }
};
$defaults = ['allowed_hosts' => ['www.auditorio.com.mx'], 'timezone' => 'America/Mexico_City',
    'country_code' => 'MX', 'city' => 'Mexico City', 'venue_name' => 'Auditorio Nacional'];
$first = (new AuditorioNacionalCalendar)->fetch([...$source, '_timeout' => 12], $fetcher);
$parser = app(EventFeedParser::class);
$firstRows = $parser->parse($first, 'auditorio-nacional-public', AuditorioNacionalCalendar::URL, $defaults);
if (count($firstRows) !== 3 || $parser->nextPageUrls() !== [AuditorioNacionalCalendar::URL.'#auditorio-batch-2']
    || count($fetcher->calls) !== 5) {
    throw new RuntimeException('The first bounded Auditorio batch skipped or repeated a detail.');
}
$secondUrl = AuditorioNacionalCalendar::URL.'#auditorio-batch-2';
$second = (new AuditorioNacionalCalendar)->fetch([...$source, 'url' => $secondUrl, '_timeout' => 12], $fetcher);
$secondRows = $parser->parse($second, 'auditorio-nacional-public', $secondUrl, $defaults);
if (count($secondRows) !== 1 || $parser->nextPageUrls() !== [] || count($fetcher->calls) !== 7) {
    throw new RuntimeException('The second Auditorio batch did not finish cleanly.');
}
$tampered = json_decode($first, true, 32, JSON_THROW_ON_ERROR);
$tampered['next'] = AuditorioNacionalCalendar::URL.'#auditorio-batch-3';
try {
    $parser->parse(json_encode($tampered, JSON_THROW_ON_ERROR), 'auditorio-nacional-public', AuditorioNacionalCalendar::URL, $defaults);
    throw new RuntimeException('A skipped Auditorio continuation was accepted.');
} catch (RuntimeException $exception) {
    if (! str_contains($exception->getMessage(), 'continuation')) throw $exception;
}
echo "PASS bounded Auditorio official sitemap, exact venue dates, posters and fake HTTP publication proof\n";
