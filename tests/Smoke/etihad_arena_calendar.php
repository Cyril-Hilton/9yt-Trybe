<?php

use App\Services\EventSources\AnnouncedEventNormalizer;
use App\Services\EventSources\EtihadArenaCalendar;
use App\Services\EventSources\EventSourceFetcher;
use Illuminate\Contracts\Console\Kernel;

$root = getenv('TRYBE_APP_ROOT') ?: dirname(__DIR__, 2);
require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
config(['cache.default' => 'array']);
$check = static function (bool $good, string $message): void {
    if (! $good) throw new RuntimeException($message);
};
$reject = static function (callable $action, string $message): void {
    try { $action(); } catch (Throwable) { return; }
    throw new RuntimeException($message);
};
$zone = new DateTimeZone('Asia/Dubai');
$date = (new DateTimeImmutable('now', $zone))->modify('+30 days')->format('Y-m-d');
$display = (new DateTimeImmutable($date, $zone))->format('j F Y');
$url = 'https://www.etihadarena.ae/en/event-booking/reviewed-show';
$art = 'https://media.myconnect.ae/-/media/yasconnect/project/ya/events-2027/music/reviewed-show/1200x708.jpg';
$detailState = ['sitecore' => ['route' => ['placeholders' => ['jss-main' => [
    ['fields' => ['data' => ['eventDetail' => [
        'eventId' => 'YBA.EVN555', 'eventName' => 'REVIEWED SHOW', 'returnUrl' => $url,
        'performances' => ['YBA.EVN555.PRF1' => ['date' => $date, 'openTime' => '20:30:00.000Z']],
    ]]]],
]]]]];
$indexState = ['sitecore' => ['route' => ['placeholders' => ['jss-main' => [
    ['componentName' => 'EditorialGrid', 'fields' => ['data' => ['imageDetail' => [
        ['imageTitle' => $display, 'bodyCopy' => 'REVIEWED SHOW',
            'moreLinkButton' => ['href' => '/en/event-booking/reviewed-show'],
            'imageInfo' => ['desktopImage' => ['src' => $art]]],
        ['imageTitle' => '5-6 February 2027', 'bodyCopy' => 'AMBIGUOUS RUN',
            'moreLinkButton' => ['href' => '/en/event-booking/ambiguous-run'],
            'imageInfo' => ['desktopImage' => ['src' => $art]]],
    ]]]]],
]]]]];
$script = static fn (array $data): string => '<script type="application/json" id="__JSS_STATE__">'.json_encode($data).'</script>';
$index = '<html><title>Events | Etihad Arena</title>'.$script($indexState).'</html>';
$ld = ['@type' => 'Event', 'eventStatus' => 'https://schema.org/EventScheduled',
    'eventAttendanceMode' => 'https://schema.org/OfflineEventAttendanceMode',
    'startDate' => $date, 'endDate' => $date,
    'location' => ['name' => 'Etihad Arena', 'address' => ['streetAddress' => 'Yas Island, Abu Dhabi, United Arab Emirates',
        'addressLocality' => 'Abu Dhabi', 'addressCountry' => 'AE']]];
$detail = '<html><script type="application/ld+json">'.json_encode($ld).'</script>'.$script($detailState).'</html>';
$reader = app(EtihadArenaCalendar::class);
$cards = $reader->index($index);
$check(count($cards) === 1 && $cards[0]['url'] === $url && $cards[0]['image'] === $art,
    'The official index must keep only a complete single-day card with its own artwork.');
$check(count($reader->reviewIssues()) === 1, 'An ambiguous multi-day range needs review.');
$rows = $reader->detail($detail, $cards[0]);
$check(count($rows) === 1 && $rows[0]['start_date'] === $date.'T20:30:00+04:00'
    && $rows[0]['venue_name'] === 'Etihad Arena' && $rows[0]['artwork_url'] === $art,
    'Exact performance time, venue or card artwork was lost.');
$fallback = '<link rel="canonical" href="'.$url.'"><meta name="description" content="Reviewed Show at Etihad Arena in Abu Dhabi">'.$script($detailState);
$check(count($reader->detail($fallback, $cards[0])) === 1,
    'An official canonical detail without JSON-LD needs its own venue and performance proof.');
