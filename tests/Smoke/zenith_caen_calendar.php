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
use App\Services\EventSources\ZenithCaenCalendar;

$defaults = ['timezone' => 'Europe/Paris', 'country_code' => 'FR', 'city' => 'Caen', 'venue_name' => 'Zénith de Caen'];
$reference = new DateTimeImmutable('2026-12-23 12:00:00', new DateTimeZone('Europe/Paris'));
$card = static function (string $title, string $date, string $slug, string $image, bool $booking = true): string {
    return '<li class="spectacle-item-wrapper"><div class="spectacle-item">'
        .'<figure><img src="'.$image.'"></figure><div class="links">'
        .($booking ? '<a class="billetterie-link" href="https://www.ticketmaster.fr/tickets">Réserver</a>' : '')
        .'<a href="https://zenith-caen.fr/evenements/'.$slug.'/">En savoir plus</a></div>'
        .'<div class="spectacle-infos"><h4>'.$title.'</h4><p class="date"><time datetime="">'.$date.'</time></p></div></div></li>';
};
$image = 'https://zenith-caen.fr/app/uploads/2026/04/disiz-poster.jpg';
$body = '<html><head><title>Accueil | Zénith de Caen - Normandie</title></head><body><ul>'
    .$card('disiz', 'Jeudi 7 Janvier 2027 à 20h', 'disiz', $image)
    .$card('Un autre spectacle', 'Samedi 9 Janvier 2027 à 20h30', 'autre-spectacle', $image)
    .$card('Sold-out show', 'Mercredi 13 Janvier 2027 à 20h', 'sold-out-show', $image, false)
    .$card('Wrong weekday', 'Lundi 9 Janvier 2027 à 20h30', 'wrong-day', $image)
    .$card('Ambiguous showtime', 'Samedi 6 Février 2027 15h et 20h30', 'two-times', $image)
    .$card('Wrong artwork', 'Samedi 9 Janvier 2027 à 20h30', 'wrong-art', 'https://example.org/art.jpg')
    .$card('Concert reporté', 'Samedi 9 Janvier 2027 à 20h30', 'postponed', $image)
    .'</ul></body></html>';
$adapter = app(ZenithCaenCalendar::class);
$rows = $adapter->parse($body, 'https://zenith-caen.fr/', $defaults, $reference);
if (count($rows) !== 3 || count($adapter->reviewIssues()) !== 4
    || $rows[0]['title'] !== 'disiz' || $rows[0]['venue_name'] !== 'Zénith de Caen'
    || $rows[0]['start_date'] !== '2027-01-07T20:00:00+01:00'
    || $rows[2]['external_ticket_url'] !== null) {
    throw new RuntimeException('The reviewed venue calendar admitted ambiguous or unrelated show facts.');
}
$normalized = app(AnnouncedEventNormalizer::class)->normalize($rows[0], config('event_sources.sources.zenith-caen-official'));
if ($normalized['city'] !== 'Caen' || $normalized['country_code'] !== 'FR'
    || $normalized['artwork_url'] !== $image || $normalized['time_to_be_confirmed']
    || $normalized['external_ticket_url'] !== 'https://zenith-caen.fr/evenements/disiz/') {
    throw new RuntimeException('The dated show did not pass the shared event publication guard.');
}
foreach ([
    ['https://elsewhere.example/', $defaults],
    ['https://zenith-caen.fr/', [...$defaults, 'city' => 'Paris']],
] as [$url, $source]) {
    try {
        $adapter->parse($body, $url, $source, $reference);
        throw new RuntimeException('An unreviewed source identity was accepted.');
    } catch (RuntimeException $exception) {
        if (! str_contains($exception->getMessage(), 'reviewed origin')) {
            throw $exception;
        }
    }
}

echo "PASS Zénith de Caen official show-card guards\n";
