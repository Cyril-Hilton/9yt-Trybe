<?php

require_once getenv('TRYBE_TEST_CLASS') ?: dirname(__DIR__, 2).'/app/Services/EventSources/CityRecitalHallCalendar.php';
require_once getenv('TRYBE_TEST_ROOT')
    ? rtrim(getenv('TRYBE_TEST_ROOT'), '/').'/vendor/autoload.php'
    : dirname(__DIR__, 2).'/vendor/autoload.php';

use App\Services\EventSources\CityRecitalHallCalendar;

$date = (new DateTimeImmutable('now', new DateTimeZone('Australia/Sydney')))->modify('+15 days')->setTime(20, 0);
$item = static fn (int $id, string $title, string $venue = 'umb://document/8e5b55a5bf6146f0ab14c0ab6be51935',
    ?string $image = null) => ['values' => [
        '__NodeTypeAlias' => 'event', '__Published' => 'y', 'id' => (string) $id,
        'eventName' => $title, 'venue' => $venue,
        'url' => '/whats-on/events/show-'.$id.'/', 'imageTileLarge' => $image ?? '/media/abc123/'.$id.'-poster.jpg',
        'eventTimesUpdated' => $date->format('n/j/Y g:i:s A')."\r\n".$title."\r\n".$id."\r\n",
    ]];
$defaults = ['allowed_hosts' => ['www.cityrecitalhall.com'], 'timezone' => 'Australia/Sydney', 'country_code' => 'AU'];
$payload = static fn (array $items, bool $more = false) => json_encode(['items' => $items,
    'paging' => ['currentPage' => 1, 'hasNextPage' => $more, 'totalItems' => count($items)]], JSON_THROW_ON_ERROR);
$parser = new CityRecitalHallCalendar;
$rows = $parser->parse($payload([
    $item(101, 'First show'), $item(102, 'Second show'),
    $item(103, 'Wrong venue', 'umb://document/unrelated'),
    $item(104, 'Wrong artwork', image: '/media/abc123/placeholder.jpg'),
]), CityRecitalHallCalendar::URL, $defaults);
if (count($rows) !== 2 || count($parser->reviewIssues()) !== 2
    || $rows[0]['id'] === $rows[1]['id']
    || $rows[0]['source_url'] !== 'https://www.cityrecitalhall.com/whats-on/events/show-101/'
    || $rows[0]['venue_address'] !== '2 Angel Place, Sydney NSW 2000, Australia'
    || ! str_contains($rows[0]['start_date'], 'T20:00:00')
    || ! str_contains($rows[0]['artwork_url'], '/media/abc123/101-poster.jpg')) {
    throw new RuntimeException('The City Recital Hall reader accepted or rejected a fake performance incorrectly.');
}
foreach ([
    ['url' => 'https://unrelated.example.com/calendar', 'body' => $payload([$item(101, 'First show')])],
    ['url' => CityRecitalHallCalendar::URL, 'body' => $payload([$item(101, 'First show')], true)],
] as $case) {
    $held = false;
    try {
        $parser->parse($case['body'], $case['url'], $defaults);
    } catch (RuntimeException) {
        $held = true;
    }
    if (! $held) {
        throw new RuntimeException('A changed official feed origin or incomplete pagination was accepted.');
    }
}
echo "City Recital Hall public calendar proof passed.\n";
