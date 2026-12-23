<?php

// A synthetic, no-write proof that an official venue's hinted REST calendar
// can establish two distinct future cultural announcements, but not a
// different venue's announcements.
$root = getenv('TRYBE_APP_ROOT') ?: dirname(__DIR__, 2);
require $root.'/vendor/autoload.php';
if ($staged = getenv('TRYBE_STAGED_UPGRADE')) {
    require $staged;
}
if ($staged = getenv('TRYBE_STAGED_VERIFIER')) {
    require $staged;
}
$app = require $root.'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Services\EventSources\PublicHostResolver;
use App\Services\EventSources\VenueCalendarVerifier;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

config(['cache.default' => 'array']);
$app->instance(PublicHostResolver::class, new class extends PublicHostResolver {
    public function resolve(string $host): array { return ['8.8.8.8']; }
});
$venue = ['id' => 'Q123456', 'name' => 'Verified Club', 'aliases' => [],
    'website' => 'https://verified.example.com/', 'country_code' => 'US',
    'country_name' => 'United States', 'latitude' => 42.37, 'longitude' => -71.12];
$place = ['@type' => 'MusicVenue', 'name' => 'Verified Club',
    'address' => ['addressCountry' => 'United States', 'addressLocality' => 'Cambridge'],
    'geo' => ['latitude' => 42.37, 'longitude' => -71.12]];
$html = '<html><title>Verified Club</title><body><div class="tribe-events">Calendar</div>'
    .'<script type="application/ld+json">'.json_encode($place, JSON_THROW_ON_ERROR).'</script></body></html>';
$zoneKey = 'events:verified-venue-timezone:v1:'.hash('sha256', sprintf('%.5f,%.5f', 42.37, -71.12));
Cache::put($zoneKey, ['name' => 'America/New_York', 'provider' => 'test'], now()->addMinute());
$start = new DateTimeImmutable('2027-01-20 20:00:00', new DateTimeZone('America/New_York'));
$end = $start->modify('+2 hours');
$event = static fn (int $id, string $venueName) => [
    'id' => $id, 'status' => 'publish', 'all_day' => false, 'title' => 'Concert '.$id,
    'url' => 'https://verified.example.com/event/concert-'.$id.'/',
    'start_date' => $start->format('Y-m-d H:i:s'),
    'utc_start_date' => $start->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s'),
    'end_date' => $end->format('Y-m-d H:i:s'),
    'utc_end_date' => $end->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s'),
    'timezone' => 'America/New_York',
    'venue' => ['venue' => $venueName, 'address' => '1 Main Street',
        'city' => 'Cambridge', 'country' => 'United States'],
    'categories' => [['name' => 'Concert']],
    'image' => ['url' => 'https://verified.example.com/concert-'.$id.'.jpg'],
];
$run = static function (array $events, bool $contactFirst = false) use ($html, $venue): array {
    Http::swap(new Factory);
    Http::preventStrayRequests();
    $json = json_encode(['total_pages' => 1, 'events' => $events], JSON_THROW_ON_ERROR);
    Http::fake(fn ($request) => Http::response(str_contains($request->url(), '/wp-json/tribe/events/v1/events')
        ? $json : ($contactFirst && parse_url($request->url(), PHP_URL_PATH) === '/'
            ? '<html><title>Verified Club</title><body><div class="tribe-events">Calendar</div><a href="/contact">Contact</a></body></html>'
            : ($contactFirst ? str_replace('<div class="tribe-events">Calendar</div>', '', $html) : $html))));
    return app(VenueCalendarVerifier::class)->verify($venue, microtime(true) + 15, true);
};
try {
    $proof = $run([$event(1, 'Verified Club'), $event(2, 'Verified Club'), $event(3, 'Other Club')]);
    if (($proof['definition']['format'] ?? null) !== 'tribe-rest' || count($proof['rows'] ?? []) !== 2
        || ($proof['evidence']['rest_venue_event_count'] ?? 0) !== 2) {
        throw new RuntimeException('The valid official feed did not retain exactly two venue-bound shows.');
    }
    $contactProof = $run([$event(1, 'Verified Club'), $event(2, 'Verified Club')], true);
    if (($contactProof['definition']['format'] ?? null) !== 'tribe-rest'
        || count($contactProof['rows'] ?? []) !== 2) {
        throw new RuntimeException('A homepage hint was lost before the contact page verified venue identity.');
    }
    echo "tribe discovery: venue-bound shows accepted, unrelated show rejected, contact-page identity retained\n";
} finally {
    Cache::forget($zoneKey);
}
