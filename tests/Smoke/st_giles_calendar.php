<?php

require_once getenv('TRYBE_TEST_ROOT')
    ? rtrim(getenv('TRYBE_TEST_ROOT'), '/').'/vendor/autoload.php'
    : dirname(__DIR__, 2).'/vendor/autoload.php';
require_once getenv('TRYBE_TEST_CLASS') ?: dirname(__DIR__, 2).'/app/Services/EventSources/StGilesCalendar.php';

use App\Services\EventSources\StGilesCalendar;

$date = (new DateTimeImmutable('now', new DateTimeZone('Europe/London')))->modify('+14 days')->format('Y-m-d');
$card = static fn (string $title, string $path, string $image, string $time) =>
    '<article class="eventlist-event eventlist-event--upcoming">'
    .'<a class="eventlist-column-thumbnail"><img data-src="'.$image.'"></a>'
    .'<h1 class="eventlist-title"><a href="'.$path.'">'.$title.'</a></h1>'
    .'<time class="event-date" datetime="'.$date.'">'.$date.'</time>'
    .'<time class="event-time-localized-start">'.$time.'</time>'
    .'<time class="event-time-localized-end">20:30</time>'
    .'</article>';
$image = 'https://images.squarespace-cdn.com/content/v1/627bb98b7503e23c3b14b190/123456789/concert-poster.jpg';
$body = '<html><body><h2>EVENTS in St Giles’ Cathedral</h2><p>EH1 1RE</p>'
    .$card('Candlelit Concert', '/events/candlelit-concert', $image, '19:00')
    .$card('Cathedral Carol Service', '/events/carol-service', $image, '18:00')
    .$card('Evening Concert', 'https://elsewhere.example/event', $image, '18:00')
    .'</body></html>';
$source = ['allowed_hosts' => ['www.stgilescathedral.org.uk'], 'timezone' => 'Europe/London',
    'country_code' => 'GB', 'verified_venue_identity' => ['name' => 'St Giles Cathedral']];
$parser = new StGilesCalendar;
$rows = $parser->parse($body, StGilesCalendar::URL, $source);
if (count($rows) !== 1 || $rows[0]['title'] !== 'Candlelit Concert'
    || $rows[0]['venue_name'] !== 'St Giles Cathedral'
    || $rows[0]['external_ticket_url'] !== null || count($parser->reviewIssues()) !== 1) {
    throw new RuntimeException('The St Giles calendar admitted an unsafe, non-entertainment or incomplete card.');
}
$originHeld = false;
try {
    $parser->parse($body, 'https://elsewhere.example/events/', $source);
} catch (RuntimeException) {
    $originHeld = true;
}
if (! $originHeld) throw new RuntimeException('A changed publisher origin was accepted.');
echo "St Giles official concert calendar proof passed.\n";
