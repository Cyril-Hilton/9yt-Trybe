<?php

use App\Services\EventSources\ConfiguredEventSources;
use App\Services\EventSources\EventFeedParser;
use App\Services\EventSources\EventSourceFetcher;
use App\Services\EventSources\TanglewoodCalendar;
use Illuminate\Contracts\Console\Kernel;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$definition = app(ConfiguredEventSources::class)->definition('tanglewood-bso-official');
if (! app(ConfiguredEventSources::class)->model('tanglewood-bso-official', false)->canAutoPublish()) {
    throw new RuntimeException('The independently verified source is not ready for publication.');
}
$definition['_dry_run'] = true;
$defaults = ['timezone' => $definition['default_timezone'], 'country_code' => $definition['default_country_code'],
    'city' => $definition['default_city'], 'venue_name' => $definition['default_venue_name'],
    'allowed_hosts' => $definition['allowed_hosts'], 'verified_venue_identity' => $definition['verified_venue_identity']];
$zone = new DateTimeZone('America/New_York');
$date = (new DateTimeImmutable('today', $zone))->modify('+8 days')->setTime(19, 0);
$other = $date->modify('+1 day');
$url = 'https://www.bso.org/events/reviewed-show?performance='.$date->format('Y-m-d-H:i');
$otherUrl = 'https://www.bso.org/events/second-show?performance='.$other->format('Y-m-d-H:i');
$offsiteUrl = 'https://www.bso.org/events/offsite-show?performance='.$date->format('Y-m-d-H:i');
$poster = 'https://cdn.bso.org/uploads/reviewed-show.jpg?width=1200';
$card = static fn ($url, $title, $when, $venueUrl, $venueName, $image) =>
    '<article class="event-tease tanglewood default"><a class="event-tease__link" href="'.$url.'">'
    .'<img class="lazy-img" data-src="'.$image.'"></a><h2 class="event-tease__headline">'.$title.'</h2>'
    .'<p class="event-tease__info"><span>'.$when->format('M j, Y - g:ia').'</span></p>'
    .'<p class="event-tease__info themed"><span><a href="'.$venueUrl.'">'.$venueName.'</a>, Lenox/Stockbridge, MA</span></p></article>';
$studioUrl = 'https://www.bso.org/venues/studio-e';
$shedUrl = 'https://www.bso.org/venues/koussevitzky-music-shed';
$firstPage = '<title>BSO | Tanglewood Events</title>'
    .$card($url, 'Reviewed Show', $date, $studioUrl, 'Studio E, Linde Center for Music and Learning', $poster)
    .$card($offsiteUrl, 'Offsite Show', $date, 'https://www.bso.org/venues/symphony-hall', 'Symphony Hall', $poster)
    .'<a data-paginate="next" href="'.TanglewoodCalendar::URL.'/p2">Next</a>';
$lastPage = '<title>BSO | Tanglewood Events</title>'
    .$card($otherUrl, 'Second Show', $other, $shedUrl, 'Koussevitzky Music Shed',
        'https://cdn.bso.org/uploads/second-show.jpg?width=1200');
$address = '<title>BSO | Getting to Tanglewood</title><body>'
    .'<h2>Tanglewood Main Campus</h2><p>297 West St. Lenox, MA 01240</p>'
    .'<h2>Linde Center for Music and Learning</h2><p>3 W Hawthorne Rd Lenox, MA 01240</p></body>';
$fetcher = new class($address, $firstPage, $lastPage) extends EventSourceFetcher {
    public function __construct(private string $address, private string $firstPage, private string $lastPage) {}
    public function fetch(array $definition): string
    {
        return match ($definition['url']) {
            'https://www.bso.org/tanglewood/visit/getting-to-tanglewood' => $this->address,
            TanglewoodCalendar::URL => $this->firstPage,
            TanglewoodCalendar::URL.'/p2' => $this->lastPage,
            default => throw new RuntimeException('Unreviewed URL fetched.'),
        };
    }
};
$reader = app(TanglewoodCalendar::class);
$body = $reader->fetch($definition, $fetcher);
$rows = app(EventFeedParser::class)->parse($body, 'tanglewood-public', TanglewoodCalendar::URL, $defaults);
if (count($rows) !== 2 || $rows[0]['start_date'] !== $date->format(DATE_ATOM)
    || $rows[1]['start_date'] !== $other->format(DATE_ATOM)
    || $rows[0]['artwork_url'] !== $poster || $rows[0]['venue_name'] !== 'Studio E, Linde Center for Music and Learning'
    || $rows[1]['venue_name'] !== 'Koussevitzky Music Shed' || $rows[0]['country_code'] !== 'US') {
    throw new RuntimeException('A Tanglewood date, room, specific image, or offsite hold failed.');
}
$forged = json_decode($body, true, 24, JSON_THROW_ON_ERROR);
$forged['events'][0]['city'] = 'Boston';
try {
    $reader->parse(json_encode($forged, JSON_THROW_ON_ERROR), TanglewoodCalendar::URL, $defaults);
    throw new RuntimeException('A forged city was accepted.');
} catch (RuntimeException $error) {
    if ($error->getMessage() === 'A forged city was accepted.') throw $error;
}
$badAddress = str_replace('297 West St.', 'another street', $address);
$badFetcher = new class($badAddress) extends EventSourceFetcher {
    public function __construct(private string $address) {}
    public function fetch(array $definition): string { return $this->address; }
};
try {
    $reader->fetch($definition, $badFetcher);
    throw new RuntimeException('A changed BSO address was accepted.');
} catch (RuntimeException $error) {
    if ($error->getMessage() === 'A changed BSO address was accepted.') throw $error;
}
echo "PASS Tanglewood: exact dated BSO performances, two campus rooms, artwork and offsite hold.\n";
