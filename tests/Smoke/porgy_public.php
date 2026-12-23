<?php

use App\Services\EventSources\EventFeedParser;
use App\Services\EventSources\PorgyPublicCalendar;
use App\Services\EventSources\PublicHostResolver;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Cache;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
set_exception_handler(static function (Throwable $error): void {
    fwrite(STDERR, 'FAIL '.$error->getMessage()."\n");
    exit(1);
});
$app->instance(PublicHostResolver::class, new class extends PublicHostResolver {
    public function resolve(string $host): array {
        if ($host !== 'www.porgy.at') throw new RuntimeException('Unexpected host.');
        return ['8.8.8.8'];
    }
});
config(['cache.default' => 'array', 'event_sources.horizon_days' => 1095]);
Http::preventStrayRequests();
$checks = 0;
$assert = static function (bool $condition, string $message) use (&$checks): void {
    if (! $condition) throw new RuntimeException($message);
    $checks++;
};
$index = '<html><title>Porgy &amp; Bess</title><div class="event_list">'
    .'<div class="row event_list"><div class="date">Fri Jan. 15, 2027</div><div class="time">20:30</div>'
    .'<div class="title"><a href="/en/events/13274/">First Jazz Night</a></div></div>'
    .'<div class="row event_list"><div class="date"></div><div class="time">22:30</div>'
    .'<div class="title"><a href="/en/events/13275/">Second Jazz Night</a></div></div></div></html>';
$detail = static fn (int $id) => '<html><meta property="og:image" content="http://www.porgy.at/media/events/2027/'.$id.'.large.jpg">'
    .'<a href="/en/events/export/calendar/'.$id.'.ics">Calendar export</a></html>';
$ics = static fn (int $id, int $hour, string $title, string $location = 'Porgy & Bess\\, Riemergasse 11\\, 1010 Wien') =>
    "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nX-WR-TIMEZONE:Europe/Vienna\r\nBEGIN:VEVENT\r\n"
    ."UID:{$id}@porgy.at\r\nSUMMARY:{$title}\r\nURL:http://www.porgy.at/en/events/{$id}/\r\n"
    .sprintf("DTSTART;TZID=Europe/Vienna:20270115T%02d3000\r\n", $hour)
    .sprintf("DTEND;TZID=Europe/Vienna:20270116T%02d3000\r\n", $hour === 20 ? 0 : 2)
    ."LOCATION:{$location}\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n";
$payloads = [
    '/en/events/13274/' => $detail(13274),
    '/en/events/13275/' => $detail(13275),
    '/en/events/export/calendar/13274.ics' => $ics(13274, 20, 'First Jazz Night'),
    '/en/events/export/calendar/13275.ics' => $ics(13275, 22, 'Second Jazz Night'),
];
$fake = static function (array $files): void {
    Http::swap(new Factory);
    Http::preventStrayRequests();
    Http::fake(static fn ($request) => Http::response($files[parse_url($request->url(), PHP_URL_PATH)] ?? '',
        isset($files[parse_url($request->url(), PHP_URL_PATH)]) ? 200 : 404));
};
$defaults = ['timezone' => 'Europe/Vienna', 'country_code' => 'AT', 'city' => 'Vienna',
    'allowed_hosts' => ['www.porgy.at'], 'venue_name' => 'Jazz- & Music-Club Porgy & Bess',
    '_deadline' => microtime(true) + 20];
$fake($payloads);
$parser = app(EventFeedParser::class);
$rows = $parser->parse($index, 'porgy-public', PorgyPublicCalendar::INDEX, $defaults);
$assert(count($rows) === 2 && $rows[0]['id'] === '13274@porgy.at' && $rows[1]['id'] === '13275@porgy.at',
    'Same-day official index events were not independently matched to their ICS exports.');
$assert($rows[0]['artwork_url'] === 'https://www.porgy.at/media/events/2027/13274.large.jpg'
    && $rows[1]['artwork_url'] === 'https://www.porgy.at/media/events/2027/13275.large.jpg',
    'Specific publisher images were not retained over HTTPS.');
$fake([...$payloads, '/en/events/export/calendar/13275.ics' => $ics(13275, 22, 'Second Jazz Night', 'Other Venue\\, 9 Street\\, 1010 Wien')]);
$rows = $parser->parse($index, 'porgy-public', PorgyPublicCalendar::INDEX,
    [...$defaults, '_deadline' => microtime(true) + 20]);
$assert(count($rows) === 1 && $parser->reviewIssues() !== [], 'A calendar export with another venue was published.');
$fake($payloads);
$rows = $parser->parse($index, 'porgy-public', PorgyPublicCalendar::INDEX,
    [...$defaults, '_deadline' => microtime(true) + 20]);
$assert(count($rows) === 1 && $parser->reviewIssues() === [], 'A held performance was repeatedly fetched instead of cooling down.');
Cache::forget('events:porgy:detail-hold:13275');
$fake([...$payloads, '/en/events/13275/' => '<meta property="og:image" content="https://www.porgy.at/media/events/pb-galerie.large.jpg">'
    .'<a href="/en/events/export/calendar/13275.ics">Calendar export</a>']);
$rows = $parser->parse($index, 'porgy-public', PorgyPublicCalendar::INDEX,
    [...$defaults, '_deadline' => microtime(true) + 20]);
$assert(count($rows) === 1 && $parser->reviewIssues() !== [], 'A generic venue image passed the event-specific image gate.');
echo "PASS {$checks} official HTML-to-ICS and artwork checks; fake HTTP only.\n";
