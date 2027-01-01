<?php

use App\Services\EventSources\AnnouncedEventNormalizer;
use App\Services\EventSources\BambergMarionetteCalendar;
use App\Services\EventSources\ConfiguredEventSources;
use App\Services\EventSources\EventFeedParser;
use App\Services\EventSources\SourceUrlPolicy;
use Illuminate\Contracts\Console\Kernel;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$months = [1 => 'Januar', 'Februar', 'März', 'April', 'Mai', 'Juni',
    'Juli', 'August', 'September', 'Oktober', 'November', 'Dezember'];
$weekdays = [1 => 'Mo', 'Di', 'Mi', 'Do', 'Fr', 'Sa', 'So'];
$first = (new DateTimeImmutable('now', new DateTimeZone('Europe/Berlin')))->modify('+5 days')->setTime(17, 0);
$second = $first->modify('+1 day')->setTime(18, 30);
$card = static function (DateTimeImmutable $date, string $slug, string $title,
    bool $wrongTime = false) use ($months, $weekdays): string {
    $path = '/spielplan-uebersicht/monatsspielplan/event/123:'.$slug;
    $detail = 'https://www.bamberger-marionettentheater.de'.$path;
    $shown = $weekdays[(int) $date->format('N')].', '.$date->format('j').'. '
        .$months[(int) $date->format('n')].' '.$date->format('Y');
    $time = $wrongTime ? '21:00 Uhr' : $date->format('H:i').' Uhr';
    return '<li class="jem-event" itemtype="https://schema.org/Event">'
        .'<div class="flyerimage"><img src="https://www.bamberger-marionettentheater.de/images/jem/events/small/'.$slug.'-poster.jpg"></div>'
        .'<div class="jem-event-date"><span class="jem_date-2">'.$shown.'</span><span class="jem_time-2">'.$time.'</span>'
        .'<meta itemprop="startDate" content="'.$date->format('Y-m-d\TH:i').'+00:00"></div>'
        .'<div class="jem-event-title"><h3><a href="'.$path.'">'.$title.'</a></h3></div>'
        .'<meta itemprop="url" content="'.$detail.'"></li>';
};
$html = '<html><head><meta name="description" content="Monatsspielplan Bamberger Marionettentheater"></head><body>'
    .'<p>Untere Sandstraße 30<br>96049 Bamberg</p><ul class="eventlist">'
    .$card($first, 'first-show', 'First Show').$card($second, 'second-show', 'Second Show')
    .$card($second, 'wrong-time', 'Wrong Time', true).'</ul></body></html>';
$defaults = ['allowed_hosts' => ['www.bamberger-marionettentheater.de'],
    'timezone' => 'Europe/Berlin', 'country_code' => 'DE'];
$parser = new BambergMarionetteCalendar(app(SourceUrlPolicy::class));
$rows = $parser->parse($html, BambergMarionetteCalendar::URL, $defaults);
$dispatched = app(EventFeedParser::class)->parse($html, 'bamberg-marionette-public',
    BambergMarionetteCalendar::URL, $defaults);
if (count($rows) !== 2 || count($dispatched) !== 2 || count($parser->reviewIssues()) !== 1
    || $rows[0]['title'] !== 'First Show' || $rows[1]['title'] !== 'Second Show'
    || $rows[0]['start_date'] !== $first->format('Y-m-d\TH:i:sP')) {
    throw new RuntimeException('Bamberg single-show cards, local time, or review holds failed.');
}
$definition = app(ConfiguredEventSources::class)->definition('bamberg-marionette-official');
if (($definition['format'] ?? null) !== 'bamberg-marionette-public') {
    throw new RuntimeException('Bamberg official format failed the source configuration gate.');
}
$normalized = app(AnnouncedEventNormalizer::class)->normalize($rows[0], $definition);
if ($normalized['artwork_url'] !== $rows[0]['artwork_url']
    || ($normalized['country_code'] ?? null) !== 'DE') {
    throw new RuntimeException('Bamberg artwork or verified location failed normalization.');
}
foreach ([['https://other.example/events', $html],
    [BambergMarionetteCalendar::URL, str_replace('Untere Sandstraße 30', 'Changed Street', $html)]] as [$url, $body]) {
    try {
        $parser->parse($body, $url, $defaults);
        throw new RuntimeException('Changed Bamberg origin or venue identity was accepted.');
    } catch (RuntimeException $error) {
        if ($error->getMessage() === 'Changed Bamberg origin or venue identity was accepted.') throw $error;
    }
}
echo "Bamberg official programme proof passed.\n";
