<?php

use App\Services\EventSources\AnnouncedEventNormalizer;
use App\Services\EventSources\ConfiguredEventSources;
use App\Services\EventSources\EventFeedParser;
use Illuminate\Contracts\Console\Kernel;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$sources = app(ConfiguredEventSources::class);
$key = 'venue-q931449-c0be453a';
$definition = $sources->definition($key);
if ($definition['format'] !== 'venue-jsonld-calendar'
    || $definition['url'] !== 'https://www.ryman.com/calendar'
    || $definition['default_timezone'] !== 'America/Chicago'
    || ! $sources->model($key, false)->canAutoPublish()) {
    throw new RuntimeException('The reviewed Ryman calendar is not configured safely.');
}
$date = (new DateTimeImmutable('+7 days', new DateTimeZone('America/Chicago')))->setTime(19, 30);
$row = static fn (string $slug, string $venue): array => [
    '@context' => 'https://schema.org', '@type' => 'Event', 'name' => 'Ryman Calendar Test',
    'url' => 'https://www.ryman.com/event/'.$slug,
    'startDate' => $date->format(DATE_ATOM), 'endDate' => $date->modify('+2 hours')->format(DATE_ATOM),
    'eventStatus' => 'https://schema.org/EventScheduled',
    'location' => ['@type' => 'Place', 'name' => $venue,
        'address' => ['@type' => 'PostalAddress', 'streetAddress' => '116 Rep. John Lewis Way North',
            'addressLocality' => 'Nashville', 'addressCountry' => 'US']],
    'image' => 'https://images.discovery-prod.axs.com/2026/12/'.$slug.'.jpg',
];
$html = '<script type="application/ld+json">'.json_encode([
    $row('ryman-show', 'Ryman Auditorium'),
    $row('opry-house-show', 'Grand Ole Opry House'),
], JSON_THROW_ON_ERROR).'</script>';
$rows = app(EventFeedParser::class)->parse($html, 'jsonld', $definition['url'], [
    'timezone' => $definition['default_timezone'], 'country_code' => $definition['default_country_code'],
    'city' => $definition['default_city'], 'allowed_hosts' => $definition['allowed_hosts'],
    'verified_venue_identity' => $definition['verified_venue_identity'],
]);
$accepted = [];
foreach ($rows as $event) {
    try {
        $accepted[] = app(AnnouncedEventNormalizer::class)->normalize($event, $definition);
    } catch (InvalidArgumentException) {
        // The separate Opry House is not the verified Ryman building.
    }
}
if (count($accepted) !== 1 || $accepted[0]['venue_name'] !== 'Ryman Auditorium'
    || $accepted[0]['country_code'] !== 'US' || $accepted[0]['city'] !== 'Nashville'
    || $accepted[0]['artwork_url'] !== 'https://images.discovery-prod.axs.com/2026/12/ryman-show.jpg') {
    throw new RuntimeException('Ryman venue, artwork or offsite row verification failed.');
}
echo "PASS Ryman calendar: correct Nashville zone, official art and offsite venue hold.\n";