$yearTitle = $detailState;
$yearTitle['sitecore']['route']['placeholders']['jss-main'][0]['fields']['data']['eventDetail']['eventName'] =
    'REVIEWED SHOW '.substr($date, 0, 4);
$check(count($reader->detail('<link rel="canonical" href="'.$url.'"><meta name="description" content="Reviewed Show at Etihad Arena">'.$script($yearTitle), $cards[0])) === 1,
    'An official detail may append the card year without changing event identity.');
$wrongTitle = $detailState;
$wrongTitle['sitecore']['route']['placeholders']['jss-main'][0]['fields']['data']['eventDetail']['eventName'] = 'REVIEWED SHAW';
$reject(fn () => $reader->detail('<link rel="canonical" href="'.$url.'"><meta name="description" content="Reviewed Show at Etihad Arena">'.$script($wrongTitle), $cards[0]),
    'A near-miss event title was accepted.');
$reject(fn () => $reader->detail(str_replace('Etihad Arena', 'Other Venue', $fallback), $cards[0]),
    'A canonical detail for another venue was accepted.');
$bad = $ld;
$bad['location']['address']['addressCountry'] = 'QA';
$reject(fn () => $reader->detail('<script type="application/ld+json">'.json_encode($bad).'</script>'.$script($detailState), $cards[0]),
    'A structured event in another country was accepted.');
$wrongDate = $detailState;
$wrongDate['sitecore']['route']['placeholders']['jss-main'][0]['fields']['data']['eventDetail']['performances']['YBA.EVN555.PRF1']['date'] =
    (new DateTimeImmutable($date, $zone))->modify('+1 day')->format('Y-m-d');
$reject(fn () => $reader->detail('<link rel="canonical" href="'.$url.'"><meta name="description" content="Reviewed Show at Etihad Arena">'.$script($wrongDate), $cards[0]),
    'A performance date conflicting with its calendar card was accepted.');
$missingTime = $detailState;
$missingTime['sitecore']['route']['placeholders']['jss-main'][0]['fields']['data']['eventDetail']['performances']['YBA.EVN555.PRF1']['openTime'] = '';
$reject(fn () => $reader->detail('<link rel="canonical" href="'.$url.'"><meta name="description" content="Reviewed Show at Etihad Arena">'.$script($missingTime), $cards[0]),
    'A performance without an exact published time was accepted.');
$source = ['url' => EtihadArenaCalendar::URL, 'allowed_hosts' => ['www.etihadarena.ae'],
    'default_timezone' => 'Asia/Dubai', 'default_country_code' => 'AE',
    'default_city' => 'Abu Dhabi', 'default_venue_name' => 'Etihad Arena',
    'artwork_hosts' => ['media.myconnect.ae'], 'ticket_hosts' => ['www.etihadarena.ae']];
$fetcher = new class($index, $detail, $url) extends EventSourceFetcher {
    public array $requests = [];
    public function __construct(private string $index, private string $detail, private string $detailUrl) {}
    public function fetch(array $definition): string {
        $this->requests[] = $definition['url'];
        return match ($definition['url']) {
            EtihadArenaCalendar::URL => $this->index,
            $this->detailUrl => $this->detail,
            default => throw new RuntimeException('Unreviewed Etihad Arena path requested.'),
        };
    }
};
$projection = $reader->fetch($source + ['_dry_run' => true, '_timeout' => 15], $fetcher);
$parsed = $reader->parse($projection, EtihadArenaCalendar::URL,
    ['timezone' => 'Asia/Dubai', 'country_code' => 'AE', 'city' => 'Abu Dhabi', 'venue_name' => 'Etihad Arena']);
$check(count($parsed) === 1 && $fetcher->requests === [EtihadArenaCalendar::URL, $url],
    'The bounded adapter fetched an unreviewed path or lost the event.');
$facts = app(AnnouncedEventNormalizer::class)->normalize($parsed[0], $source);
$check($facts['country_code'] === 'AE' && $facts['artwork_url'] === $art,
    'The shared normalizer lost the official country or event-specific poster.');
echo "PASS Etihad Arena official calendar and strict detail proof\n";
