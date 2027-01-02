<?php

use App\Services\EventSources\AnnouncedEventNormalizer;
use App\Services\EventSources\ConfiguredEventSources;
use App\Services\EventSources\EventFeedParser;
use App\Services\EventSources\UniversalSydneyCalendar;
use Illuminate\Contracts\Console\Kernel;

$root = getenv('TRYBE_APP_ROOT') ?: dirname(__DIR__, 2);
require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
set_exception_handler(static function (Throwable $error): void {
    fwrite(STDERR, 'FAIL '.get_class($error).': '.$error->getMessage()."\n");
    exit(1);
});
$assert = static function (bool $value, string $message): void {
    if (! $value) throw new RuntimeException($message);
};
$source = app(ConfiguredEventSources::class)->definition('universal-sydney-official-json');
$assert(($source['format'] ?? null) === 'universal-sydney-public'
    && ($source['url'] ?? null) === UniversalSydneyCalendar::URL
    && ($source['auto_publish'] ?? null) === true, 'The venue feed is not configured to refresh.');
$zone = new DateTimeZone('Australia/Sydney');
$date = (new DateTimeImmutable('now', $zone))->modify('+12 days')->format('Y-m-d');
$event = [
    'id' => 'evt-smoke-123', 'slug' => 'smoke-concert', 'title' => 'Smoke Concert',
    'date' => $date, 'startTime' => '19:30', 'endTime' => '23:00',
    'status' => 'published', 'approvalStatus' => 'approved',
    'coverImage' => 'https://lttqljiwvihatwenlcrh.supabase.co/storage/v1/object/public/universal-media/smoke-concert.jpg',
    'excerpt' => 'A live show at Universal Sydney.',
    'ticketUrl' => 'https://events.humanitix.com/a-different-date',
];
$venue = ['id' => 'venue-universal-sydney', 'name' => 'Universal Sydney',
    'address' => '85–95 Oxford Street, Darlinghurst NSW 2010', 'active' => true];
$body = static fn (array $events, ?array $venues = null): string =>
    json_encode(['venues' => $venues ?? [$venue], 'events' => $events], JSON_THROW_ON_ERROR);
$defaults = ['timezone' => 'Australia/Sydney', 'country_code' => 'AU', 'venue_name' => 'Universal Sydney'];
$adapter = app(UniversalSydneyCalendar::class);
$rows = $adapter->parse($body([$event]), UniversalSydneyCalendar::URL, $defaults);
$assert(count($rows) === 1 && $rows[0]['start_date'] === $date.'T19:30:00'.(new DateTimeImmutable($date.' 19:30', $zone))->format('P')
    && $rows[0]['external_ticket_url'] === 'https://www.universal.sydney/events/smoke-concert',
    'The reviewed date, local clock or date-specific booking destination changed.');
$facts = app(AnnouncedEventNormalizer::class)->normalize($rows[0], $source);
$assert($facts['city'] === 'Sydney' && $facts['country_code'] === 'AU'
    && $facts['artwork_url'] === $event['coverImage'], 'Publication lost official venue identity or poster.');
$parsed = app(EventFeedParser::class)->parse($body([$event]), 'universal-sydney-public', UniversalSydneyCalendar::URL, $defaults);
$assert(count($parsed) === 1, 'The standard source parser lost the reviewed show.');
foreach ([
    [[...$event, 'status' => 'draft']],
    [[...$event, 'approvalStatus' => 'pending']],
    [[...$event, 'coverImage' => 'https://elsewhere.example/poster.jpg']],
    [[...$event, 'coverImage' => 'https://www.universal.sydney/assets/aistudio/generic.png']],
    [[...$event, 'title' => 'Cancelled - Smoke Concert']],
    [[...$event, 'date' => '2026-12-01']],
] as $events) {
    try {
        $adapter->parse($body($events), UniversalSydneyCalendar::URL, $defaults);
        throw new RuntimeException('An unverified or past show was accepted.');
    } catch (RuntimeException $error) {
        $assert(str_contains($error->getMessage(), 'No complete upcoming'), 'A bad show failed for the wrong reason.');
    }
}
try {
    $adapter->parse($body([$event], [[...$venue, 'address' => 'Another venue']]), UniversalSydneyCalendar::URL, $defaults);
    throw new RuntimeException('A conflicting venue was accepted.');
} catch (RuntimeException $error) {
    $assert(str_contains($error->getMessage(), 'reviewed venue'), 'A changed venue failed for the wrong reason.');
}
echo "PASS Universal Sydney current official calendar and venue guards\n";
