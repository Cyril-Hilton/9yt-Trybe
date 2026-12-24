<?php

$root = getenv('TRYBE_APP_ROOT') ?: dirname(__DIR__, 2);
require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();
set_exception_handler(static function (Throwable $exception): void {
    fwrite(STDERR, 'FAIL '.get_class($exception).': '.$exception->getMessage()."\n");
    exit(1);
});

use App\Services\EventSources\AnnouncedEventNormalizer;
use App\Services\EventSources\EventFeedParser;
use App\Services\EventSources\EventSourceFetcher;
use App\Services\EventSources\MovistarArenaMadridCalendar;

$zone = new DateTimeZone('Europe/Madrid');
$reference = new DateTimeImmutable('now', $zone);
$first = $reference->modify('+30 days')->setTime(20, 30);
$second = $reference->modify('+31 days')->setTime(19, 0);
$months = [1 => 'ENE', 'FEB', 'MAR', 'ABR', 'MAY', 'JUN', 'JUL', 'AGO', 'SEP', 'OCT', 'NOV', 'DIC'];
$image = '/assets/generated/'.str_repeat('a', 64).'.webp';
$card = static function (string $name, DateTimeImmutable $start, string $image, string $venue = 'Movistar Arena · Madrid',
    ?string $printed = null, ?string $clock = null, ?string $status = null, bool $booking = true,
    ?string $path = null) use ($months): string {
    $path ??= '/programacion/evento/'.strtolower(str_replace(' ', '-', $name)).'/'.$start->format('j-n-Y/H:i');
    $printed ??= $start->format('d').' '.$months[(int) $start->format('n')].' '.$start->format('Y');
    $clock ??= $start->format('H:i');

    return '<article class="event-card"><div class="event-card__media">'
        .'<a class="event-card__media-link" href="'.$path.'"><img class="media-zoom" src="'.$image.'"></a>'
        .($status ? '<span class="event-card__status">'.$status.'</span>' : '')
        .'</div><div class="event-card__heading"><h3><a href="'.$path.'">'.$name.'</a></h3></div>'
        .'<p class="event-card__location">'.$venue.'</p><p class="event-card__schedule">'
        .'<time datetime="'.$start->format(DATE_ATOM).'">'.$printed.'</time>'
        .'<time datetime="'.$clock.'">'.$clock.'h</time></p>'
        .'<div class="event-card__actions">'
        .($booking ? '<a data-action="buy" href="https://tickets.example.org/official">Entradas</a>' : '')
        .'</div></article>';
};
$badOffset = $card('Wrong Offset', $first, $image);
$badOffset = str_replace($first->format(DATE_ATOM), $first->format('Y-m-d\TH:i:s').'+00:00', $badOffset);
$body = '<html><head><title>Programación de eventos | Movistar Arena</title>'
    .'<meta property="og:site_name" content="Movistar Arena"></head><body><div id="listado">'
    .$card('Concert One', $first, $image)
    .$card('Concert One', $first, $image)
    .$card('Concert Two', $second, $image, booking: false)
    .$card('Wrong Venue', $first, $image, venue: 'La Sala · Madrid')
    .$card('Wrong Image', $first, '/assets/logos/arena.webp')
    .$card('Range Date', $first, $image, printed: 'del 12 al 13 de may.')
    .$card('No Time', $first, $image, clock: 'N/D')
    .$card('Postponed', $first, $image, status: 'Aplazado')
    .$card('Wrong Link', $first, $image, path: '/programacion/evento/wrong-link/1-1-2028/20:30')
    .$badOffset
    .'</div></body></html>';
$definition = config('event_sources.sources.movistar-arena-madrid-official');
if (($definition['enabled'] ?? false) !== true || ($definition['fetch_enabled'] ?? false) !== true
    || ($definition['auto_publish'] ?? false) !== true || empty($definition['verified_at'])) {
    throw new RuntimeException('The reviewed Movistar source is not configured for verified publication.');
}
$fetcher = new class($body) extends EventSourceFetcher {
    public array $requests = [];
    public function __construct(private string $fixture) {}
    public function fetch(array $definition): string
    {
        $this->requests[] = $definition;
        if (($definition['url'] ?? null) !== MovistarArenaMadridCalendar::URL
            || ($definition['format'] ?? null) !== 'jsonld') {
            throw new RuntimeException('The reader fetched an unreviewed calendar URL.');
        }

        return $this->fixture;
    }
};
$adapter = app(MovistarArenaMadridCalendar::class);
$html = $adapter->fetch($definition, $fetcher);
$defaults = ['timezone' => 'Europe/Madrid', 'country_code' => 'ES', 'city' => 'Madrid', 'venue_name' => 'Movistar Arena'];
$rows = $adapter->parse($html, MovistarArenaMadridCalendar::URL, $defaults, $reference);
if (count($fetcher->requests) !== 1 || count($rows) !== 2
    || $adapter->reviewedExclusions() !== 7 || $rows[0]['title'] !== 'Concert One'
    || $rows[0]['artwork_url'] !== 'https://www.movistararena.es'.$image
    || $rows[0]['start_date'] !== $first->format(DATE_ATOM)
    || $rows[1]['external_ticket_url'] !== null) {
    throw new RuntimeException('Movistar Arena admitted an ambiguous, duplicate or unrelated event card.');
}
$normalized = app(AnnouncedEventNormalizer::class)->normalize($rows[0], $definition);
if ($normalized['city'] !== 'Madrid' || $normalized['country_code'] !== 'ES'
    || $normalized['artwork_url'] !== 'https://www.movistararena.es'.$image
    || $normalized['time_to_be_confirmed']
    || $normalized['external_ticket_url'] !== $rows[0]['source_url']) {
    throw new RuntimeException('Movistar Arena session did not pass the shared publication guard.');
}
$parser = app(EventFeedParser::class);
$parsed = $parser->parse($html, 'movistar-arena-public', MovistarArenaMadridCalendar::URL, $defaults);
if (count($parsed) !== 2 || $parser->reviewedExclusions() !== 7) {
    throw new RuntimeException('Movistar Arena fake fetch did not pass the normal source parser.');
}
foreach ([
    ['https://unrelated.example/programacion/', $defaults],
    [MovistarArenaMadridCalendar::URL, [...$defaults, 'city' => 'Barcelona']],
] as [$url, $source]) {
    try {
        $adapter->parse($html, $url, $source, $reference);
        throw new RuntimeException('An unreviewed Movistar Arena origin was accepted.');
    } catch (RuntimeException $exception) {
        if (! str_contains($exception->getMessage(), 'reviewed URL')) throw $exception;
    }
}
echo "PASS Movistar Arena Madrid strict first-party session cards\n";
