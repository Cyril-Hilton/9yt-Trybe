<?php

$root = getenv('TRYBE_APP_ROOT') ?: dirname(__DIR__, 2);
require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();

set_exception_handler(static function (Throwable $error): void {
    fwrite(STDERR, 'FAIL '.get_class($error).': '.$error->getMessage()."\n");
    exit(1);
});
use App\Services\EventSources\AnklamTheatreCalendar;

$adapter = app(AnklamTheatreCalendar::class);
$image = 'https://a.storyblok.com/f/288080539997153/1080x1080/2894f77fa9/kachel-fre-zaubermaske-1.jpg';
$row = [
    'id' => 'a4dbd6c9-5f44-4229-9d6a-0b6e8d0d51c6',
    'beginnLocal' => '2027-02-26 15:00', 'endeLocal' => '2027-02-26 16:00',
    'titel' => 'Die Zaubermaske', 'istAbsage' => false,
    'veranstaltungsOrt' => 'Anklam', 'veranstaltungsRaum' => 'Theater Anklam',
    'ticketUrl' => 'https://shop.vorpommersche-landesbuehne.de/webshop/webticket/selectseat?eventId=2553&el=true',
    'produktion' => ['id' => '215382741110683', 'titel' => 'Die Zaubermaske', 'featured_image' => ['filename' => $image]],
];
$body = static fn (array $rows): string => '<script>self.__next_f.push('.json_encode([1, 'prelude']).')</script>'
    .'<script>self.__next_f.push('.json_encode([1, 'x"termine":'.json_encode($rows, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE).'z'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE).')</script>';
$defaults = ['timezone' => 'Europe/Berlin', 'country_code' => 'DE', 'city' => 'Anklam', 'venue_name' => 'Theater Anklam'];
$good = $adapter->parse($body([$row]), AnklamTheatreCalendar::URL, $defaults);
if (count($good) !== 1 || $good[0]['artwork_url'] !== $image || $good[0]['venue_name'] !== 'Theater Anklam') {
    throw new RuntimeException('The reviewed Anklam row did not parse.');
}
$other = [...$row, 'id' => 'b4dbd6c9-5f44-4229-9d6a-0b6e8d0d51c6', 'veranstaltungsRaum' => 'Gaststätte'];
$noArt = [...$row, 'id' => 'c4dbd6c9-5f44-4229-9d6a-0b6e8d0d51c6', 'produktion' => ['id' => 'different', 'titel' => 'Die Zaubermaske', 'featured_image' => ['filename' => 'https://a.storyblok.com/logo.png']]];
$wrongTicket = [...$row, 'id' => 'd4dbd6c9-5f44-4229-9d6a-0b6e8d0d51c6', 'ticketUrl' => 'https://example.org/buy'];
$cancelled = [...$row, 'id' => 'e4dbd6c9-5f44-4229-9d6a-0b6e8d0d51c6', 'istAbsage' => true];
$mixed = $adapter->parse($body([$row, $other, $noArt, $wrongTicket, $cancelled]), AnklamTheatreCalendar::URL, $defaults);
if (count($mixed) !== 1 || count($adapter->reviewIssues()) !== 4) {
    throw new RuntimeException('The adapter accepted another room or unsafe ticket/artwork.');
}

echo "PASS Anklam venue-bound official calendar guards\n";
