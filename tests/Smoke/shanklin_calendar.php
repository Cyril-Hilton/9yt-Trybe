<?php

$root = getenv('TRYBE_APP_ROOT') ?: dirname(__DIR__, 2);
require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();

set_exception_handler(static function (Throwable $error): void {
    fwrite(STDERR, 'FAIL '.get_class($error).': '.$error->getMessage()."\n");
    exit(1);
});
use App\Services\EventSources\ShanklinTheatreCalendar;

$adapter = app(ShanklinTheatreCalendar::class);
$defaults = ['timezone' => 'Europe/London', 'country_code' => 'GB', 'city' => 'Shanklin', 'venue_name' => 'Shanklin Theatre'];
$reference = new DateTimeImmutable('2026-12-23 12:00:00', new DateTimeZone('Europe/London'));
$ticket = 'https://shanklintheatre.ticketsolve.com/shows/1173684026/events/428846544/seats';
$card = static function (string $venue, string $image, string $wall, string $line) use ($ticket): string {
    $dates = json_encode([['2026-12-23' => [['event_date' => $wall, 'book' => $ticket, 'post_id' => 2534]]]], JSON_THROW_ON_ERROR);
    return '<div class="whatson_show" id="2534-8669916" data-showid="2534" data-venue="'.$venue.'" data-venue-name="Shanklin Theatre" data-dateline="'.$line.'">'
        .'<h3 class="card__title">Cinderella Pantomime 2026</h3>'
        .'<div class="sg-post-excerpt">A complete original performance description for the venue.</div>'
        .'<div class="card__img" style="background: url('.$image.')"></div>'
        .'<a class="card__read_more_btn" href="https://shanklintheatre.com/events/spotlight-presents-cinderella-2026/">Details</a>'
        .'<a onclick="bookingModalGenerate(this)" data-alldates="'.htmlspecialchars($dates, ENT_QUOTES, 'UTF-8').'">Book</a></div>';
};
$image = 'https://shanklintheatre.com/wp-content/uploads/2026/07/cinderella.jpg';
$footer = '<footer><div class="ftaddress">Shanklin Theatre, Prospect Rd, Shanklin, PO37 6AJ</div></footer>';
$body = $card('89', $image, '2026-12-23 14:00:00', 'Wed 23rd Dec 2026, 2:00pm')
    .$card('90', $image, '2026-12-23 14:00:00', 'Wed 23rd Dec 2026, 2:00pm')
    .$card('89', 'https://example.org/other.jpg', '2026-12-23 14:00:00', 'Wed 23rd Dec 2026, 2:00pm')
    .$card('89', $image, '2026-12-22 14:00:00', 'Tue 22nd Dec 2026, 2:00pm')
    .$footer;
$events = $adapter->parse($body, 'https://shanklintheatre.com/whats-on/', $defaults, $reference);
if (count($events) !== 1 || count($adapter->reviewIssues()) !== 3
    || $events[0]['id'] !== 'shanklin-2534-428846544'
    || $events[0]['external_ticket_url'] !== $ticket
    || $events[0]['venue_name'] !== 'Shanklin Theatre') {
    throw new RuntimeException('Shanklin performance, venue, date or artwork guard failed.');
}
try {
    $adapter->parse($body, 'https://example.org/whats-on/', $defaults, $reference);
    throw new RuntimeException('Unapproved calendar origin was accepted.');
} catch (RuntimeException $exception) {
    if (! str_contains($exception->getMessage(), 'reviewed origin')) {
        throw $exception;
    }
}

echo "PASS Shanklin official performance and venue guards\n";
