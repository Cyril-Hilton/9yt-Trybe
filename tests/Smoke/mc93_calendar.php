<?php

use App\Services\EventSources\AnnouncedEventNormalizer;
use App\Services\EventSources\ConfiguredEventSources;
use App\Services\EventSources\EventFeedParser;
use App\Services\EventSources\Mc93Calendar;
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
$source = app(ConfiguredEventSources::class)->definition('mc93-bobigny');
$defaults = ['timezone' => 'Europe/Paris', 'country_code' => 'FR', 'venue_name' => 'MC93'];
$image = '/sites/default/files/styles/teaser_event/public/medias/images/2027/01/poster.jpg.webp?itok=AbCd1234';
$programme = '<html><a href="/saison/show-one"><img src="'.$image.'"></a></html>';
$card = static fn (string $date, string $clock, string $printed, string $room, string $path) =>
    '<li class="evenement id-12 futur representation"><div class="heure"><time datetime="'.$date.'T'.$clock.':00Z">'.$printed.'</time></div>'
    .'<div class="titre"><a href="'.$path.'">Show One</a></div><div class="lieu">'.$room.'</div>'
    .'<a class="btn reserver" href="https://billetterie.mc93.com/spectacle?lng=1&amp;id_event=7152">réserver</a></li>';
$calendar = '<html>'.$card('2027-01-15', '20:00', '20h00', 'Nouvelle Salle', '/saison/show-one')
    .$card('2027-01-16', '18:00', '18h00', 'Outside venue', '/saison/show-one')
    .$card('2027-01-17', '19:00', '20h00', 'Nouvelle Salle', '/saison/show-one').'</html>';
$parser = app(EventFeedParser::class);
$rows = $parser->parse(json_encode(['calendar' => $calendar, 'programme' => $programme], JSON_THROW_ON_ERROR),
    'mc93-public', Mc93Calendar::CALENDAR, $defaults);
$assert(count($rows) === 1 && count($parser->reviewIssues()) === 2,
    'Wrong-room or mismatched-clock performances were accepted.');
$assert(($rows[0]['start_date'] ?? null) === '2027-01-15T20:00:00+01:00'
    && ($rows[0]['end_date'] ?? null) === '2027-01-15'
    && ($rows[0]['end_time_to_be_confirmed'] ?? null) === true,
    'The printed local time shifted or an unannounced end time was invented.');
$assert(($rows[0]['source_url'] ?? null) === 'https://www.mc93.com/saison/show-one'
    && ($rows[0]['artwork_url'] ?? null) === 'https://www.mc93.com'.$image,
    'The exact first-party show link or matched programme image was lost.');
$facts = app(AnnouncedEventNormalizer::class)->normalize($rows[0], $source);
$assert(($facts['country_code'] ?? null) === 'FR' && ($facts['city'] ?? null) === 'Bobigny'
    && ($facts['external_ticket_url'] ?? null) === 'https://billetterie.mc93.com/spectacle?lng=1&id_event=7152',
    'The event did not normalize to MC93 or retain the reviewed ticket link.');
$summer = $parser->parse(json_encode(['calendar' => '<html>'.$card('2027-07-15', '20:00', '20h00',
    'Nouvelle Salle', '/saison/show-one').'</html>', 'programme' => $programme], JSON_THROW_ON_ERROR),
    'mc93-public', Mc93Calendar::CALENDAR, $defaults);
$assert(($summer[0]['start_date'] ?? null) === '2027-07-15T20:00:00+02:00',
    'The venue timezone did not apply its summer offset.');
try {
    $parser->parse(json_encode(['calendar' => '<html>'.$card('2027-01-15', '20:00', '20h00',
        'Nouvelle Salle', '/saison/show-one').'</html>', 'programme' => $programme], JSON_THROW_ON_ERROR),
        'mc93-public', 'https://evil.example/calendrier', $defaults);
    $assert(false, 'An off-origin calendar was accepted.');
} catch (RuntimeException $exception) {
    $assert(str_contains($exception->getMessage(), 'MC93 requires'),
        'The off-origin calendar failed for an unrelated reason.');
}
echo 'PASS '.$checks.' MC93 calendar checks'.PHP_EOL;
