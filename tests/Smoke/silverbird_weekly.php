<?php

$root = getenv('TRYBE_APP_ROOT') ?: dirname(__DIR__, 2);
require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();

set_exception_handler(static function (Throwable $error): void {
    fwrite(STDERR, 'FAIL '.get_class($error).': '.$error->getMessage()."\n");
    exit(1);
});
use App\Services\EventSources\SilverbirdWeeklyCinema;

$url = 'https://silverbirdcinemas.com/cinema/accra/';
$defaults = ['timezone' => 'Africa/Accra', 'country_code' => 'GH', 'city' => 'Accra',
    'venue_name' => 'Silverbird Cinemas, Accra Mall'];
$card = static fn (string $slug, string $schedule, string $poster = 'dunepost-164x220.jpg'): string =>
    '<div class="grid-item"><article class="entry-item"><div class="entry-thumb"><img src="https://silverbirdcinemas.com/wp-content/uploads/2026/10/'.$poster.'"></div>'
    .'<h4 class="entry-title"><a href="https://silverbirdcinemas.com/movie/'.$slug.'/">Dune: Part Three</a></h4>'
    .'<p class="cinema_page_showtime"><b>Showtime:</b><br>'.$schedule.'</p></article></div>';
$page = static fn (string $cards, bool $booking = true): string =>
    '<html><h1 class="entry-title">Silverbird Cinemas, Accra Mall, Ghana</h1>'
    .'<p>Movies Showing from 18th - 24th December, 2026 at Silverbird Cinemas, Accra Mall, Ghana.</p>'
    .($booking ? '<a href="https://prod-sb.fusionintel.io/">Book</a>' : '').$cards.'</html>';
$good = $card('dune-part-three', '<strong>WED-THUR: </strong>10:00AM, 1:00PM, 10:00PM');
$held = $card('future-film', '<strong>WED-THUR: </strong>COMING SOON');
$parser = app(SilverbirdWeeklyCinema::class);
$rows = $parser->parse($page($good.$held), $url, $defaults, new DateTimeImmutable('2026-12-23T08:00:00+00:00'));
if (count($rows) !== 2 || count($parser->reviewIssues()) !== 1
    || $rows[0]['id'] !== 'silverbird-accra-mall-dune-part-three-20261223'
    || $rows[0]['start_date'] !== '2026-12-23T10:00:00+00:00'
    || ! str_contains($rows[0]['summary'], '10:00 PM')
    || $rows[1]['id'] !== 'silverbird-accra-mall-dune-part-three-20261224') {
    throw new RuntimeException('Official dated cinema schedule did not produce two day-bound movie listings.');
}
$sold = $card('dune-part-three', '<strong>WED: </strong>10:00AM(SOLD OUT), 1:00PM');
$soldRows = $parser->parse($page($sold), $url, $defaults, new DateTimeImmutable('2026-12-23T08:00:00+00:00'));
if (count($soldRows) !== 1 || $soldRows[0]['start_date'] !== '2026-12-23T13:00:00+00:00'
    || str_contains($soldRows[0]['summary'], '10:00 AM')) {
    throw new RuntimeException('A sold-out cinema showtime was offered as bookable.');
}
foreach ([
    [$page($good, false), $url, $defaults, 'booking link'],
    [$page($good), 'https://silverbirdcinemas.com/cinema/unknown/', $defaults, 'other venue'],
    [$page($good), $url, [...$defaults, 'country_code' => 'NG'], 'country mismatch'],
] as [$html, $pageUrl, $claim, $case]) {
    try {
        $parser->parse($html, $pageUrl, $claim, new DateTimeImmutable('2026-12-23T08:00:00+00:00'));
        throw new RuntimeException($case.' was accepted.');
    } catch (RuntimeException $error) {
        if ($error->getMessage() === $case.' was accepted.') {
            throw $error;
        }
    }
}
try {
    $parser->parse($page($good), $url, $defaults, new DateTimeImmutable('2026-12-30T08:00:00+00:00'));
    throw new RuntimeException('Stale printed cinema week was accepted.');
} catch (RuntimeException $error) {
    if ($error->getMessage() === 'Stale printed cinema week was accepted.') {
        throw $error;
    }
}
$jabi = '<html><h1 class="entry-title">Jabi Lake Mall, Abuja</h1>'
    .'<p>Movies Showing from 18th - 24th December 2026 at Silverbird Cinemas, Jabi Lake Mall, Abuja.</p>'
    .'<a href="https://silverbirdcinemas.com/book-movie-ticket/">Book</a>'
    .$card('dune-part-three', '<strong>MON/WED: </strong>10:00am(VVIP), 4:00pm').'</html>';
