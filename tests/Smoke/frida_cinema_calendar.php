<?php

use App\Services\EventSources\ConfiguredEventSources;
use App\Services\EventSources\EventFeedParser;
use App\Services\EventSources\EventSourceFetcher;
use App\Services\EventSources\FridaCinemaCalendar;
use App\Services\EventSources\PublicHostResolver;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
set_exception_handler(static function (Throwable $exception): void {
    fwrite(STDERR, 'FAIL '.get_class($exception).': '.$exception->getMessage()."\n");
    exit(1);
});
config(['cache.default' => 'array']);
Carbon::setTestNow('2026-12-31 20:00:00 UTC');
$definition = app(ConfiguredEventSources::class)->definition('frida-cinema-official');
$defaults = [
    'timezone' => $definition['default_timezone'], 'country_code' => $definition['default_country_code'],
    'city' => $definition['default_city'], 'venue_name' => $definition['default_venue_name'],
    'allowed_hosts' => $definition['allowed_hosts'], 'verified_venue_identity' => $definition['verified_venue_identity'],
];
$poster = 'https://s3.amazonaws.com/nightjarprod/content/uploads/sites/344/2026/12/19114639/s3qfgrfNLVIXM5H6mqiIbHsPIgc.jpg';
$page = static function (string $date, int $id, string $title, string $movieUrl, string $image) use ($poster): string {
    $card = '<div class="show" style="--show-background-image: url('.$image.');">'
        .'<a href="'.$movieUrl.'"><h2>'.$title.'</h2></a></div>'
        .'<ol class="showtimes"><li><span href="https://thefridacinema.org/purchase/'.$id.'/" '
        .'data-showtime_id="'.$id.'" class="showtime"> 7:30 pm </span></li></ol>';
    return '<!doctype html><title>Calendar – The Frida Cinema</title>'
        .'<div id="calendar-day-'.$date.'" class="calendar-day" data-date="'.$date.'">'
        .'<ul><li data-show-card="'.htmlspecialchars($card, ENT_QUOTES | ENT_HTML5, 'UTF-8').'">Show</li></ul></div>';
};
$pages = [
    FridaCinemaCalendar::URL.'2026-12/' => $page('2026-12-31', 2300240, 'Mulholland Drive', 'https://thefridacinema.org/movies/mulholland-drive/', $poster),
    FridaCinemaCalendar::URL.'2027-01/' => $page('2027-01-01', 2313892, 'Chronovisor', 'https://thefridacinema.org/movies/chronovisor/', $poster),
];
$adapter = app(FridaCinemaCalendar::class);
$reference = new DateTimeImmutable('2026-12-31T12:00:00-08:00');
$rows = $adapter->fromPages($pages, $reference);
if (count($rows) !== 2 || array_column($rows, 'id') !== ['frida-2300240', 'frida-2313892']
    || $rows[0]['start_date'] !== '2026-12-31T19:30:00-08:00'
    || $rows[1]['start_date'] !== '2027-01-01T19:30:00-08:00'
    || $rows[1]['artwork_url'] !== $poster) {
    throw new RuntimeException('Exact future film showtimes, IDs or specific poster were not retained.');
}
$projected = json_encode(['events' => $rows, 'review_issues' => []], JSON_THROW_ON_ERROR);
$parsed = app(EventFeedParser::class)->parse($projected, 'frida-cinema-public', FridaCinemaCalendar::URL, $defaults);
if (count($parsed) !== 2 || $parsed[1]['external_ticket_url'] !== 'https://thefridacinema.org/purchase/2313892/') {
    throw new RuntimeException('The official cinema projection was not checked by the format registry.');
}
$tampered = $parsed;
$tampered[1]['venue_address'] = 'Another cinema';
try {
    $adapter->parse(json_encode(['events' => $tampered, 'review_issues' => []]), FridaCinemaCalendar::URL, $defaults);
    throw new RuntimeException('A different venue was accepted.');
} catch (RuntimeException $exception) {
    if ($exception->getMessage() === 'A different venue was accepted.') throw $exception;
}
$offsite = $pages;
$offsite[FridaCinemaCalendar::URL.'2027-01/'] = $page('2027-01-01', 2313892, 'Chronovisor', 'https://other.example.com/movies/chronovisor/', $poster);
if (count($adapter->fromPages($offsite, $reference)) !== 1) {
    throw new RuntimeException('An off-site film detail was accepted.');
}
$missingPoster = $pages;
$missingPoster[FridaCinemaCalendar::URL.'2027-01/'] = $page('2027-01-01', 2313892, 'Chronovisor', 'https://thefridacinema.org/movies/chronovisor/', 'https://other.example.com/logo.png');
if (count($adapter->fromPages($missingPoster, $reference)) !== 1) {
    throw new RuntimeException('A non-specific or untrusted poster was accepted.');
}

$app->instance(PublicHostResolver::class, new class extends PublicHostResolver {
    public function resolve(string $host): array { return ['8.8.8.8']; }
});
Http::preventStrayRequests();
Http::fake([
    'thefridacinema.org/calendar/2026-12/*' => Http::response($pages[FridaCinemaCalendar::URL.'2026-12/']),
    'thefridacinema.org/calendar/2027-01/*' => Http::response($pages[FridaCinemaCalendar::URL.'2027-01/']),
]);
$body = app(EventSourceFetcher::class)->fetch([...$definition, '_timeout' => 20]);
if (count(app(EventFeedParser::class)->parse($body, 'frida-cinema-public', FridaCinemaCalendar::URL, $defaults)) !== 2) {
    throw new RuntimeException('The bounded two-month fetch did not yield two verified showings.');
}
Http::assertSentCount(2);

echo "Frida Cinema official calendar smoke passed.\n";
