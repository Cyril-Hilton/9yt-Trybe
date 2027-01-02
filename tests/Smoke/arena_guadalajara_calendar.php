<?php

use App\Services\EventSources\ArenaGuadalajaraCalendar;
use App\Services\EventSources\AnnouncedEventNormalizer;
use App\Services\EventSources\ConfiguredEventSources;
use App\Services\EventSources\EventFeedParser;
use App\Services\EventSources\EventSourceFetcher;
use Illuminate\Contracts\Console\Kernel;

$root = getenv('TRYBE_APP_ROOT') ?: dirname(__DIR__, 2);
require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
set_exception_handler(static function (Throwable $error): void {
    fwrite(STDERR, 'FAIL '.get_class($error).': '.$error->getMessage()."\n");
    exit(1);
});
$check = static function (bool $condition, string $message): void {
    if (! $condition) {
        throw new RuntimeException($message);
    }
};
$reject = static function (callable $action, string $message): void {
    try {
        $action();
    } catch (Throwable) {
        return;
    }
    throw new RuntimeException($message);
};
config(['cache.default' => 'array']);
$source = app(ConfiguredEventSources::class)->definition('arena-guadalajara-official');
$check(($source['enabled'] ?? null) === true && ($source['fetch_enabled'] ?? null) === true,
    'The source should be enabled after its successful live read-only refresh.');
$zone = new DateTimeZone('America/Mexico_City');
$now = new DateTimeImmutable('now', $zone);
$first = $now->modify('+30 days')->setTime(21, 0);
$second = $now->modify('+31 days')->setTime(21, 0);
$artHttp = 'http://admin.arenamonterrey.warelan.com/uploads/event/square_banner/957/REVIEWED_SHOW.webp?v=12';
$artHttps = str_replace('http://', 'https://', $artHttp);
$site = '<html><head><title>Arena Guadalajara</title></head><body><footer>'
    .'Perif. Nte. Ricardo Flores Magón Ote. 401, El Verde (Planetario),<br/>44395, Guadalajara, Jal.'
    .'</footer></body></html>';
$ticket = 'https://www.superboletos.com/landing-evento/kVgUr8rX3x6TamsZXtB7uQ';
$date = static fn (int $id, DateTimeImmutable $start, int $location = 3, bool $hidden = false): array => [
    'id' => $id, 'event_id' => 957, 'location_id' => $location,
    'date' => $start->format(DATE_ATOM), 'hide_time' => $hidden,
    'link_to_tickets' => $ticket,
];
$group = ['id' => 957, 'active' => true, 'title' => 'Reviewed Arena Show',
    'location_id' => null, 'square_banner_aws' => $artHttp,
    'event_dates' => [$date(1385, $first), $date(1386, $second, hidden: true),
        $date(1387, $first, location: 2)]];
$badGroup = ['id' => 958, 'active' => true, 'title' => 'Wrong Arena',
    'location_id' => 2, 'event_dates' => [$date(1390, $first)]];
$canvas = imagecreatetruecolor(300, 300);
ob_start();
imagewebp($canvas);
$raster = ob_get_clean();
imagedestroy($canvas);
$fetcher = new class($site, [$group, $badGroup], $artHttps, $raster) extends EventSourceFetcher {
    public array $calls = [];

    public function __construct(private string $site, private array $groups,
        private string $image, private string $raster) {}

    public function fetch(array $definition): string
    {
        $url = $definition['url'];
        $this->calls[] = $url;
        if ($url === ArenaGuadalajaraCalendar::URL) {
            return $this->site;
        }
        if ($url === $this->image) {
            return $this->raster;
        }
        if (str_starts_with($url, 'https://api.arenamonterrey.warelan.com/next_events?')
            && str_contains($url, '&location=3&')) {
            return json_encode(str_contains($url, 'page=1&') ? $this->groups : [], JSON_THROW_ON_ERROR);
        }
        throw new RuntimeException('Unexpected calendar or non-HTTPS artwork request.');
    }
};
$adapter = app(ArenaGuadalajaraCalendar::class);
$projection = $adapter->fetch($source, $fetcher);
$defaults = ['timezone' => 'America/Mexico_City', 'country_code' => 'MX',
    'city' => 'Guadalajara', 'venue_name' => 'Arena Guadalajara'];
