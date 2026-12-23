<?php

require_once getenv('TRYBE_TEST_CLASS') ?: dirname(__DIR__, 2).'/app/Services/EventSources/SomervilleTheatreCalendar.php';
require_once getenv('TRYBE_TEST_ROOT')
    ? rtrim(getenv('TRYBE_TEST_ROOT'), '/').'/vendor/autoload.php'
    : dirname(__DIR__, 2).'/vendor/autoload.php';

use App\Services\EventSources\SomervilleTheatreCalendar;

$date = (new DateTimeImmutable('now', new DateTimeZone('America/New_York')))->modify('+15 days')->format('F j, Y');
$card = static fn (string $slug, string $title, string $imageHost = 'www.somervilletheatre.com', string $venue = '') =>
    '<div class="wp_theatre_event"><figure><a href="https://www.somervilletheatre.com/production/'.$slug.'/">'
    .'<img data-src="https://'.$imageHost.'/wp-content/uploads/2026/12/'.$slug.'-show-300x450.jpg"></a></figure>'
    .'<div class="wp_theatre_event_title">'.$title.'</div>'
    .'<div class="wp_theatre_event_startdate">'.$date.'</div>'
    .'<div class="wp_theatre_event_starttime">8:00 pm</div>'
    .'<div class="wp_theatre_event_venue">'.$venue.'</div></div>';
$source = ['allowed_hosts' => ['www.somervilletheatre.com'], 'timezone' => 'America/New_York', 'country_code' => 'US'];
$parser = new SomervilleTheatreCalendar;
$rows = $parser->parse($card('first-performance', 'First Performance')
    .$card('second-performance', 'Second Performance')
    .$card('offsite-performance', 'Offsite Performance', 'www.somervilletheatre.com', 'Crystal Ballroom')
    .$card('wrong-image', 'Wrong Image', 'unrelated.example.com'), SomervilleTheatreCalendar::URL, $source);
if (count($rows) !== 2 || count($parser->reviewIssues()) !== 2
    || $rows[0]['id'] === $rows[1]['id']
    || $rows[0]['source_url'] !== 'https://www.somervilletheatre.com/production/first-performance/'
    || $rows[0]['end_time_to_be_confirmed'] !== true
    || $rows[0]['venue_address'] !== '55 Davis Square, Somerville, MA 02144') {
    throw new RuntimeException('A Somerville card was accepted, rejected or dated incorrectly.');
}
$changedOriginHeld = false;
try {
    $parser->parse($card('first-performance', 'First Performance'),
        'https://unrelated.example.com/calendar/', $source);
} catch (RuntimeException) {
    $changedOriginHeld = true;
}
if (! $changedOriginHeld) {
    throw new RuntimeException('A changed calendar origin was accepted.');
}
echo "Somerville official calendar proof passed.\n";
