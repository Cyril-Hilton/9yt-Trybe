<?php

use App\Services\EventSources\AnnouncedEventNormalizer;
use App\Services\EventSources\ConfiguredEventSources;
use App\Services\EventSources\EventFeedParser;
use App\Services\EventSources\EventSourceFetcher;
use App\Services\EventSources\TennesseeTheatreCalendar;
use Illuminate\Contracts\Console\Kernel;

$root = getenv('TRYBE_APP_ROOT') ?: dirname(__DIR__, 2);
require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
set_exception_handler(static function (Throwable $error): void {
    fwrite(STDERR, 'FAIL '.get_class($error).': '.$error->getMessage()."\n");
    exit(1);
});

$assert = static function (bool $condition, string $message): void {
    if (! $condition) throw new RuntimeException($message);
};
$url = 'https://www.tennesseetheatre.com/events/detail/fixture-reviewed-show-123';
$date = (new DateTimeImmutable('now', new DateTimeZone('America/New_York')))->modify('+30 days')->setTime(19, 0);
$month = $date->format('M'); $day = $date->format('j'); $year = $date->format('Y');
$footer = '<div class="footer_address"><h3>Tennessee Theatre</h3><p>604 South Gay Street<br />Knoxville, TN 37902<br /></p></div>';
$card = static fn (string $url, string $title, string $dateHtml): string => '<div class="eventItem entry clearfix"><div class="info"><div class="date">'.$dateHtml
    .'</div><h3 class="title"><a href="'.$url.'">'.$title.'</a></h3></div></div>';
$single = '<span class="m-date__singleDate"><span class="m-date__month">'.$month.' </span><span class="m-date__day">'.$day.'</span><span class="m-date__year">, '.$year.'</span></span>';
$index = '<html><body>'.$card($url, 'Reviewed Show', $single)
    .$card('https://www.tennesseetheatre.com/events/detail/range', 'Range Show', '<span class="m-date__range">Jan 14 - 15, 2027</span>')
    .$card('https://evil.example/events/detail/offsite', 'Offsite Show', $single).$footer.'</body></html>';
$image = 'https://www.tennesseetheatre.com/assets/img/reviewed-show-abc123.jpg';
$ticket = 'https://www.ticketmaster.com/reviewed-show-knoxville/event/1B0065309ECABD3E';
$detail = static function (string $title, string $time, string $image, string $address) use ($month, $day, $year, $footer, $ticket): string {
    $date = '<span class="m-date__singleDate"><span class="m-date__month">'.$month.' </span><span class="m-date__day">'.$day.'</span><span class="m-date__year">, '.$year.'</span></span>';
    return '<html><head><meta property="og:image" content="'.$image.'"></head><body><h1 class="title">'.$title.'</h1>'
        .'<li class="sidebar_event_date">'.$date.'</li><li class="sidebar_event_starts"><span>'.$time.'</span></li>'
        .'<div class="buttonWrapper"><a class="tickets" href="'.$ticket.'">Tickets</a></div>'
        .'<div class="event_showings"><ul><li class="listItem"><span class="showings_date"><span class="m-date__month">'.$month.'</span><span class="m-date__day">'.$day.'</span></span>'
        .'<span class="time cell">'.$time.'</span><a class="tickets" href="'.$ticket.'">Tickets</a></li></ul></div>'
        .str_replace('604 South Gay Street', $address, $footer).'</body></html>';
};
$good = $detail('Reviewed Show', '7:00 PM', $image, '604 South Gay Street');
$adapter = app(TennesseeTheatreCalendar::class);
$rows = $adapter->fromPages($index, [$url => $good]);
$assert(count($rows) === 1 && count($adapter->reviewIssues()) >= 2, 'Range or off-origin card was accepted.');
$assert($rows[0]['source_url'] === $url && $rows[0]['artwork_url'] === $image
    && $rows[0]['start_date'] === $date->format(DATE_ATOM), 'Exact event facts changed.');
foreach ([
    $detail('Wrong show', '7:00 PM', $image, '604 South Gay Street'),
    str_replace('<span class="time cell">7:00 PM</span>', '<span class="time cell">8:00 PM</span>', $good),
    $detail('Reviewed Show', '7:00 PM', 'https://evil.example/other.jpg', '604 South Gay Street'),
    $detail('Reviewed Show', '7:00 PM', $image, 'Other Street'),
] as $bad) {
    $assert($adapter->fromPages($index, [$url => $bad]) === [], 'A conflicting detail passed review.');
}
$source = app(ConfiguredEventSources::class)->definition('tennessee-theatre-knoxville');
$assert($source['enabled'] === true && $source['fetch_enabled'] === true && $source['auto_publish'] === true
    && ! empty($source['verified_at']), 'The reviewed source is not configured to refresh.');
$facts = app(AnnouncedEventNormalizer::class)->normalize($rows[0], $source);
$assert($facts['city'] === 'Knoxville' && $facts['country_code'] === 'US'
    && $facts['artwork_url'] === $image && $facts['time_to_be_confirmed'] === false,
    'Shared publication normalization lost official venue facts.');
$fetcher = new class($index, $good, $url) extends EventSourceFetcher {
    public array $calls = [];
    public function __construct(private string $index, private string $good, private string $show) {}
    public function fetch(array $definition): string {
        $this->calls[] = $definition['url'];
        if ($definition['url'] === TennesseeTheatreCalendar::URL) return $this->index;
        if ($definition['url'] === $this->show) return $this->good;
        throw new RuntimeException('A fake HTTP request left the reviewed venue.');
    }
};
$projection = $adapter->fetch([...$source, '_dry_run' => true], $fetcher);
$assert($fetcher->calls === [TennesseeTheatreCalendar::URL, $url], 'Unexpected fetch calls.');
$parser = app(EventFeedParser::class);
$parsed = $parser->parse($projection, 'tennessee-theatre-public', TennesseeTheatreCalendar::URL,
    ['timezone' => 'America/New_York', 'country_code' => 'US', 'city' => 'Knoxville', 'venue_name' => 'Tennessee Theatre']);
$assert(count($parsed) === 1 && $parsed[0]['source_url'] === $url, 'Standard parser lost the vetted event.');
$tampered = json_decode($projection, true, 16, JSON_THROW_ON_ERROR);
$tampered['events'][0]['artwork_url'] = 'https://evil.example/wrong.jpg';
try {
    $parser->parse(json_encode($tampered, JSON_THROW_ON_ERROR), 'tennessee-theatre-public', TennesseeTheatreCalendar::URL,
        ['timezone' => 'America/New_York', 'country_code' => 'US', 'city' => 'Knoxville', 'venue_name' => 'Tennessee Theatre']);
    throw new RuntimeException('Tampered artwork was accepted.');
} catch (RuntimeException $e) {
    $assert(str_contains($e->getMessage(), 'reviewed identity'), 'Tamper failed for the wrong reason.');
}
echo "PASS Tennessee Theatre official calendar and detail guards\n";
