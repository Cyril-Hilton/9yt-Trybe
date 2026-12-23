<?php

use App\Services\EventSources\AnnouncedEventNormalizer;
use App\Services\EventSources\ConfiguredEventSources;
use App\Services\EventSources\EventFeedParser;
use App\Services\EventSources\ZalgirioArenaCalendar;
use Illuminate\Contracts\Console\Kernel;

$root = getenv('TRYBE_APP_ROOT') ?: dirname(__DIR__, 2);
require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$checks = 0;
$assert = static function (bool $condition, string $message) use (&$checks): void {
    $checks++;
    if (! $condition) {
        throw new RuntimeException($message);
    }
};
$source = app(ConfiguredEventSources::class)->definition('zalgirio-arena');
$parserDefaults = [
    'timezone' => $source['default_timezone'],
    'country_code' => $source['default_country_code'],
    'venue_name' => $source['default_venue_name'],
    'ticket_hosts' => $source['ticket_hosts'],
];
$card = static fn (string $venue, string $date, string $time, string $title, string $ticket) =>
    '<div class="events_item w-dyn-item"><div class="event-list_image-wrap">'
    .'<img src="https://imagedelivery.net/XA8NPp694J5WvP7tYiakgA/d7700f59-ded9-4ee1-051a-5bea7ff16a00/w=800"></div>'
    .'<p fs-cmsfilter-field="date">'.$date.'</p><p fs-cmsfilter-field="time">'.$time.'</p>'
    .'<p fs-cmsfilter-field="location">'.$venue.'</p><p fs-cmsfilter-field="name">'.$title.'</p>'
    .'<a href="'.$ticket.'"><div>Pirkti bilietą</div></a></div>';
$html = '<html><body>'.$card('Žalgirio arena', '2027-01-07', '19:44',
    'Kauno Žalgiris – Paris Basketball', 'https://zalgiris.koobin.com/zalgiris-paris-basketball-2027-01-07')
    .$card('Another venue', '2027-01-08', '20:00', 'Other show', 'https://evil.example/ticket')
    .'<a class="w-pagination-next" href="?b9c41bb1_page=2">Next</a></body></html>';
$parser = app(EventFeedParser::class);
$rows = $parser->parse($html, 'zalgirio-webflow', ZalgirioArenaCalendar::INDEX, $parserDefaults);
$assert(count($rows) === 1 && count($parser->reviewIssues()) === 1,
    'A card at another venue was imported or a valid arena card was lost.');
$assert($parser->nextPageUrls() === [ZalgirioArenaCalendar::INDEX.'?b9c41bb1_page=2'],
    'The bounded official pagination link was not discovered.');
$assert(($rows[0]['start_date'] ?? null) === '2027-01-07T19:44:00+02:00'
    && ($rows[0]['end_date'] ?? null) === '2027-01-07'
    && ($rows[0]['end_time_to_be_confirmed'] ?? null) === true,
    'The printed local clock was shifted or an unannounced end time was invented.');
$assert(($rows[0]['external_ticket_url'] ?? null) === 'https://zalgiris.koobin.com/zalgiris-paris-basketball-2027-01-07'
    && str_starts_with((string) ($rows[0]['artwork_url'] ?? ''), 'https://imagedelivery.net/'),
    'The reviewed ticket or venue artwork was lost.');
$facts = app(AnnouncedEventNormalizer::class)->normalize($rows[0], $source);
$assert(($facts['country_code'] ?? null) === 'LT' && ($facts['city'] ?? null) === 'Kaunas',
    'The arena announcement did not normalize to its independently verified venue.');
$pageTwo = $parser->parse('<html><body>'.$card('Žalgirio arena', '2027-02-17', '20:00',
    'Next arena show', 'https://evil.example/ticket').'</body></html>',
    'zalgirio-webflow', ZalgirioArenaCalendar::INDEX.'?b9c41bb1_page=2', $parserDefaults);
$assert(count($pageTwo) === 1 && $pageTwo[0]['external_ticket_url'] === null
    && $parser->nextPageUrls() === [], 'An unknown booking host was accepted or pagination leaked between pages.');
try {
    $parser->parse('<html><body>'.$card('Žalgirio arena', '2027-02-17', '20:00', 'Show', '')
        .'<a class="w-pagination-next" href="https://evil.example/events">Next</a></body></html>',
        'zalgirio-webflow', ZalgirioArenaCalendar::INDEX, $parserDefaults);
    $assert(false, 'An off-origin next page was accepted.');
} catch (RuntimeException $exception) {
    $assert(str_contains($exception->getMessage(), 'pagination changed'),
        'An off-origin next page failed for an unrelated reason.');
}
echo 'PASS '.$checks.' Žalgirio arena calendar checks'.PHP_EOL;
