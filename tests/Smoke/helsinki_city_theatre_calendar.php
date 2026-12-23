<?php

require_once getenv('TRYBE_TEST_CLASS') ?: dirname(__DIR__, 2).'/app/Services/EventSources/HelsinkiCityTheatreCalendar.php';
require_once getenv('TRYBE_TEST_ROOT')
    ? rtrim(getenv('TRYBE_TEST_ROOT'), '/').'/vendor/autoload.php'
    : dirname(__DIR__, 2).'/vendor/autoload.php';

use App\Services\EventSources\HelsinkiCityTheatreCalendar;

$source = ['allowed_hosts' => ['hkt.fi'], 'timezone' => 'Europe/Helsinki', 'country_code' => 'FI',
    'verified_venue_identity' => ['name' => 'Helsinki City Theatre']];
$parser = new HelsinkiCityTheatreCalendar;
$future = (new DateTimeImmutable('now', new DateTimeZone('Europe/Helsinki')))->modify('+18 days');
$date = $future->format('j.n.Y');
$weekday = (int) $future->format('N');
$art = 'https://6e256680.delivery.rocketcdn.me/wp-content/uploads/2026/10/Frozen-1600x1100-nosto-2-360x248.jpg';
$card = static fn (string $name, string $stage, string $slug) => '<article class="show--list-item"><a class="show--list-item-image"><img src="'.$art.'"></a>'
    .'<h2><a href="https://hkt.fi/esitykset/'.$slug.'/">'.$name.'</a></h2><p><span class="emphasis">'.$stage.'</span></p></article>';
$index = $card('Frozen', 'Suuri näyttämö – Eläintarhantie 5', 'frozen')
    .$card('Julia', 'Suuri näyttämö – Eläintarhantie 5', 'julia')
    .$card('Elsewhere', 'Studio Pasila – Ratamestarinkatu 5', 'elsewhere')
    .$card('Another', 'Studio Pasila – Ratamestarinkatu 5', 'another');
$method = new ReflectionMethod(HelsinkiCityTheatreCalendar::class, 'cards');
$cards = $method->invoke($parser, $index);
if (count($cards) !== 2 || $cards[0]['title'] !== 'Frozen'
    || $cards[0]['art'] !== 'https://hkt.fi/wp-content/uploads/2026/10/Frozen-1600x1100-nosto-2-520x358.jpg') {
    throw new RuntimeException('The main-stage index admitted another venue or lost its vetted image.');
}
$detail = '<html><body class="single-show postid-51990"><h1>Frozen</h1><p>Suuri näyttämö – Eläintarhantie 5</p></body></html>';
$idMethod = new ReflectionMethod(HelsinkiCityTheatreCalendar::class, 'detailId');
if ($idMethod->invoke($parser, $detail, $cards[0]) !== 51990) {
    throw new RuntimeException('The official detail lost its identity.');
}
$tickets = json_encode(['tickets' => [
    ['date' => $date, 'time' => '18:30', 'weekday' => $weekday, 'venue' => ['name' => 'Suuri näyttämö'],
        'event_availability' => 'high', 'url' => 'https://www.lippu.fi/event/frozen-show-123/'],
    ['date' => $date, 'time' => '19:30', 'weekday' => $weekday, 'venue' => ['name' => 'Studio Pasila'],
        'event_availability' => 'high', 'url' => 'https://www.lippu.fi/event/studio-show-123/'],
    ['date' => $date, 'time' => '20:30', 'weekday' => $weekday, 'venue' => ['name' => 'Suuri näyttämö'],
        'event_availability' => 'none', 'url' => 'https://www.lippu.fi/event/sold-out-show-123/'],
]], JSON_THROW_ON_ERROR);
$ticketMethod = new ReflectionMethod(HelsinkiCityTheatreCalendar::class, 'ticketRows');
$rows = $ticketMethod->invoke($parser, $tickets, $cards[0], 51990);
if (count($rows) !== 1 || ! str_contains($rows[0]['start_date'], 'T18:30:00')
    || $rows[0]['venue_address'] !== 'Suuri näyttämö, Eläintarhantie 5, 00530 Helsinki, Finland') {
    throw new RuntimeException('The main-stage ticket was not dated and bound correctly.');
}
$projected = json_encode(['events' => $rows, 'review_issues' => []], JSON_THROW_ON_ERROR);
if (count($parser->parse($projected, HelsinkiCityTheatreCalendar::URL, $source)) !== 1) {
    throw new RuntimeException('The verified performance projection was rejected.');
}
$changedOriginHeld = false;
try {
    $parser->parse($projected, 'https://unrelated.example.com/esitykset/', $source);
} catch (RuntimeException) {
    $changedOriginHeld = true;
}
if (! $changedOriginHeld) throw new RuntimeException('A changed calendar origin was accepted.');
echo "Helsinki City Theatre official main-stage proof passed.\n";
