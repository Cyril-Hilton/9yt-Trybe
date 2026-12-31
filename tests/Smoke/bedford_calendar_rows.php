<?php

use App\Services\EventSources\AnnouncedEventNormalizer;
use App\Services\EventSources\ConfiguredEventSources;
use App\Services\EventSources\EventFeedParser;
use Illuminate\Contracts\Console\Kernel;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$sources = app(ConfiguredEventSources::class);
$key = 'venue-q4879140-ea5e73a5';
$definition = $sources->definition($key);
if ($definition['format'] !== 'venue-jsonld-calendar' || ! $sources->model($key, false)->canAutoPublish()) {
    throw new RuntimeException('The verified Bedford venue calendar is not ready for publication.');
}
$date = (new DateTimeImmutable('+7 days', new DateTimeZone('Europe/London')))->setTime(19, 30);
$venue = ['@type' => 'Place', 'name' => 'Bedford Esquires',
    'address' => ['@type' => 'PostalAddress', 'streetAddress' => '60A Bromham Road',
        'addressLocality' => 'Bedford', 'addressCountry' => 'United Kingdom']];
$row = static fn ($slug, $title, $place) => [
    '@context' => 'https://schema.org', '@type' => 'Event', 'name' => $title,
    'url' => 'https://www.bedfordesquires.co.uk/events/'.$slug.'/',
    'startDate' => $date->format(DATE_ATOM), 'endDate' => $date->modify('+3 hours')->format(DATE_ATOM),
    'eventStatus' => 'https://schema.org/EventScheduled', 'location' => $place,
    'image' => 'https://www.bedfordesquires.co.uk/wp-content/uploads/2026/12/'.$slug.'.jpg',
];
$html = '<title>Bedford Esquires Events</title><script type="application/ld+json">'
    .json_encode([$row('official-show', 'Official Show', $venue),
        $row('second-show', 'Second Show', $venue),
        $row('offsite-show', 'Offsite Show', ['@type' => 'Place', 'name' => 'Another Venue',
            'address' => ['streetAddress' => '40 Other Road', 'addressLocality' => 'Bedford',
                'addressCountry' => 'United Kingdom']])], JSON_THROW_ON_ERROR).'</script>';
$parser = app(EventFeedParser::class);
$rows = $parser->parse($html, 'jsonld', $definition['url'], [
    'timezone' => $definition['default_timezone'], 'country_code' => $definition['default_country_code'],
    'city' => $definition['default_city'], 'allowed_hosts' => $definition['allowed_hosts'],
    'verified_venue_identity' => $definition['verified_venue_identity'],
]);
$accepted = [];
foreach ($rows as $event) {
    try {
        $accepted[] = app(AnnouncedEventNormalizer::class)->normalize($event, $definition);
    } catch (InvalidArgumentException) {
        // A structured row without the verified Bedford venue remains review-only.
    }
}
if (count($accepted) !== 2 || $accepted[0]['venue_name'] !== 'Bedford Esquires'
    || $accepted[1]['venue_name'] !== 'Bedford Esquires'
    || $accepted[0]['country_code'] !== 'GB') {
    throw new RuntimeException('Venue-bound Bedford calendar rows or the offsite exclusion changed.');
}
echo "PASS Bedford calendar: first-party Event rows, specific art, verified venue and offsite hold.\n";
