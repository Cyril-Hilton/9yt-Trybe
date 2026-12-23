<?php

$root = getenv('TRYBE_APP_ROOT') ?: dirname(__DIR__, 2);
require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Services\EventSources\AnnouncedEventNormalizer;
use App\Services\EventSources\ConfiguredEventSources;
use App\Services\EventSources\RivieraTheatreCalendar;

$definition = app(ConfiguredEventSources::class)->definition('riviera-theatre-north-tonawanda');
$defaults = ['timezone' => $definition['default_timezone'], 'country_code' => $definition['default_country_code'],
    'city' => $definition['default_city'], 'venue_name' => $definition['default_venue_name']];
$artwork = 'https://cdn.prod.website-files.com/6ace260867720d8933eeb3a1/abc_Event.webp';
$fixture = static fn (string $alt, string $date = 'February 8, 2027', string $time = '7:30 pm'): string =>
    '<div data-event-date="'.$date.'" class="collection-item w-dyn-item">'
    .'<h3 class="heading-style-h3">The Riviera Test Show</h3><img src="'.$artwork.'" alt="'.$alt.'">'
    .'<p>Show:</p><p class="is-time">'.$time.'</p>'
    .'<a href="/event/riviera-test-show">More info</a>'
    .'<a href="https://ci.ovationtix.com/35813/production/123456">Buy tickets</a></div>';
$adapter = app(RivieraTheatreCalendar::class);
$rows = $adapter->parse($fixture('The Riviera Test Show at the Riviera Theatre'), RivieraTheatreCalendar::URL, $defaults);
if (count($rows) !== 1 || $rows[0]['start_date'] !== '2027-02-08T19:30:00-05:00'
    || $rows[0]['artwork_url'] !== $artwork || $rows[0]['venue_name'] !== 'Riviera Theatre') {
    throw new RuntimeException('The reviewed Riviera event was not parsed with its local time and artwork.');
}
$normalized = app(AnnouncedEventNormalizer::class)->normalize($rows[0], $definition);
if ($normalized['city'] !== 'North Tonawanda' || $normalized['country_code'] !== 'US'
    || $normalized['artwork_url'] !== $artwork) {
    throw new RuntimeException('The Riviera event did not retain its verified venue and event-specific artwork.');
}
foreach ([$fixture('Generic theatre logo'), $fixture('The Riviera Test Show', 'February 30, 2027'),
    $fixture('The Riviera Test Show', 'February 8, 2027', '7:99 pm')] as $invalid) {
    try {
        $adapter->parse($invalid, RivieraTheatreCalendar::URL, $defaults);
    } catch (RuntimeException) {
        continue;
    }
    throw new RuntimeException('An incomplete or conflicting Riviera card was accepted.');
}
try {
    $adapter->parse($fixture('The Riviera Test Show'), 'https://other.example/events', $defaults);
    throw new RuntimeException('An unreviewed event host was accepted.');
} catch (RuntimeException $exception) {
    if ($exception->getMessage() === 'An unreviewed event host was accepted.') {
        throw $exception;
    }
}

echo "PASS Riviera verified calendar parser and importer guards\n";