$jabiDefaults = ['timezone' => 'Africa/Lagos', 'country_code' => 'NG', 'city' => 'Abuja',
    'venue_name' => 'Silverbird Cinemas, Jabi Lake Mall'];
$jabiRows = $parser->parse($jabi, 'https://silverbirdcinemas.com/cinema/jabi/', $jabiDefaults,
    new DateTimeImmutable('2026-12-18T08:00:00+01:00'));
if (count($jabiRows) !== 2 || $jabiRows[0]['id'] !== 'silverbird-jabi-lake-mall-dune-part-three-20261221'
    || $jabiRows[1]['id'] !== 'silverbird-jabi-lake-mall-dune-part-three-20261223'
    || $jabiRows[0]['country_code'] !== 'NG' || $jabiRows[0]['city'] !== 'Abuja'
    || $jabiRows[0]['external_ticket_url'] !== 'https://silverbirdcinemas.com/book-movie-ticket/') {
    throw new RuntimeException('Nigeria branch, slash-separated weekdays or booking provenance failed.');
}
foreach ([
    'silverbird-galleria-lagos-official' => ['Silverbird Galleria, Victoria Island', 'Silverbird Cinemas, Galleria'],
    'silverbird-ikeja-city-mall-official' => ['Ikeja City Mall, Ikeja', 'Silverbird Cinemas, Ikeja City Mall, Alausa, Ikeja'],
    'silverbird-jabi-lake-mall-official' => ['Jabi Lake Mall, Abuja', 'Silverbird Cinemas, Jabi Lake Mall, Abuja'],
    'silverbird-galaxy-kaduna-official' => ['Galaxy Mall, Kaduna', 'Silverbird Cinemas, Galaxy Mall, Kaduna'],
    'silverbird-sec-abuja-official' => ['Silverbird Entertainment Center, Abuja', 'Silverbird Cinemas, Silverbird Entertainment Centre, Abuja'],
] as $key => [$heading, $weekLocation]) {
    $definition = config('event_sources.sources.'.$key);
    $html = '<html><h1 class="entry-title">'.$heading.'</h1>'
        .'<p>Movies Showing from 18th - 24th December 2026 at '.$weekLocation.'.</p>'
        .'<a href="https://silverbirdcinemas.com/book-movie-ticket/">Book</a>'
        .$card('dune-part-three', '<strong>WED-THUR: </strong>10:00am, 4:00pm').'</html>';
    $claim = ['timezone' => $definition['default_timezone'], 'country_code' => $definition['default_country_code'],
        'city' => $definition['default_city'], 'venue_name' => $definition['default_venue_name']];
    $rows = $parser->parse($html, $definition['url'], $claim, new DateTimeImmutable('2026-12-23T08:00:00+01:00'));
    if (count($rows) !== 2 || $rows[0]['country_code'] !== 'NG'
        || $rows[0]['venue_name'] !== $definition['default_venue_name']) {
        throw new RuntimeException($key.' does not match its reviewed venue configuration.');
    }
    app(\App\Services\EventSources\AnnouncedEventNormalizer::class)->normalize($rows[0], $definition);
}

echo "PASS Silverbird cinema venue, week, poster, sold-out and Nigeria booking guards\n";
