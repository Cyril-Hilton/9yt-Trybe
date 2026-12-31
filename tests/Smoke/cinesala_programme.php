<?php

use App\Services\EventSources\CinesalaProgramme;
use App\Services\EventSources\ConfiguredEventSources;
use App\Services\EventSources\EventFeedParser;
use Illuminate\Contracts\Console\Kernel;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$definition = app(ConfiguredEventSources::class)->definition('cinesala-sao-paulo-official');
$defaults = [
    'timezone' => $definition['default_timezone'], 'country_code' => $definition['default_country_code'],
    'city' => $definition['default_city'], 'venue_name' => $definition['default_venue_name'],
    'allowed_hosts' => $definition['allowed_hosts'], 'verified_venue_identity' => $definition['verified_venue_identity'],
];
$posterA = 'https://images.squarespace-cdn.com/content/v1/540e5d44e4b03111c0805763/abc/duna_poster.jpg';
$posterB = 'https://images.squarespace-cdn.com/content/v1/540e5d44e4b03111c0805763/def/covarde_poster.jpg';
$venue = '<script type="application/ld+json">'.json_encode(['name' => 'CINESALA',
    'address' => "Rua Fradique Coutinho, 361\nSão Paulo, SP\nBrazil"], JSON_THROW_ON_ERROR).'</script>';
$film = static fn (string $title, string $image): string => '<div class="row sqs-row">'
    .'<div class="col"><img data-src="'.$image.'"></div><div class="col">'
    .'<h2>'.$title.'</h2><h3>*Dia 01/01, não haverá sessão.</h3></div></div>';
$html = '<!doctype html><html><head>'.$venue.'</head><body>'
    .'<h1>FILMEs EM CARTAZ DE 01 a 03 de janeiro</h1>'
    .$film('Duna - Parte 3 - 13h*', $posterA)
    .$film('Covarde - 15h40*', $posterB).'</body></html>';
$reader = app(CinesalaProgramme::class);
$rows = $reader->fromHtml($html, new DateTimeImmutable('2026-12-31T12:00:00-03:00'));
if (count($rows) !== 4 || str_contains(implode('|', array_column($rows, 'start_date')), '2027-01-01')
    || $rows[0]['start_date'] !== '2027-01-02T13:00:00-03:00'
    || $rows[1]['artwork_url'] !== $posterB.'?format=750w') {
    throw new RuntimeException('The weekly programme lost its film times, exclusion, poster or January year.');
}
$body = json_encode(['events' => $rows, 'review_issues' => []], JSON_THROW_ON_ERROR);
$parsed = app(EventFeedParser::class)->parse($body, 'cinesala-programme', CinesalaProgramme::URL, $defaults);
if (count($parsed) !== 4 || $parsed[0]['country_code'] !== 'BR') {
    throw new RuntimeException('The reviewed Cinesala projection was not accepted by the shared parser.');
}
$forged = $rows;
$forged[0]['venue_name'] = 'Another venue';
try {
    $reader->parse(json_encode(['events' => $forged, 'review_issues' => []]), CinesalaProgramme::URL, $defaults);
    throw new RuntimeException('A forged venue was accepted.');
} catch (RuntimeException $error) {
    if ($error->getMessage() === 'A forged venue was accepted.') throw $error;
}
if (count($reader->fromHtml(str_replace($posterA, 'https://other.example/poster.jpg', $html),
    new DateTimeImmutable('2026-12-31T12:00:00-03:00'))) !== 2) {
    throw new RuntimeException('A foreign film poster was accepted.');
}
try {
    $reader->fromHtml(str_replace('Fradique Coutinho, 361', 'Another street', $html),
        new DateTimeImmutable('2026-12-31T12:00:00-03:00'));
    throw new RuntimeException('A changed official address was accepted.');
} catch (RuntimeException $error) {
    if ($error->getMessage() === 'A changed official address was accepted.') throw $error;
}
echo "Cinesala official weekly programme smoke passed.\n";
