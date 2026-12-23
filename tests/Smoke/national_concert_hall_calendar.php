<?php

use App\Services\EventSources\EventSourceFetcher;
use App\Services\EventSources\NationalConcertHallCalendar;
use App\Services\EventSources\SourceUrlPolicy;
use Illuminate\Contracts\Console\Kernel;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$first = (new DateTimeImmutable('today', new DateTimeZone('Europe/Dublin')))->modify('+21 days')->setTime(20, 0);
$multi = $first->modify('+7 days');
$shows = [
    ['slug' => 'first-concert', 'title' => 'First Concert', 'date' => $first->format('l j M Y g:iA'),
        'detail_date' => $first->format('l j M Y'), 'time' => '8:00PM'],
    ['slug' => 'multi-show', 'title' => 'Multi Show', 'date' => $multi->format('l j M Y').' (MULTIPLE PERFORMANCES)',
        'detail_date' => $multi->format('l j M Y').'(MULTIPLE PERFORMANCES)', 'time' => '7:30PM'],
];
$index = '';
$details = [];
foreach ($shows as $show) {
    $url = 'https://www.nch.ie/all-events-listing/'.$show['slug'].'/';
    $image = 'https://tickets.nch.ie/content/Images/NCH-2018/EVENT%20IMAGES/'.$show['slug'].'.jpg';
    $index .= '<div class="feature-card"><div class="card-img"><img src="'.$image.'"></div>'
        .'<div class="card-body"><p class="meta">Concert</p><h2 class="title">'.$show['title'].'</h2>'
        .'<p class="meta">'.$show['date'].'</p></div><a class="btn-ghost" href="/all-events-listing/'
        .$show['slug'].'/">Find out more</a></div>';
    $details[$url] = '<div class="wrapper-title"><h1>'.$show['title'].'</h1></div><dl>'
        .'<dt>Date</dt><dd>'.$show['detail_date'].'</dd><dt>Time</dt><dd>'.$show['time'].'</dd>'
        .'<dt>Venue</dt><dd>Main Stage</dd></dl>';
}
$fetcher = new class($index, $details) extends EventSourceFetcher {
    public function __construct(private string $index, private array $details) {}
    public function fetch(array $definition): string
    {
        if ($definition['url'] === NationalConcertHallCalendar::URL) return $this->index;
        return $this->details[$definition['url']] ?? throw new RuntimeException('Unreviewed URL fetched.');
    }
};
$defaults = ['url' => NationalConcertHallCalendar::URL, 'allowed_hosts' => ['www.nch.ie'],
    'country_code' => 'IE', 'city' => 'Dublin', 'timezone' => 'Europe/Dublin',
    'verified_venue_identity' => ['name' => 'National Concert Hall'],
    '_dry_run' => true, '_timeout' => 20];
$adapter = new NationalConcertHallCalendar(app(SourceUrlPolicy::class));
$rows = $adapter->parse($adapter->fetch($defaults, $fetcher), NationalConcertHallCalendar::URL, $defaults);
if (count($rows) !== 1 || $rows[0]['id'] !== 'nch-first-concert-'.$first->format('Ymd').'-2000'
    || ! str_starts_with($rows[0]['start_date'], $first->format('Y-m-d').'T20:00:00+')
    || count($adapter->reviewIssues()) !== 1) {
    throw new RuntimeException('Exact concert was not imported or multi-performance listing was not held.');
}
echo "PASS National Concert Hall: pinned Main Stage, exact detail agreement, multi-show hold.\n";
