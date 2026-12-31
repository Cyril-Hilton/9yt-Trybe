<?php

$root = getenv('TRYBE_APP_ROOT') ?: dirname(__DIR__, 2);
require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();

set_exception_handler(static function (Throwable $error): void {
    fwrite(STDERR, 'FAIL '.get_class($error).': '.$error->getMessage()."\n");
    exit(1);
});
use App\Services\EventSources\PumpwerkCalendar;

$adapter = app(PumpwerkCalendar::class);
$image = '//img.destination.one/remote/.webp?url=https%3A%2F%2Fdam.destination.one%2F4157080%2F2052ee71250a38ce8b4f17a5fb4106880c88798b4bc985396f576af33482e1bd%2F29-12-rapalje-h65kud2a_desti-png.png&amp;width=362';
$card = static fn (string $id, string $location, string $imageUrl): string =>
    '<div class="teaser-card result-item" data-globalid="'.$id.'" data-type="Event">'
    .'<a class="teaser-card__link" href="https://www.pumpwerk.de/event/rapalje-rapalje-celtic-folk-night"></a>'
    .'<picture><source srcset="'.$imageUrl.'"></picture>'
    .'<span class="teaser-card__header">Rapalje - Celtic Folk Night</span>'
    .'<span class="teaser-card__subheader">26.12.2027</span>'
    .'<div class="teaser-line__item"><span class="visually-hidden">Uhrzeit:</span><div class="teaser-line__text">20:00</div></div>'
    .'<div data-name="location"><div class="teaser-line__text">'.$location.'</div></div></div>';
$venue = 'Kulturzentrum Pumpwerk, Banter Deich 1a, 26382 Wilhelmshaven';
$defaults = ['timezone' => 'Europe/Berlin', 'country_code' => 'DE', 'city' => 'Wilhelmshaven', 'venue_name' => 'Kulturzentrum Pumpwerk'];
$good = $adapter->parse($card('e_12345', $venue, $image), 'https://www.pumpwerk.de/', $defaults);
if (count($good) !== 1 || $good[0]['venue_name'] !== 'Kulturzentrum Pumpwerk'
    || ! str_contains($good[0]['artwork_url'], 'img.destination.one')) {
    throw new RuntimeException('A complete first-party Pumpwerk card did not parse.');
}
$mixed = $adapter->parse($card('e_12345', $venue, $image)
    .$card('e_12346', 'Another venue, Wilhelmshaven', $image)
    .$card('e_12347', $venue, '//img.destination.one/remote/.webp?url=https%3A%2F%2Fexample.org%2Fother.jpg'),
    'https://www.pumpwerk.de/', $defaults);
if (count($mixed) !== 1 || count($adapter->reviewIssues()) !== 2) {
    throw new RuntimeException('A different venue or unrelated image was accepted.');
}

echo "PASS Pumpwerk official card venue and artwork guards\n";
