<?php

require_once getenv('TRYBE_TEST_CLASS') ?: dirname(__DIR__, 2).'/app/Services/EventSources/BridgeworksCalendar.php';
require_once getenv('TRYBE_TEST_ROOT')
    ? rtrim(getenv('TRYBE_TEST_ROOT'), '/').'/vendor/autoload.php'
    : dirname(__DIR__, 2).'/vendor/autoload.php';

use App\Services\EventSources\BridgeworksCalendar;

$future = (new DateTimeImmutable('now', new DateTimeZone('America/Toronto')))->modify('+15 days');
$date = strtoupper($future->format('D M j, Y'));
$art = 'https://images.squarespace-cdn.com/content/v1/5fbd51ab8216760f3dffbabe/a064e4eb-6786-470b-b0a8-182f24a8c0c7/';
$card = static function (string $title, string $hours, string $image = 'show-poster.jpg', string $ticket = 'https://events.humanitix.com/show') use ($date, $art): string {
    return '<div class="fluid-engine"><div class="fe-block"><img data-src="'.$art.$image.'"></div>'
        .'<div class="fe-block"><h4>'.$title.'</h4><p>'.$date.' • '.$hours.'</p><a href="'.$ticket.'">Tickets</a></div></div>';
};
$source = ['allowed_hosts' => ['bridgeworks.ca'], 'timezone' => 'America/Toronto', 'country_code' => 'CA'];
$parser = new BridgeworksCalendar;
$rows = $parser->parse($card('A Real Show', '7PM DOOR, 8PM SHOW')
    .$card('Door Only', '7PM DOOR')
    .$card('Wrong Poster', '8PM SHOW', 'https://unrelated.example.com/show.jpg')
    .$card('Short Link', '8PM SHOW', 'short-link-poster.jpg', 'https://bit.ly/example'),
    BridgeworksCalendar::URL, $source);
if (count($rows) !== 2 || count($parser->reviewIssues()) !== 2
    || $rows[0]['title'] !== 'A Real Show' || ! str_contains($rows[0]['start_date'], 'T20:00:00')
    || $rows[0]['external_ticket_url'] !== 'https://events.humanitix.com/show'
    || isset($rows[1]['external_ticket_url']) || $rows[1]['title'] !== 'Short Link') {
    throw new RuntimeException('A Bridgeworks card was accepted, rejected or dated incorrectly.');
}
$changedOriginHeld = false;
try {
    $parser->parse($card('A Real Show', '8PM SHOW'), 'https://unrelated.example.com/', $source);
} catch (RuntimeException) {
    $changedOriginHeld = true;
}
if (! $changedOriginHeld) {
    throw new RuntimeException('A changed calendar origin was accepted.');
}
echo "Bridgeworks official calendar proof passed.\n";
