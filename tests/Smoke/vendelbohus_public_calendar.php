<?php

use App\Services\EventSources\EventSourceFetcher;
use App\Services\EventSources\SourceUrlPolicy;
use App\Services\EventSources\VendelbohusPublicCalendar;
use Illuminate\Contracts\Console\Kernel;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$year = (int) date('Y') + 1;
$first = new DateTimeImmutable($year.'-07-17 19:30:00', new DateTimeZone('Europe/Copenhagen'));
$show = 'https://vendelbohus.dk/det-sker/events/summer-show/';
$other = 'https://vendelbohus.dk/det-sker/events/other-show/';
$cards = [
    ['id' => 1, 'name' => 'Summer Show', 'eventDate' => $first->format('Y-m-d').'T00:00:00',
        'kategori' => 'Musik', 'route' => ['path' => '/det-sker/events/summer-show/'],
        'billede' => [['url' => '/media/abc123/summer-show.jpg']]],
    ['id' => 2, 'name' => 'Other Show', 'eventDate' => $first->format('Y-m-d').'T00:00:00',
        'kategori' => 'Comedy', 'route' => ['path' => '/det-sker/events/other-show/'],
        'billede' => [['url' => '/media/abc123/other-show.jpg']]],
];
$index = '<script>window.__EVENTS__ = '.json_encode($cards, JSON_THROW_ON_ERROR).';</script>';
$detail = '<div id="eventTopImage"><img src="/media/abc123/summer-show.jpg?width=700"></div>'
    .'<div id="eventTopContent"><h1>Summer Show</h1><strong id="eventTopContentDate">17. juli '.$year.' kl. 19:30</strong></div>';
$fake = new class($index, $show, $detail, $other) extends EventSourceFetcher {
    public function __construct(private string $index, private string $show, private string $detail, private string $other) {}

    public function fetch(array $definition): string
    {
        return match ($definition['url']) {
            VendelbohusPublicCalendar::URL => $this->index,
            $this->show => $this->detail,
            $this->other => '<h1>Wrong title</h1>',
            default => throw new RuntimeException('Unreviewed URL fetched.'),
        };
    }
};
$defaults = ['url' => VendelbohusPublicCalendar::URL, 'allowed_hosts' => ['vendelbohus.dk'],
    'country_code' => 'DK', 'city' => 'Hjørring', 'timezone' => 'Europe/Copenhagen',
    'verified_venue_identity' => ['name' => 'Vendelbohus'], '_dry_run' => true, '_timeout' => 20];
$adapter = new VendelbohusPublicCalendar(app(SourceUrlPolicy::class));
$rows = $adapter->parse($adapter->fetch($defaults, $fake), VendelbohusPublicCalendar::URL, $defaults);
if (count($rows) !== 1 || $rows[0]['id'] !== 'vendelbohus-1'
    || $rows[0]['start_date'] !== $first->format(DATE_ATOM)
    || $first->format('P') !== '+02:00' || $adapter->reviewIssues() === []
    || ! str_ends_with($rows[0]['artwork_url'], '?width=700&height=700&format=webp&quality=80')) {
    throw new RuntimeException('Official Danish summer time, exact date, artwork or wrong-title hold failed.');
}
try {
    $adapter->parse(json_encode(['events' => $rows, 'review_issues' => []]), 'https://other.example/events/', $defaults);
    throw new RuntimeException('An unreviewed source URL was accepted.');
} catch (RuntimeException $error) {
    if (! str_contains($error->getMessage(), 'identity changed')) throw $error;
}
echo "PASS 5 Danish venue-calendar checks: source pin, exact date, DST, artwork and title hold.\n";
