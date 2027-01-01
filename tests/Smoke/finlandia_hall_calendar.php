<?php

use App\Services\EventSources\AnnouncedEventNormalizer;
use App\Services\EventSources\ConfiguredEventSources;
use App\Services\EventSources\EventFeedParser;
use App\Services\EventSources\FinlandiaHallCalendar;
use App\Services\EventSources\SourceUrlPolicy;
use App\Services\EventSources\VenueCalendarIndex;
use Illuminate\Contracts\Console\Kernel;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$url = 'https://www.finlandiatalo.fi/en/events/verified-show/';
$date = (new DateTimeImmutable('now', new DateTimeZone('Europe/Helsinki')))->modify('+5 days')->setTime(19, 0);
$index = '<a href="'.$url.'">Show</a><a href="https://unrelated.example/events/fake/">Fake</a>';
$links = app(VenueCalendarIndex::class)->details($index, FinlandiaHallCalendar::INDEX, 'www.finlandiatalo.fi');
if ($links !== [$url]) throw new RuntimeException('The official index linked an untrusted event detail.');
$event = [
    '@type' => 'Event', 'name' => 'Verified Show', 'url' => $url,
    'startDate' => $date->format('Y-m-d\TH:i:s').'+00:00',
    'eventStatus' => 'https://schema.org/EventScheduled',
    'image' => ['https://www.finlandiatalo.fi/wp-content/uploads/2026/12/verified-show-poster.webp'],
    'location' => ['name' => 'Finlandia Hall', 'address' => [
        'streetAddress' => 'Mannerheimintie 13e', 'addressLocality' => 'Helsinki', 'addressCountry' => 'FI',
    ]],
    'organizer' => ['url' => 'https://www.finlandiatalo.fi/en'],
];
$shown = $date->format('l j.n.Y').', klo '.$date->format('H.i');
$html = '<html><body><h1 class="entry-title">Verified Show</h1><div class="post-date">'.$shown
    .'</div><div class="event-venue">Finlandia Hall</div><script type="application/ld+json">'
    .json_encode(['@graph' => [$event]], JSON_THROW_ON_ERROR).'</script></body></html>';
$defaults = ['allowed_hosts' => ['www.finlandiatalo.fi'], 'timezone' => 'Europe/Helsinki',
    'country_code' => 'FI', 'only_source_url' => $url];
$rows = app(FinlandiaHallCalendar::class)->parse($html, $url, $defaults);
$dispatched = app(EventFeedParser::class)->parse($html, 'finlandia-hall-public', $url, $defaults);
if (count($rows) !== 1 || count($dispatched) !== 1
    || $rows[0]['start_date'] !== $date->format('Y-m-d\TH:i:sP')
    || $rows[0]['artwork_url'] !== $event['image'][0]) {
    throw new RuntimeException('Finlandia Hall local time or artwork proof failed.');
}
$definition = app(ConfiguredEventSources::class)->definition('finlandia-hall-official');
if ($definition['format'] !== 'finlandia-hall-public') throw new RuntimeException('Finlandia format gate failed.');
$normalized = app(AnnouncedEventNormalizer::class)->normalize($rows[0], $definition);
if (($normalized['country_code'] ?? null) !== 'FI' || $normalized['artwork_url'] !== $event['image'][0]) {
    throw new RuntimeException('Finlandia venue or artwork normalization failed.');
}
$outside = app(FinlandiaHallCalendar::class);
if ($outside->parse(str_replace('<div class="event-venue">Finlandia Hall</div>', '<div class="event-venue">Showroom</div>', $html), $url, $defaults) !== []
    || count($outside->reviewIssues()) !== 1) {
    throw new RuntimeException('An off-room event was not held for review.');
}
$staleYear = app(FinlandiaHallCalendar::class);
if ($staleYear->parse(str_replace('Verified Show', 'Verified Show 2026', $html), $url, $defaults) !== []
    || count($staleYear->reviewIssues()) !== 1) {
    throw new RuntimeException('A conflicting title year was not held for review.');
}
foreach ([
    str_replace('klo 19.00', 'klo 18.00', $html),
    str_replace('Mannerheimintie 13e', 'Wrong Street', $html),
    str_replace('verified-show-poster.webp', 'generic-logo.webp', $html),
] as $body) {
    $held = app(FinlandiaHallCalendar::class);
    if ($held->parse($body, $url, $defaults) !== [] || count($held->reviewIssues()) !== 1) {
        throw new RuntimeException('A mismatched Finlandia event was not held for review.');
    }
}
foreach ([['https://unrelated.example/events/verified-show/', $html]] as [$candidate, $body]) {
    try {
        app(FinlandiaHallCalendar::class)->parse($body, $candidate, $defaults);
        throw new RuntimeException('An altered Finlandia Hall show was accepted.');
    } catch (RuntimeException $error) {
        if ($error->getMessage() === 'An altered Finlandia Hall show was accepted.') throw $error;
    }
}
echo "Finlandia Hall official calendar proof passed.\n";
