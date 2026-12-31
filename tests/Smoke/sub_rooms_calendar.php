<?php

use App\Services\EventSources\ConfiguredEventSources;
use App\Services\EventSources\EventFeedParser;
use App\Services\EventSources\EventSourceFetcher;
use App\Services\EventSources\SubRoomsCalendar;
use App\Services\EventSources\VerifiedVenueIdentity;
use Illuminate\Contracts\Console\Kernel;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$sources = app(ConfiguredEventSources::class);
$definition = $sources->definition('sub-rooms-stroud-official');
if (! $sources->model('sub-rooms-stroud-official', false)->canAutoPublish()) {
    throw new RuntimeException('The independently verified Stroud source is not ready for publication.');
}
$definition['_dry_run'] = true;
$defaults = [
    'timezone' => $definition['default_timezone'], 'country_code' => $definition['default_country_code'],
    'city' => $definition['default_city'], 'venue_name' => $definition['default_venue_name'],
    'allowed_hosts' => $definition['allowed_hosts'], 'verified_venue_identity' => $definition['verified_venue_identity'],
];
$zone = new DateTimeZone('Europe/London');
$first = (new DateTimeImmutable('today', $zone))->modify('+8 days')->setTime(19, 0);
$second = $first->modify('+1 day');
$card = static function (DateTimeImmutable $date, string $title, string $slug, string $class): string {
    $image = '/media/reviewed/'.rawurlencode($slug).'.jpg?width=792&amp;height=792&amp;quality=85';

    return '<div class="grid__item grid__sizer '.$class.'" data-date="'.$date->format('Y-m-d').'">'
        .'<div class="card"><a href="/whats-on/'.$slug.'/" class="card__image"><picture>'
        .'<img src="'.$image.'" alt="'.$title.'"></picture></a>'
        .'<div class="card__content"><a href="/whats-on/'.$slug.'/" class="card__date">'
        .$date->format('D d M Y').' <span>-</span> '.$date->format('H:i').'</a>'
        .'<a href="/whats-on/'.$slug.'/" class="card__title">'.$title.'</a></div></div></div>';
};
$html = '<html><head><title>What\'s On | The Sub Rooms | Stroud</title></head><body>'
    .$card($first, 'Reviewed Show', 'reviewed-show', 'stroud-sub-rooms')
    .$card($second, 'Paella Night', 'paella-night', 'central-bar-kitchen')
    .$card($second, 'Offsite Show', 'offsite-show', 'another-venue')
    .'<footer><address>The Subscription Rooms<br>George St, Stroud<br>GL5 1AE</address></footer></body></html>';
$fetcher = new class($html) extends EventSourceFetcher {
    public function __construct(private string $html) {}
    public function fetch(array $definition): string
    {
        if ($definition['url'] !== SubRoomsCalendar::URL) throw new RuntimeException('Unreviewed URL fetched.');

        return $this->html;
    }
};
$reader = app(SubRoomsCalendar::class);
$body = $reader->fetch($definition, $fetcher);
$rows = app(EventFeedParser::class)->parse($body, 'sub-rooms-public', SubRoomsCalendar::URL, $defaults);
if (count($rows) !== 2 || $rows[0]['start_date'] !== $first->format(DATE_ATOM)
    || $rows[1]['start_date'] !== $second->format(DATE_ATOM)
    || $rows[0]['venue_name'] !== 'The Sub Rooms'
    || $rows[1]['venue_name'] !== 'Central Bar & Kitchen, The Sub Rooms'
    || ! str_contains($rows[0]['artwork_url'], '/media/reviewed/reviewed-show.jpg')
    || $rows[0]['country_code'] !== 'GB') {
    throw new RuntimeException('A Sub Rooms date, room, artwork or offsite hold failed.');
}
foreach ($rows as $row) {
    app(VerifiedVenueIdentity::class)->bind($row, $definition);
}
$forged = json_decode($body, true, 32, JSON_THROW_ON_ERROR);
$forged['events'][0]['city'] = 'Bath';
try {
    $reader->parse(json_encode($forged, JSON_THROW_ON_ERROR), SubRoomsCalendar::URL, $defaults);
    throw new RuntimeException('A forged city was accepted.');
} catch (RuntimeException $error) {
    if ($error->getMessage() === 'A forged city was accepted.') throw $error;
}
$badFetcher = new class(str_replace('George St', 'another street', $html)) extends EventSourceFetcher {
    public function __construct(private string $html) {}
    public function fetch(array $definition): string { return $this->html; }
};
try {
    $reader->fetch($definition, $badFetcher);
    throw new RuntimeException('A changed publisher address was accepted.');
} catch (RuntimeException $error) {
    if ($error->getMessage() === 'A changed publisher address was accepted.') throw $error;
}
echo "PASS Sub Rooms: exact dated venue cards, named rooms, artwork and offsite hold.\n";