$rows = $adapter->parse($projection, ArenaGuadalajaraCalendar::URL, $defaults, $now);
$check(count($rows) === 2 && $rows[0]['id'] === 'arena-guadalajara-957-1385'
    && $rows[1]['id'] === 'arena-guadalajara-957-1386'
    && $rows[0]['artwork_url'] === $artHttps && $rows[0]['external_ticket_url'] === $ticket
    && $rows[1]['time_to_be_confirmed'] === true,
    'The pinned location, date-specific IDs, booking URL or verified HTTPS artwork was lost.');
$check(count($fetcher->calls) === 4 && ! in_array($artHttp, $fetcher->calls, true),
    'The calendar fetched an unreviewed path or used an HTTP image.');
$parsed = app(EventFeedParser::class)->parse($projection, 'arena-guadalajara-public', ArenaGuadalajaraCalendar::URL, $defaults);
$check(count($parsed) === 2, 'The normal source parser lost complete official sessions.');
$facts = app(AnnouncedEventNormalizer::class)->normalize($rows[0], $source);
$check($facts['country_code'] === 'MX' && $facts['city'] === 'Guadalajara'
    && $facts['artwork_url'] === $artHttps && $facts['external_ticket_url'] === $ticket
    && $facts['end_time_to_be_confirmed'] === true,
    'Shared publication normalization lost reviewed Guadalajara event facts.');
$payload = json_decode($projection, true, 32, JSON_THROW_ON_ERROR);
$wrongLocation = $payload;
$wrongLocation['groups'][0]['event_dates'][0]['location_id'] = 2;
$wrongLocation['groups'][0]['event_dates'][1]['location_id'] = 2;
$reject(fn () => $adapter->parse(json_encode($wrongLocation), ArenaGuadalajaraCalendar::URL, $defaults, $now),
    'Another arena location was accepted as Guadalajara.');
$badTicket = $payload;
foreach ($badTicket['groups'][0]['event_dates'] as &$item) {
    $item['link_to_tickets'] = 'https://untrusted.example/tickets';
}
unset($item);
$reject(fn () => $adapter->parse(json_encode($badTicket), ArenaGuadalajaraCalendar::URL, $defaults, $now),
    'An unreviewed ticket seller was accepted.');
$badImage = $payload;
$badImage['approved_images'] = [];
$imageHeld = $adapter->parse(json_encode($badImage), ArenaGuadalajaraCalendar::URL, $defaults, $now);
$check($imageHeld[0]['artwork_url'] === null && count($imageHeld) === 2,
    'An unprobed HTTP image was shown or a valid event was dropped.');
$reject(fn () => $adapter->parse($projection, 'https://other.example/cartelera', $defaults, $now),
    'An unreviewed calendar origin was accepted.');
$reject(fn () => $adapter->parse($projection, ArenaGuadalajaraCalendar::URL,
    [...$defaults, 'city' => 'Monterrey'], $now), 'An unreviewed venue default was accepted.');
$empty = new class($site) extends EventSourceFetcher {
    public function __construct(private string $site) {}
    public function fetch(array $definition): string
    {
        return $definition['url'] === ArenaGuadalajaraCalendar::URL ? $this->site : '[]';
    }
};
$reject(fn () => $adapter->fetch($source, $empty), 'An empty API page counted as a successful calendar.');
$neverEnds = new class($site, $group) extends EventSourceFetcher {
    public function __construct(private string $site, private array $group) {}
    public function fetch(array $definition): string
    {
        return $definition['url'] === ArenaGuadalajaraCalendar::URL ? $this->site : json_encode([$this->group]);
    }
};
$reject(fn () => $adapter->fetch($source, $neverEnds), 'Unbounded pagination was silently truncated.');
echo "PASS Arena Guadalajara pinned official calendar, HTTPS artwork and session guards\n";
