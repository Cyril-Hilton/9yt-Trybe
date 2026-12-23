<?php

use App\Services\EventSources\TribeRestCalendar;
use Illuminate\Contracts\Console\Kernel;

$root = getenv('TRYBE_APP_ROOT') ?: dirname(__DIR__, 2);
require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$calendar = new TribeRestCalendar;
$base = 'https://brotfabrik-berlin.de/wp-json/tribe/events/v1/events?start_date=now';
$defaults = ['allowed_hosts' => ['brotfabrik-berlin.de'], 'timezone' => 'Europe/Berlin', 'country_code' => 'DE'];
$rows = $calendar->parse(json_encode(['events' => [], 'total_pages' => 21], JSON_THROW_ON_ERROR), $base.'&page=13', $defaults);
if ($rows !== [] || $calendar->nextPageUrls() !== [$base.'&page=14']) {
    throw new RuntimeException('A verified 21-page calendar failed to advance its bounded cursor.');
}
$dormant = $calendar->parse(json_encode(['events' => [], 'total' => 0, 'total_pages' => 0], JSON_THROW_ON_ERROR),
    $base, $defaults);
if ($dormant !== [] || $calendar->nextPageUrls() !== [] || $calendar->reviewIssues() !== []) {
    throw new RuntimeException('An official calendar with no announced future events was treated as broken.');
}
foreach ([['events' => [], 'total' => 1, 'total_pages' => 0],
    ['events' => [[]], 'total' => 0, 'total_pages' => 0]] as $invalidEmpty) {
    try {
        $calendar->parse(json_encode($invalidEmpty, JSON_THROW_ON_ERROR), $base, $defaults);
        throw new RuntimeException('A contradictory empty calendar was accepted.');
    } catch (RuntimeException $error) {
        if (! str_contains($error->getMessage(), 'outside its bounded scope')) throw $error;
    }
}
try {
    $calendar->parse(json_encode(['events' => [], 'total_pages' => 51], JSON_THROW_ON_ERROR), $base, $defaults);
    throw new RuntimeException('An over-limit calendar was accepted.');
} catch (RuntimeException $error) {
    if (! str_contains($error->getMessage(), 'outside its bounded scope')) throw $error;
}
echo "PASS official REST calendar: page 21 allowed, empty calendar observed, contradictory data and page 51 rejected.\n";
