<?php

use App\Services\EventSources\EventSourceFetcher;
use App\Services\EventSources\MusicHallPortsmouthCalendar;
use App\Services\EventSources\SourceUrlPolicy;
use Illuminate\Contracts\Console\Kernel;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$zone = new DateTimeZone('America/New_York');
$date = (new DateTimeImmutable('today', $zone))->modify('+5 days')->setTime(20, 0);
$day = $date->setTime(0, 0)->getTimestamp();
$url = 'https://www.themusichall.org/events/reviewed-show/';
$offsite = 'https://www.themusichall.org/events/offsite-show/';
$identity = json_encode(['@type' => 'EntertainmentBusiness', 'name' => 'The Music Hall',
    'address' => ['streetAddress' => '28 Chestnut Street', 'addressLocality' => 'Portsmouth', 'addressCountry' => 'US'],
    'geo' => ['latitude' => 43.075833, 'longitude' => -70.759722]], JSON_THROW_ON_ERROR);
$index = '<script type="application/ld+json">'.$identity.'</script><div id="day-'.$day.'" class="date day day--has-events">'
    .'<ul><li class="event"><a href="'.$url.'"><p class="event__title">Reviewed Show</p></a></li>'
    .'<li class="event"><a href="'.$offsite.'"><p class="event__title">Offsite Show</p></a></li></ul></div>';
$details = [
    $url => '<h1>Reviewed Show</h1><script type="application/ld+json">'.json_encode([
        '@type' => 'Event', 'name' => 'Reviewed Show', 'startDate' => $date->format('Y-m-d\TH:i:s'),
        'endDate' => $date->modify('+2 hours')->format('Y-m-d\TH:i:s'),
        'location' => ['name' => 'The Historic Theater', 'address' => '28 Chestnut Street, Portsmouth, NH 03801'],
        'image' => 'https://www.themusichall.org/wp-content/uploads/2026/12/reviewed-show.jpg',
    ], JSON_THROW_ON_ERROR).'</script>',
    $offsite => '<h1>Offsite Show</h1><script type="application/ld+json">'.json_encode([
        '@type' => 'Event', 'name' => 'Offsite Show', 'startDate' => $date->format('Y-m-d\TH:i:s'),
        'location' => ['name' => 'Portsmouth High School', 'address' => '50 Andrew Jarvis Drive'],
        'image' => 'https://www.themusichall.org/wp-content/uploads/2026/12/offsite-show.jpg',
    ], JSON_THROW_ON_ERROR).'</script>',
];
$fetcher = new class($index, $details) extends EventSourceFetcher {
    public function __construct(private string $index, private array $details) {}
    public function fetch(array $definition): string
    {
        return $definition['url'] === MusicHallPortsmouthCalendar::URL
            ? $this->index : ($this->details[$definition['url']] ?? throw new RuntimeException('Unreviewed URL fetched.'));
    }
};
$defaults = ['url' => MusicHallPortsmouthCalendar::URL, 'allowed_hosts' => ['www.themusichall.org'],
    'country_code' => 'US', 'city' => 'Portsmouth', 'timezone' => 'America/New_York',
    'verified_venue_identity' => ['name' => 'The Music Hall'], '_dry_run' => true, '_timeout' => 20];
$adapter = new MusicHallPortsmouthCalendar(app(SourceUrlPolicy::class));
$rows = $adapter->parse($adapter->fetch($defaults, $fetcher), MusicHallPortsmouthCalendar::URL, $defaults);
if (count($rows) !== 1 || $rows[0]['venue_name'] !== 'The Music Hall Historic Theater'
    || $rows[0]['id'] !== 'music-hall-reviewed-show-'.$date->format('Ymd-Hi')
    || $rows[0]['start_date'] !== $date->format(DATE_ATOM)) {
    throw new RuntimeException('Only the indexed, confirmed in-house future show should be imported.');
}
$nextDate = (new DateTimeImmutable('first day of next month', $zone))->modify('+5 days')->setTime(20, 0);
$nextMonth = $nextDate->format('Y-m');
$nextIndexUrl = MusicHallPortsmouthCalendar::URL.'?month='.$nextMonth;
$nextShowUrl = 'https://www.themusichall.org/events/next-month-show/';
$pastDay = (new DateTimeImmutable('yesterday', $zone))->setTime(0, 0)->getTimestamp();
$oldIndex = '<script type="application/ld+json">'.$identity.'</script>'
    .'<section class="navigation__month-next"><a href="'.$nextIndexUrl.'">Next</a></section>'
    .'<div id="day-'.$pastDay.'" class="day day--has-events"><li class="event">'
    .'<a href="'.$url.'"><p class="event__title">Reviewed Show</p></a></li></div>';
$nextIndex = '<script type="application/ld+json">'.$identity.'</script>'
    .'<div id="day-'.$nextDate->setTime(0, 0)->getTimestamp().'" class="day day--has-events">'
    .'<li class="event"><a href="'.$nextShowUrl.'"><p class="event__title">Next Month Show</p></a></li></div>';
$nextDetail = '<h1>Next Month Show</h1><script type="application/ld+json">'.json_encode([
    '@type' => 'Event', 'name' => 'Next Month Show', 'startDate' => $nextDate->format('Y-m-d\TH:i:s'),
    'location' => ['name' => 'The Historic Theater', 'address' => '28 Chestnut Street, Portsmouth, NH 03801'],
    'image' => 'https://www.themusichall.org/wp-content/uploads/2026/12/next-month-show.jpg',
], JSON_THROW_ON_ERROR).'</script>';
$monthFetcher = new class($oldIndex, $nextIndexUrl, $nextIndex, $nextShowUrl, $nextDetail) extends EventSourceFetcher {
    public function __construct(private string $oldIndex, private string $nextIndexUrl, private string $nextIndex,
        private string $nextShowUrl, private string $nextDetail) {}
    public function fetch(array $definition): string
    {
        return match ($definition['url']) {
            MusicHallPortsmouthCalendar::URL => $this->oldIndex,
            $this->nextIndexUrl => $this->nextIndex,
            $this->nextShowUrl => $this->nextDetail,
            default => throw new RuntimeException('Unreviewed calendar URL fetched.'),
        };
    }
};
$monthAdapter = new MusicHallPortsmouthCalendar(app(SourceUrlPolicy::class));
$nextRows = $monthAdapter->parse($monthAdapter->fetch($defaults, $monthFetcher), MusicHallPortsmouthCalendar::URL, $defaults);
if (count($nextRows) !== 1 || $nextRows[0]['id'] !== 'music-hall-next-month-show-'.$nextDate->format('Ymd-Hi')) {
    throw new RuntimeException('The verified next-month link must recover confirmed future shows.');
}
echo "PASS Music Hall Portsmouth: indexed date, confirmed room, official art, offsite hold, next-month rollover.\n";
