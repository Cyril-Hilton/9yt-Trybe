<?php

// No live network, data writes or PHPUnit dependency.
use App\Services\EventSources\ArtsCultureTrustCalendar;
use App\Services\EventSources\SourceUrlPolicy;
use Illuminate\Contracts\Console\Kernel;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$year = (int) date('Y') + 1;
$next = $year + 1;
$card = static function (string $slug, string $title, string $time, string $venue = 'his-majestys-theatre'): string {
    $image = 'https://cms.artsculturetrust.wa.gov.au/media/abc123/'.$slug.'.jpg?width=764&format=webp';

    return '<article class="event-calendar-grid-card"><img src="'.htmlspecialchars($image, ENT_QUOTES).'">'
        .'<a data-venue-slug="'.$venue.'" href="https://www.artsculturetrust.wa.gov.au/whats-on/productions/'.$slug.'" title="'.$title.'">'
        .'<p class="calendar-grid-large-title">'.$title.'</p></a><p class="calendar-grid-small-title">'.$time.'</p></article>';
};
$day = static fn (int $number, string $cards): string => '<div class="event-calendar-grid-day">'
    .'<div class="event-calendar-grid-day-header"><span class="calendar-grid-days">'.$number.'</span></div>'.$cards.'</div>';
$html = '<html><section class="event-calendar-grid"><div class="event-calendar-grid-month-group">'
    .'<h3>December '.$year.' - January '.$next.'</h3>'
    .$day(31, $card('year-end-show', 'Year End Show', '8:00pm, 10:00pm')
        .$card('other-venue', 'Other Venue Show', '9:00pm', 'different-theatre'))
    .$day(1, $card('new-year-show', 'New Year Show', '1:00am'))
    .'</div></section></html>';
$defaults = ['country_code' => 'AU', 'city' => 'Perth', 'timezone' => 'Australia/Perth',
    'verified_venue_identity' => ['name' => "His Majesty's Theatre", 'country_code' => 'AU']];
$adapter = new ArtsCultureTrustCalendar(app(SourceUrlPolicy::class));
$rows = $adapter->parse($html, ArtsCultureTrustCalendar::URL, $defaults);
if (count($rows) !== 3 || count(array_unique(array_column($rows, 'id'))) !== 3
    || $rows[0]['start_date'] !== $year.'-12-31T20:00:00+08:00'
    || $rows[1]['start_date'] !== $year.'-12-31T22:00:00+08:00'
    || $rows[2]['start_date'] !== $next.'-01-01T01:00:00+08:00'
    || $adapter->reviewIssues() === []) {
    throw new RuntimeException('Exact local show times, month rollover or wrong-venue exclusion failed.');
}
try {
    $adapter->parse($html, 'https://untrusted.example.com/calendar', $defaults);
    throw new RuntimeException('An unreviewed publisher URL was accepted.');
} catch (RuntimeException $exception) {
    if (! str_contains($exception->getMessage(), 'identity or timezone changed')) {
        throw $exception;
    }
}
echo "PASS 5 theatre calendar checks: explicit wall times, two shows per day, rollover, venue binding and pinned publisher.\n";
