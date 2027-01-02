<?php

use App\Services\EventSources\GrandWestCalendar;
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
    if (! $condition) throw new RuntimeException($message);
};
$reject = static function (callable $action, string $message): void {
    try { $action(); } catch (Throwable) { return; }
    throw new RuntimeException($message);
};

config(['cache.default' => 'array']);
$source = [
    'url' => GrandWestCalendar::URL,
    'allowed_hosts' => ['www.suninternational.com'],
    'default_timezone' => 'Africa/Johannesburg',
    'default_country_code' => 'ZA',
    'default_city' => 'Cape Town',
    'default_venue_name' => 'GrandWest',
];
$defaults = ['timezone' => 'Africa/Johannesburg', 'country_code' => 'ZA',
    'city' => 'Cape Town', 'venue_name' => 'GrandWest'];
$image = 'https://media.suninternational.com/media/abc123/reviewed-show.jpg';
$ticket = 'https://www.webtickets.co.za/v2/event.aspx?itemid=1234567890';
$path = '/grandwest/events/reviewed-show';
$object = ['title' => 'Reviewed Show', 'image' => ['url' => $image],
    'cta' => ['href' => $ticket], 'exploreLink' => ['href' => $path.'/'],
    'subheading' => '26 March 2027', 'endDate' => '2027-03-27T00:05:00Z',
    'isCancelled' => false, 'isPostponed' => false, 'isSoldOut' => false];
$html = static function (array $objects, string $cardTitle = 'Reviewed Show',
    string $cardDate = '26 March 2027', string $canonical = GrandWestCalendar::URL)
    use ($path, $image): string {
    $flight = '56:'.json_encode(['events', ['cards' => $objects]], JSON_THROW_ON_ERROR)."\n";
    $push = json_encode([1, $flight], JSON_THROW_ON_ERROR);
    return '<html><head><title>Upcoming GrandWest Events and Entertainment in Cape Town| Western Cape - Sun International</title>'
        .'<link rel="canonical" href="'.$canonical.'"/></head><body>'
        .'<a href="'.$path.'"><div data-testid="molecule-offer-card">'
        .'<img data-testid="atom-image" src="'.$image.'?format=webp&amp;width=320"/>'
        .'<p class="OfferCard_offer-card__title">'.$cardTitle.'</p>'
        .'<p class="OfferCard_offer-card__date">'.$cardDate.'</p>'
        .'</div></a><script>self.__next_f.push('.$push.')</script></body></html>';
};
$body = $html([$object]);
$fetcher = new class($body) extends EventSourceFetcher {
    public array $calls = [];
    public function __construct(private string $body) {}
    public function fetch(array $definition): string
    {
        $this->calls[] = $definition;
        if (($definition['url'] ?? null) !== GrandWestCalendar::URL
            || ($definition['allowed_hosts'] ?? null) !== ['www.suninternational.com']) {
            throw new RuntimeException('GrandWest fetched outside the official calendar.');
        }
        return $this->body;
    }
};
$adapter = app(GrandWestCalendar::class);
$projection = $adapter->fetch($source, $fetcher);
$now = new DateTimeImmutable('2027-01-02', new DateTimeZone('Africa/Johannesburg'));
$rows = $adapter->parse($projection, GrandWestCalendar::URL, $defaults, $now);
$check(count($fetcher->calls) === 1 && count($rows) === 1
    && $rows[0]['id'] === 'grandwest-reviewed-show'
    && $rows[0]['start_date'] === '2027-03-26'
    && $rows[0]['end_date'] === '2027-03-26'
    && $rows[0]['time_to_be_confirmed'] === true
    && $rows[0]['source_url'] === GrandWestCalendar::URL.'/reviewed-show'
    && $rows[0]['external_ticket_url'] === $ticket
    && $rows[0]['artwork_url'] === $image
    && $rows[0]['city'] === 'Cape Town' && $rows[0]['country_code'] === 'ZA',
    'Reviewed GrandWest date, location, booking or artwork was lost.');

$reject(fn () => $adapter->fetch([...$source, 'default_city' => 'Johannesburg'], $fetcher),
    'Unreviewed venue defaults were accepted during fetching.');
$reject(fn () => $adapter->parse($body, 'https://other.example/events', $defaults, $now),
    'Unreviewed origin was accepted.');
$reject(fn () => $adapter->parse($body, GrandWestCalendar::URL, [...$defaults, 'city' => 'Durban'], $now),
    'Unreviewed city was accepted.');
$reject(fn () => $adapter->parse($html([$object], canonical: 'https://other.example/events'),
    GrandWestCalendar::URL, $defaults, $now), 'Another publisher identity was accepted.');
$reject(fn () => $adapter->parse($html([$object], cardDate: '27 March 2027'),
    GrandWestCalendar::URL, $defaults, $now), 'Conflicting rendered date was accepted.');
$reject(fn () => $adapter->parse($html([$object], cardTitle: 'Another Show'),
    GrandWestCalendar::URL, $defaults, $now), 'Conflicting rendered title was accepted.');
$range = [...$object, 'subheading' => '26 to 28 March 2027'];
$reject(fn () => $adapter->parse($html([$range]), GrandWestCalendar::URL, $defaults, $now),
    'Unverified range was converted into a single performance.');
$mixed = $adapter->parse($html([$range, $object]), GrandWestCalendar::URL, $defaults, $now);
$check(count($mixed) === 1 && count($adapter->reviewIssues()) === 1,
    'A range should be held for review while an exact single-date event remains eligible.');
$unsafeTicket = [...$object, 'cta' => ['href' => 'https://www.webtickets.co.za@evil.example/tickets']];
$reject(fn () => $adapter->parse($html([$unsafeTicket]), GrandWestCalendar::URL, $defaults, $now),
    'An unreviewed booking domain was accepted.');
$unsafeArtwork = [...$object, 'image' => ['url' => 'https://other.example/poster.jpg']];
$reject(fn () => $adapter->parse($html([$unsafeArtwork]), GrandWestCalendar::URL, $defaults, $now),
    'Unreviewed event artwork was accepted.');
$otherArtwork = [...$object, 'image' => ['url' => 'https://media.suninternational.com/media/abc123/other-show.jpg']];
$reject(fn () => $adapter->parse($html([$otherArtwork]), GrandWestCalendar::URL, $defaults, $now),
    'Artwork that does not match the public card was accepted.');
$cancelled = [...$object, 'isCancelled' => true];
$reject(fn () => $adapter->parse($html([$cancelled]), GrandWestCalendar::URL, $defaults, $now),
    'Cancelled event was accepted.');
echo "PASS GrandWest first-party date, booking, artwork and venue guards\n";
