<?php

use App\Services\EventSources\AnnouncedEventNormalizer;
use App\Services\EventSources\ConfiguredEventSources;
use App\Services\EventSources\EventFeedParser;
use App\Services\EventSources\TheaterPhoenixCalendar;
use Illuminate\Contracts\Console\Kernel;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
set_exception_handler(static function (Throwable $error): void {
    fwrite(STDERR, 'FAIL '.$error->getMessage()."\n");
    exit(1);
});
$check = static function (bool $condition, string $message): void {
    if (! $condition) {
        throw new RuntimeException($message);
    }
};
$source = app(ConfiguredEventSources::class)->definition('theater-phoenix-linz-official');
$defaults = ['timezone' => $source['default_timezone'], 'country_code' => $source['default_country_code'],
    'venue_name' => $source['default_venue_name'], 'allowed_hosts' => $source['allowed_hosts']];
$year = now()->addYear()->year;
$entry = static fn (string $slug, string $day, string $time, string $title, string $room) =>
    '<div rel="/termine/'.$slug.'_'.$year.'-02-'.$day.'_'.str_replace(':', '-', $time).'" class="terminlink">'
    .'<div class="terminetitel">'.$title.'</div><span class="ort">'.$room.'</span><span class="zeit">'.$time.' Uhr</span></div>';
$detail = static fn (string $slug, string $day, string $time, string $title, string $room, string $image) =>
    '<div class="termininfo" slug="'.$slug.'_'.$year.'-02-'.$day.'_'.str_replace(':', '-', $time).'">'
    .'<div class="row termindetaildatumzeit"><div>'.$day.'.02.'.$year.'</div><div>'.$time.' Uhr<br>'.$room.'</div></div>'
    .'<h1 class="termindetail">'.$title.'</h1><div class="termindetailbeschreibung"><img src="'.$image.'"></div></div>';
$body = '<html>'.$entry('show-one', '04', '19:30', 'First Performance', 'Phönix:Saal')
    .$entry('show-two', '05', '20:00', 'Second Performance', 'Phönix:Studio')
    .$detail('show-one', '04', '19:30', 'First Performance', 'Phönix:Saal', '/static/titelbildquadrat/101_first-show.png')
    .$detail('show-two', '05', '20:00', 'Second Performance', 'Phönix:Studio', '/static/titelbildquadrat/102_second-show.jpg').'</html>';
$parser = app(EventFeedParser::class);
$rows = $parser->parse($body, 'phoenix-public', TheaterPhoenixCalendar::INDEX, $defaults);
$check(count($rows) === 2 && $rows[0]['id'] !== $rows[1]['id'], 'The official schedule did not yield two distinct performances.');
$check($rows[0]['artwork_url'] === 'https://www.theater-phoenix.at/static/titelbildquadrat/101_first-show.png',
    'The specific publisher artwork was not retained.');
$normalized = app(AnnouncedEventNormalizer::class)->normalize($rows[0], $source);
$check($normalized['end_time_to_be_confirmed'] === true && $normalized['time_to_be_confirmed'] === false,
    'The source fabricated an end time or lost its announced start time.');
$bad = str_replace('Second Performance</h1>', 'Different Performance</h1>', $body);
$rows = $parser->parse($bad, 'phoenix-public', TheaterPhoenixCalendar::INDEX, $defaults);
$check(count($rows) === 1 && $parser->reviewIssues() !== [], 'A conflicting detail title was published.');
$bad = str_replace('Phönix:Studio', 'Another Hall', $body);
$rows = $parser->parse($bad, 'phoenix-public', TheaterPhoenixCalendar::INDEX, $defaults);
$check(count($rows) === 1 && $parser->reviewIssues() !== [], 'An unverified performance room was published.');
$bad = str_replace('/static/titelbildquadrat/102_second-show.jpg', '/static/logo.png', $body);
$rows = $parser->parse($bad, 'phoenix-public', TheaterPhoenixCalendar::INDEX, $defaults);
$check(count($rows) === 1 && $parser->reviewIssues() !== [], 'Generic artwork passed the event-specific image gate.');
echo "PASS 6 official performance, artwork, detail-match and unknown-end checks.\n";
