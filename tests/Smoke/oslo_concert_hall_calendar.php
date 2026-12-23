<?php

require_once getenv('TRYBE_TEST_CLASS') ?: dirname(__DIR__, 2).'/app/Services/EventSources/OsloConcertHallCalendar.php';
require_once getenv('TRYBE_TEST_ROOT')
    ? rtrim(getenv('TRYBE_TEST_ROOT'), '/').'/vendor/autoload.php'
    : dirname(__DIR__, 2).'/vendor/autoload.php';

use App\Services\EventSources\OsloConcertHallCalendar;

$source = ['allowed_hosts' => ['oslokonserthus.no'], 'default_timezone' => 'Europe/Oslo',
    'default_country_code' => 'NO', 'verified_venue_identity' => ['name' => 'Oslo Konserthus']];
$date = (new DateTimeImmutable('now', new DateTimeZone('Europe/Oslo')))->modify('+18 days')->setTime(19, 30);
$show = static function (int $id, string $room, string $status, string $offsetDate) {
    return ['id' => $id, 'title' => 'Oslo jazz night', 'url' => 'https://oslokonserthus.no/program/oslo-jazz-night',
        'sal' => ['value' => $room], 'lukkede' => false,
        'bilde' => ['url' => 'https://cdn.mustasj.dev/okh/production/bilder/49138998/Feature_46390.jpg'],
        'alledatoer' => [['start' => $offsetDate, 'slutt' => (new DateTimeImmutable($offsetDate))->modify('+90 minutes')->format(DATE_ATOM),
            'billettstatus' => ['value' => $status],
            'billetturl' => 'https://billetter.okh.no/nb/buyingflow/tickets/46390/94178/']]];
};
$parser = new OsloConcertHallCalendar;
$rows = $parser->parse(json_encode([
    $show(42, 'store', 'kjop_na', $date->format(DATE_ATOM)),
    $show(43, 'lille', 'fa_igjen', $date->modify('+1 day')->format(DATE_ATOM)),
    $show(44, 'roverstaden', 'kjop_na', $date->format(DATE_ATOM)),
    $show(45, 'store', 'utsolgt', $date->format(DATE_ATOM)),
    $show(46, 'store', 'kjop_na', $date->setTimezone(new DateTimeZone('UTC'))->format(DATE_ATOM)),
], JSON_THROW_ON_ERROR), OsloConcertHallCalendar::URL, $source);
if (count($rows) !== 2 || $rows[0]['country_code'] !== 'NO'
    || $rows[0]['venue_name'] !== 'Oslo Konserthus'
    || ! str_contains($rows[0]['venue_address'], 'Munkedamsveien 14')) {
    throw new RuntimeException('The official programme admitted a wrong room/status/offset or lost its venue identity.');
}
$changedOriginHeld = false;
try {
    $parser->parse('[]', 'https://unrelated.example/api/program', $source);
} catch (RuntimeException) {
    $changedOriginHeld = true;
}
if (! $changedOriginHeld) throw new RuntimeException('A changed programme origin was accepted.');
echo "Oslo Konserthus official programme proof passed.\n";
