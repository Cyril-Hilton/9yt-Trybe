<?php

use App\Services\EventSources\AnnouncedEventNormalizer;
use App\Services\EventSources\CineamoCalendar;
use App\Services\EventSources\ConfiguredEventSources;
use App\Services\EventSources\EventFeedParser;
use Illuminate\Contracts\Console\Kernel;

$root = getenv('TRYBE_APP_ROOT') ?: dirname(__DIR__, 2);
require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
set_exception_handler(static function (Throwable $error): void {
    fwrite(STDERR, 'FAIL '.get_class($error).': '.$error->getMessage()."\n");
    exit(1);
});
$check = static function (bool $ok, string $reason): void {
    if (! $ok) throw new RuntimeException($reason);
};
$definition = app(ConfiguredEventSources::class)->definition('kino-solln-official');
$defaults = [
    'timezone' => $definition['default_timezone'], 'country_code' => $definition['default_country_code'],
    'city' => $definition['default_city'], 'venue_name' => $definition['default_venue_name'],
    'verified_venue_identity' => $definition['verified_venue_identity'],
    'allowed_hosts' => $definition['allowed_hosts'], 'cineamo_cinema_id' => $definition['cineamo_cinema_id'],
];
$date = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->modify('+30 days')->setTime(18, 30);
$place = ['@type' => 'MovieTheater', 'url' => 'https://www.kinosolln.de', 'name' => 'Kino Solln',
    'address' => ['streetAddress' => 'Sollner Straße 43a', 'postalCode' => '81479',
        'addressLocality' => 'München', 'addressCountry' => 'DE'],
    'geo' => ['latitude' => 48.08081818, 'longitude' => 11.52639008]];
$contents = [
    ['id' => 101, 'title' => 'First Reviewed Film', 'posterImage' => 'https://image.tmdb.org/t/p/original/first-reviewed.jpg'],
    ['id' => 102, 'title' => 'Second Reviewed Film', 'posterImage' => 'https://cdn.cineamo.com/content-poster-image/aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee'],
];
$showings = [
    ['id' => 501, 'contentId' => 101, 'cinemaId' => 1306, 'state' => 'scheduled',
        'startDatetime' => $date->format('Y-m-d\TH:i:s\Z')],
    ['id' => 502, 'contentId' => 102, 'cinemaId' => 1306, 'state' => 'scheduled',
        'startDatetime' => $date->modify('+1 day')->format('Y-m-d\TH:i:s\Z')],
];
$html = static function (array $place, array $contents, array $showings): string {
    $packet = '8d:'.json_encode(['allContents' => $contents, 'initialShowings' => $showings], JSON_THROW_ON_ERROR);
    return '<html><head><script type="application/ld+json">'
        .json_encode(['@context' => 'https://schema.org', '@graph' => [$place]], JSON_THROW_ON_ERROR)
        .'</script></head><body><script>self.__next_f.push('
        .json_encode([1, $packet], JSON_THROW_ON_ERROR | JSON_HEX_TAG).')</script></body></html>';
};
$parser = app(EventFeedParser::class);
$rows = $parser->parse($html($place, $contents, $showings), 'cineamo-programme', $definition['url'], $defaults);
$check(count($rows) === 2 && $rows[0]['source_url'] === 'https://www.kinosolln.de/de/programm/101/501'
    && $rows[1]['source_url'] === 'https://www.kinosolln.de/de/programm/102/502',
    'Two exact first-party showtime URLs were not preserved.');
$facts = app(AnnouncedEventNormalizer::class)->normalize($rows[0], $definition);
$check($facts['city'] === 'München' && $facts['country_code'] === 'DE'
    && $facts['artwork_url'] === $contents[0]['posterImage']
    && $facts['timezone'] === 'Europe/Berlin', 'The shared event publisher lost verified cinema facts.');
$badShowings = [...$showings, ['id' => 503, 'contentId' => 101, 'cinemaId' => 999,
    'state' => 'scheduled', 'startDatetime' => $date->format('Y-m-d\TH:i:s\Z')]];
$check(count($parser->parse($html($place, $contents, $badShowings), 'cineamo-programme',
    $definition['url'], $defaults)) === 2 && $parser->reviewIssues() !== [],
    'A showing for another cinema passed the venue guard.');
$badPlace = $place;
$badPlace['geo']['latitude'] = 49.0;
try {
    $parser->parse($html($badPlace, $contents, $showings), 'cineamo-programme', $definition['url'], $defaults);
    throw new RuntimeException('A different physical venue was admitted.');
} catch (RuntimeException $error) {
    $check(str_contains($error->getMessage(), 'independent venue claim'),
        'The conflicting address/coordinates test failed for an unrelated reason.');
}
$badContents = $contents;
$badContents[0]['posterImage'] = 'https://other.example.com/stolen.jpg';
try {
    $parser->parse($html($place, $badContents, $showings), 'cineamo-programme', $definition['url'], $defaults);
    throw new RuntimeException('A foreign poster was admitted.');
} catch (RuntimeException $error) {
    $check(str_contains($error->getMessage(), 'Fewer than two'),
        'The foreign artwork test failed for an unrelated reason.');
}
echo "Cineamo programme smoke passed\n";
