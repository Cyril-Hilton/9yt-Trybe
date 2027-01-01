<?php

use App\Services\EventSources\ConfiguredEventSources;
use App\Services\EventSources\EventFeedParser;
use App\Services\EventSources\EventSourceFetcher;
use App\Services\EventSources\FilmhausSaarbrueckenCalendar;
use App\Services\EventSources\PublicHostResolver;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Http;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
set_exception_handler(static function (Throwable $exception): void {
    fwrite(STDERR, 'FAIL '.get_class($exception).': '.$exception->getMessage()."\n");
    exit(1);
});
config(['cache.default' => 'array']);
$reference = new DateTimeImmutable('now', new DateTimeZone('Europe/Berlin'));
$dateA = $reference->modify('+7 days')->setTime(17, 0);
$dateB = $dateA->modify('+1 day')->setTime(20, 0);
$definition = app(ConfiguredEventSources::class)->definition('filmhaus-saarbruecken-official');
$defaults = [
    'timezone' => $definition['default_timezone'], 'country_code' => $definition['default_country_code'],
    'city' => $definition['default_city'], 'venue_name' => $definition['default_venue_name'],
    'allowed_hosts' => $definition['allowed_hosts'], 'verified_venue_identity' => $definition['verified_venue_identity'],
];
$contact = '<!doctype html><html><body><p>Filmhaus Mainzer Straße 8 66111 Saarbrücken</p></body></html>';
$filmA = 'https://filmhaus-sb.de/programm/film/we-are-all-strangers';
$filmB = 'https://filmhaus-sb.de/programm/film/mary-poppins';
$posterA = 'https://cdn.cineweb.de/media/filmbilder/1600/421001/4.jpg';
$posterB = 'https://cdn.cineweb.de/media/kinofilmbilder/solar/landscape/1600/82200_1793799974.jpg';
$screening = static fn (string $name, string $date, string $url): array => [
    '@context' => 'https://schema.org', '@type' => 'ScreeningEvent', 'name' => $name,
    'startDate' => $date, 'location' => ['@type' => 'MovieTheater', 'name' => 'Filmhaus Saarbrücken'],
    'workPresented' => ['@type' => 'Movie', 'name' => $name],
    'offers' => ['@type' => 'Offer', 'url' => $url, 'availability' => 'https://schema.org/InStock'],
    'eventStatus' => 'https://schema.org/EventScheduled',
];
$index = '<!doctype html><title>Filmhaus Saarbrücken Programm</title><script type="application/ld+json">'
    .json_encode([
        $screening('We Are All Strangers', $dateA->format(DATE_ATOM), $filmA),
        $screening('Mary Poppins', $dateB->format(DATE_ATOM), $filmB),
    ], JSON_THROW_ON_ERROR).'</script>';
$detail = static fn (string $title, string $image): string => '<!doctype html><title>'.$title.' – Filmhaus Saarbrücken</title>'
    .'<h1>'.$title.'</h1><div class="movie-stage__picture ratio"><img src="'.$image.'"></div>';
$adapter = app(FilmhausSaarbrueckenCalendar::class);
$rows = $adapter->fromPages($contact, $index, [$filmA => $posterA, $filmB => $posterB],
    $reference);
if (count($rows) !== 2 || $rows[0]['start_date'] !== $dateA->format(DATE_ATOM)
    || $rows[1]['artwork_url'] !== $posterB || $rows[1]['venue_name'] !== 'Filmhaus Saarbrücken') {
    throw new RuntimeException('The film projection lost exact times, title or specific film artwork.');
}
$body = json_encode(['events' => $rows, 'review_issues' => []], JSON_THROW_ON_ERROR);
$parsed = app(EventFeedParser::class)->parse($body, 'filmhaus-sb-public', FilmhausSaarbrueckenCalendar::URL, $defaults);
if (count($parsed) !== 2 || $parsed[1]['external_ticket_url'] !== $filmB) {
    throw new RuntimeException('The official film projection was not checked by the parser registry.');
}
$wrongVenue = $rows;
$wrongVenue[0]['venue_address'] = 'Another cinema';
try {
    $adapter->parse(json_encode(['events' => $wrongVenue, 'review_issues' => []]), FilmhausSaarbrueckenCalendar::URL, $defaults);
    throw new RuntimeException('A forged venue was accepted.');
} catch (RuntimeException $exception) {
    if ($exception->getMessage() === 'A forged venue was accepted.') throw $exception;
}
if (count($adapter->fromPages($contact, $index, [$filmA => $posterA], $reference)) !== 1) {
    throw new RuntimeException('A screening with no verified film poster was accepted.');
}
try {
    $adapter->fromPages(str_replace('Mainzer Straße 8', 'Another street', $contact), $index,
        [$filmA => $posterA, $filmB => $posterB]);
    throw new RuntimeException('A changed official contact address was accepted.');
} catch (RuntimeException $exception) {
    if ($exception->getMessage() === 'A changed official contact address was accepted.') throw $exception;
}

$app->instance(PublicHostResolver::class, new class extends PublicHostResolver {
    public function resolve(string $host): array { return ['8.8.8.8']; }
});
Http::preventStrayRequests();
Http::fake([
    'filmhaus-sb.de/mehr/anfahrt-kontakt' => Http::response($contact),
    'filmhaus-sb.de/programm/film/we-are-all-strangers' => Http::response($detail('We Are All Strangers', $posterA)),
    'filmhaus-sb.de/programm/film/mary-poppins' => Http::response($detail('Mary Poppins', $posterB)),
    'filmhaus-sb.de/programm' => Http::response($index),
]);
$projected = app(EventSourceFetcher::class)->fetch([...$definition, '_timeout' => 20, '_dry_run' => true]);
if (count(app(EventFeedParser::class)->parse($projected, 'filmhaus-sb-public', FilmhausSaarbrueckenCalendar::URL, $defaults)) !== 2) {
    throw new RuntimeException('The bounded official film and poster fetch failed.');
}
Http::assertSentCount(4);

echo "Filmhaus Saarbrücken official calendar smoke passed.\n";
