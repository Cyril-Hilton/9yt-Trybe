<?php

require_once getenv('TRYBE_TEST_CLASS') ?: dirname(__DIR__, 2).'/app/Services/EventSources/GrieghallenCalendar.php';
require_once getenv('TRYBE_TEST_ROOT')
    ? rtrim(getenv('TRYBE_TEST_ROOT'), '/').'/vendor/autoload.php'
    : dirname(__DIR__, 2).'/vendor/autoload.php';

use App\Services\EventSources\GrieghallenCalendar;

$source = ['allowed_hosts' => ['www.grieghallen.no'], 'timezone' => 'Europe/Oslo',
    'country_code' => 'NO', 'verified_venue_identity' => ['name' => 'Grieghallen']];
$utc = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->modify('+18 days')->setTime(18, 0);
$local = $utc->setTimezone(new DateTimeZone('Europe/Oslo'));
$show = static function (int $id, string $path, string $first, ?array $status = null) use ($utc, $local): array {
    return ['id' => $id, 'name' => 'Bergen Jazz Night', 'url' => $path,
        'image' => '1782385658/bergen-jazz-night.png',
        'eventDatesList' => [['id' => str_repeat('a', 32), 'dateTime' => $utc->format('Y-m-d\TH:i:s').'.000000Z',
            'ticketUrl' => 'https://www.ticketmaster.no/event/12345']],
        'firstEventDate' => $first, 'lastEventDate' => $local->format('Y-m-d H:i:s'),
        'ticketStatus' => $status, 'fullDayFrom' => null, 'fullDayTo' => null,
        'showAnyways' => false];
};
$body = '<script>window.backendData = { netflex: { cdnUrl: "st-3e7unmpj5a.nf.cdn.netflexapp.com" }, '
    .'grieghallen: { eventListing: { events: '.json_encode([
        $show(41, '/en/events/bergen-jazz-night/', $local->format('Y-m-d H:i:s')),
        $show(42, '/en/events/sold-out-show/', $local->format('Y-m-d H:i:s'), ['type' => 'danger']),
        $show(43, '/en/events/wrong-time/', '2027-01-01 09:00:00'),
        $show(44, 'https://offsite.example/show/', $local->format('Y-m-d H:i:s')),
    ], JSON_THROW_ON_ERROR).' } } };</script>';
$parser = new GrieghallenCalendar;
$rows = $parser->parse($body, GrieghallenCalendar::URL, $source);
if (count($rows) !== 1 || $rows[0]['country_code'] !== 'NO'
    || $rows[0]['start_date'] !== $local->format(DATE_ATOM)
    || $rows[0]['venue_name'] !== 'Grieghallen'
    || ! str_contains($rows[0]['artwork_url'], '/media/rc/1200x630/')) {
    throw new RuntimeException('The official calendar admitted an invalid show or lost venue/time/artwork evidence.');
}
$changedOriginHeld = false;
try {
    $parser->parse($body, 'https://unrelated.example/events/', $source);
} catch (RuntimeException) {
    $changedOriginHeld = true;
}
if (! $changedOriginHeld) throw new RuntimeException('A changed calendar origin was accepted.');
echo "Grieghallen official calendar proof passed.\n";
