<?php

use App\Services\EventSources\EventFeedParser;
use Illuminate\Contracts\Console\Kernel;

$root = getenv('TRYBE_APP_ROOT') ?: dirname(__DIR__, 2);
require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$makeEvent = static function (int $id, string $start, string $end): string {
    return "BEGIN:VEVENT\nUID:official-$id\nDTSTART:$start\nDTEND:$end\n"
        ."SUMMARY:Official show $id\nCATEGORIES:Live Show\nGEO:47.04;-122.89\n"
        ."LOCATION:Official Hall, Olympia\nURL:https://official.example.com/events/$id\nEND:VEVENT\n";
};
$body = "BEGIN:VCALENDAR\n";
for ($id = 1; $id <= 1043; $id++) {
    $body .= $makeEvent($id, '20200101T190000Z', '20200101T210000Z');
}
$start = gmdate('Ymd\THis\Z', time() + 5 * 86400);
$end = gmdate('Ymd\THis\Z', time() + 5 * 86400 + 7200);
$body .= $makeEvent(1044, $start, $end)."END:VCALENDAR\n";
$defaults = ['organizer_calendar' => true, 'timezone' => 'UTC',
    'allowed_hosts' => ['official.example.com'], 'venue_name' => 'Official Hall',
    'organizer_geo_anchor' => ['latitude' => 47.04, 'longitude' => -122.89],
    'include_categories' => ['Live Show']];
$rows = app(EventFeedParser::class)->parse($body, 'ics', 'https://official.example.com/events.ics', $defaults);
if (count($rows) !== 1 || $rows[0]['id'] !== 'official-1044') {
    throw new RuntimeException('The bounded organizer calendar discarded its one current verified announcement.');
}
$oversized = substr($body, 0, -strlen("END:VCALENDAR\n"));
for ($id = 1045; $id <= 1501; $id++) {
    $oversized .= $makeEvent($id, '20200101T190000Z', '20200101T210000Z');
}
$oversized .= "END:VCALENDAR\n";
$rejected = false;
try {
    app(EventFeedParser::class)->parse($oversized, 'ics', 'https://official.example.com/events.ics', $defaults);
} catch (RuntimeException $exception) {
    $rejected = str_contains($exception->getMessage(), 'event limit');
}
if (! $rejected) {
    throw new RuntimeException('The organizer feed raw scan lost its 1,500-entry safety bound.');
}
echo "iCalendar history limit smoke passed.\n";
