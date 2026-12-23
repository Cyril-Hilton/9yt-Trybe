<?php

use App\Services\EventSources\EventSourceFetcher;
use App\Services\EventSources\SourceUrlPolicy;
use App\Services\EventSources\ThreeArenaPublicCalendar;
use Illuminate\Contracts\Console\Kernel;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$shows = [
    'https://3arena.ie/events/example-show' => 'Example Show',
    'https://3arena.ie/events/another-night' => 'Another Night',
];
$index = '<div class="listing__wrapper"><noscript>';
foreach ($shows as $url => $title) $index .= '<a href="'.$url.'">'.$title.'</a>';
$index .= '</noscript></div>';
$details = [];
foreach ($shows as $url => $title) {
    $dates = str_contains($url, 'example-show')
        ? '<span class="hero-strip__sub-title"><strong>Fri 5 Mar 2027</strong> – 6:30 pm [Sold Out]</span>'
            .'<span class="hero-strip__sub-title"><strong>Fri 2 Apr 2027</strong> – 6:30 pm</span>'
        : '<span class="hero-strip__sub-title"><strong>Wed 8 Dec 2027</strong> – 6:00 pm</span>';
    $details[$url] = '<section class="hero-banner"><img class="hero-banner__source" src="https://3arena.ie/images/uploads/events/_resize/'
        .basename($url).'_720x720_resize_abc.jpg"><h1 class="hero-banner__heading">'.$title.'</h1>'
        .'<div class="hero-strip__col"><span class="hero-strip__title">Dates and Door Times</span>'.$dates.'</div></section>';
}
$fetcher = new class($index, $details) extends EventSourceFetcher {
    public function __construct(private string $index, private array $details) {}
    public function fetch(array $definition): string
    {
        if ($definition['url'] === ThreeArenaPublicCalendar::URL) return $this->index;
        return $this->details[$definition['url']] ?? throw new RuntimeException('Unreviewed URL fetched.');
    }
};
$defaults = ['url' => ThreeArenaPublicCalendar::URL, 'allowed_hosts' => ['3arena.ie'],
    'country_code' => 'IE', 'city' => 'Dublin', 'timezone' => 'Europe/Dublin',
    'verified_venue_identity' => ['name' => '3Arena'], '_dry_run' => true, '_timeout' => 20];
$adapter = new ThreeArenaPublicCalendar(app(SourceUrlPolicy::class));
$rows = $adapter->parse($adapter->fetch($defaults, $fetcher), ThreeArenaPublicCalendar::URL, $defaults);
$check = static function (bool $ok, string $message): void { if (! $ok) throw new RuntimeException($message); };
$check(count($rows) === 2, 'Two future, unsold date-only shows were expected.');
$check($rows[0]['id'] === 'three-arena-example-show-20270402', 'Source-backed show identity changed.');
$check($rows[0]['time_to_be_confirmed'] === true && $rows[0]['start_date'] === '2027-04-02',
    'Door opening time was incorrectly treated as show start.');
$check($rows[1]['artwork_url'] === 'https://3arena.ie/images/uploads/events/_resize/another-night_720x720_resize_abc.jpg',
    'Show-specific official artwork was not selected.');
try {
    $adapter->parse(json_encode(['events' => $rows, 'review_issues' => []]), 'https://other.example/events', $defaults);
    throw new RuntimeException('An unreviewed source URL was accepted.');
} catch (RuntimeException $error) {
    if (! str_contains($error->getMessage(), 'identity changed')) throw $error;
}
echo "PASS 3Arena official shows: source pin, explicit dates, sold-out exclusion and artwork.\n";
