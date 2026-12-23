<?php

require_once getenv('TRYBE_TEST_CLASS') ?: (getenv('TRYBE_TEST_ROOT')
    ? rtrim(getenv('TRYBE_TEST_ROOT'), '/').'/app/Services/EventSources/TribeRestCalendar.php'
    : dirname(__DIR__, 2).'/app/Services/EventSources/TribeRestCalendar.php');
require_once getenv('TRYBE_TEST_ROOT')
    ? rtrim(getenv('TRYBE_TEST_ROOT'), '/').'/app/Services/EventSources/VerifiedVenueIdentity.php'
    : dirname(__DIR__, 2).'/app/Services/EventSources/VerifiedVenueIdentity.php';

use App\Services\EventSources\TribeRestCalendar;

$assert = static function (bool $condition, string $message): void {
    if (! $condition) {
        throw new RuntimeException($message);
    }
};

$cases = [
    ['theater-treptower-park.de', 'termin', 'Europe/Berlin', 'DE', 'Deutschland', 'Figurentheater Grashüpfer'],
    ['www.romecapitol.com', 'live-event', 'America/New_York', 'US', 'United States', 'Rome Capitol Theatre'],
    ['brotfabrik-berlin.de', 'veranstaltung', 'Europe/Berlin', 'DE', 'Germany', 'KINO Brotfabrik'],
    ['petittheatre.org', 'evenement', 'America/Toronto', 'CA', 'Canada', 'Petit Théatre du Vieux Noranda'],
];
foreach ($cases as [$host, $path, $zone, $code, $country, $venueName]) {
    $local = (new DateTimeImmutable('now', new DateTimeZone($zone)))->modify('+15 days')->setTime(19, 0);
    $end = $local->modify('+2 hours');
    $event = [
        'id' => 12, 'status' => 'publish', 'all_day' => false, 'title' => 'Verified venue performance',
        'url' => "https://{$host}/{$path}/verified-venue-performance/",
        'start_date' => $local->format('Y-m-d H:i:s'),
        'utc_start_date' => $local->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s'),
        'end_date' => $end->format('Y-m-d H:i:s'),
        'utc_end_date' => $end->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s'),
        'timezone' => $zone,
        'venue' => ['venue' => $venueName, 'address' => '1 Venue Road', 'city' => 'City', 'country' => $country],
        'image' => ['url' => "https://{$host}/event.jpg"],
    ];
    $url = "https://{$host}/wp-json/tribe/events/v1/events?start_date=now";
    $defaults = ['allowed_hosts' => [$host], 'timezone' => $zone, 'country_code' => $code,
        'country_names' => [$country]];
    $parser = new TribeRestCalendar();
    $body = static fn (array $item) => json_encode(['events' => [$item], 'total_pages' => 1], JSON_THROW_ON_ERROR);
    $assert(count($parser->parse($body($event), $url, $defaults)) === 1, "{$path} official event was rejected.");
    $preserved = $parser->parse($body($event), $url, [...$defaults, 'event_id_from_url' => true]);
    $assert(($preserved[0]['id'] ?? null) === $event['url'], "{$path} did not preserve the verified source identity.");
    if ($path === 'termin') {
        $datedUrl = "https://{$host}/{$path}/verified-venue-performance/".$local->format('Y-m-d').'/2/';
        $assert(($parser->parse($body([...$event, 'url' => $datedUrl]), $url, $defaults)[0]['source_url'] ?? null) === $datedUrl,
            'A dated recurring performance URL was rejected.');
    }
    $assert($parser->parse($body([...$event, 'url' => "https://{$host}/unreviewed/verified-venue-performance/"]), $url, $defaults) === [],
        "{$path} accepted an unrelated URL path.");
    $assert($parser->parse($body([...$event, 'venue' => [...$event['venue'], 'country' => 'Other']]), $url, $defaults) === [],
        "{$path} accepted a conflicting country.");
    if ($path === 'evenement') {
        $pinned = [...$defaults, 'verified_venue_street' => '1 Venue Road', 'verified_venue_city' => 'City'];
        $assert(count($parser->parse($body($event), $url, $pinned)) === 1,
            'The verified French-language event path and address were rejected.');
        $assert($parser->parse($body([...$event, 'venue' => [...$event['venue'], 'address' => '99 Other Road']]), $url, $pinned) === [],
            'An event at a different street was accepted.');
        $assert($parser->parse($body([...$event, 'venue' => [...$event['venue'], 'city' => 'Other City']]), $url, $pinned) === [],
            'An event in a different city was accepted.');
    }
}

echo "Verified official REST paths and rejection guards passed.\n";
