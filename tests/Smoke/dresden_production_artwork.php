<?php

$root = getenv('TRYBE_APP_ROOT') ?: dirname(__DIR__, 2);
require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Services\EventSources\DresdenProductionArtwork;

$matcher = app(DresdenProductionArtwork::class);
$card = static fn (string $title, string $date, string $path): string =>
    '<div itemscope itemtype="http://schema.org/Event">'
    .'<div itemprop="location" itemscope itemtype="http://schema.org/Place"><span itemprop="name">Staatsschauspiel Dresden</span></div>'
    .'<meta itemprop="startDate" content="'.$date.'"><h3><a href="'.$path.'"><span itemprop="name">'.$title.'</span></a></h3></div>';
$calendar = $card('Hamlet', '2027-02-08T19:30:00', '/spielplan/monatsplan/hamlet/7184/')
    .$card('Other Show', '2027-02-08T19:30:00', '/spielplan/monatsplan/other-show/7444/');
$payload = ['title' => 'Hamlet', 'start_date' => '2027-02-08T18:30:00+00:00', 'timezone' => 'Europe/Berlin'];
if ($matcher->detailUrl($calendar, $payload) !== 'https://www.staatsschauspiel-dresden.de/spielplan/monatsplan/hamlet/7184/'
    || $matcher->detailUrl($calendar, [...$payload, 'title' => 'Unknown']) !== null
    || $matcher->detailUrl($calendar, [...$payload, 'start_date' => '2027-02-09T18:30:00+00:00']) !== null
    || $matcher->detailUrl($calendar.$card('Hamlet', '2027-02-08T19:30:00', '/spielplan/monatsplan/hamlet-copy/999/'), $payload) !== null) {
    throw new RuntimeException('Dresden artwork did not require a unique exact event title and local start time.');
}
$image = 'https://www.staatsschauspiel-dresden.de/content-images/image720/abc/1234/hamlet_photo.jpg';
$detail = '<div class="fullsize productionGallery"><div data-image-url="/content-images/image720/abc/1234/hamlet_photo.jpg"></div></div>';
if ($matcher->productionImage($detail) !== $image
    || $matcher->productionImage('<meta property="og:image" content="/img/logo.png">') !== null
    || $matcher->productionImage('<div class="fullsize productionGallery"><div data-image-url="/img/logo.png"></div></div>') !== null) {
    throw new RuntimeException('Dresden artwork accepted a logo or unrelated image.');
}

echo "PASS Dresden exact production artwork guards\n";
