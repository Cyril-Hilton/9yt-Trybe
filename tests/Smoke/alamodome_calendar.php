<?php

use App\Services\EventSources\AlamodomeCalendar;
use App\Services\EventSources\ConfiguredEventSources;
use App\Services\EventSources\AnnouncedEventNormalizer;
use App\Services\EventSources\EventFeedParser;
use App\Services\EventSources\EventSourceFetcher;
use Illuminate\Contracts\Console\Kernel;

$root = getenv('TRYBE_APP_ROOT') ?: dirname(__DIR__, 2);
require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
set_exception_handler(static function (Throwable $error): void {
    fwrite(STDERR, 'FAIL '.get_class($error).': '.$error->getMessage()."\n");
    exit(1);
});
$check = static function (bool $condition, string $message): void {
    if (! $condition) throw new RuntimeException($message);
};
$zone = new DateTimeZone('America/Chicago');
$date = (new DateTimeImmutable('now', $zone))->modify('+30 days')->setTime(19, 30);
$month = $date->format('M'); $day = $date->format('j'); $year = $date->format('Y');
$address = '<address>100 Montana St  , <br />San Antonio, TX 78203 | (210) 207-3663</address>';
$url = 'https://www.alamodome.com/events/detail/reviewed-show-'.$year;
$image = 'https://www.alamodome.com/assets/img/reviewed-show-123.jpg';
$card = static fn (string $url, string $title, string $clock): string => '<div class="entry"><div class="info"><div class="event_date"><span class="m-date__singleDate">'
    .'<span class="m-date__month">'.$month.'</span><span class="m-date__day">'.$day.'</span></span></div>'
    .'<h3 class="event_title"><a href="'.$url.'">'.$title.'</a></h3><span class="time">Time: '.$clock.' / Doors: 6:00 PM</span></div></div>';
$index = '<div id="eventsList">'.$card($url, 'Reviewed Show', '7:30PM')
    .$card('https://evil.example/events/detail/offsite-'.$year, 'Offsite Show', '7:30PM').'</div>'.$address;
$detail = static fn (string $title, string $time, string $image, string $yearText) => '<html><head><meta property="og:image" content="'.$image.'"></head><body>'
    .'<div class="event_detail"><div class="event_date"><span class="m-date__singleDate"><span class="m-date__month">'.$month.'</span>'
    .'<span class="m-date__day">'.$day.'</span></span></div><h1 class="summary">'.$title.'</h1><p class="time">'.$time.'</p>'
    .'<div class="description"><h2>'.$title.' — '.$month.' '.$day.', '.$yearText.' at Alamodome</h2></div></div>'.$address.'</body></html>';
$good = $detail('Reviewed Show', '7:30PM', $image, $year);
$adapter = app(AlamodomeCalendar::class);
$rows = $adapter->fromPages($index, [$url => $good]);
$check(count($rows) === 1 && $rows[0]['start_date'] === $date->format(DATE_ATOM), 'Exact future event facts were lost.');
$check($rows[0]['artwork_url'] === $image && count($adapter->reviewIssues()) === 0, 'Specific artwork or review state changed.');
foreach ([$detail('Wrong Show', '7:30PM', $image, $year), $detail('Reviewed Show', '8:30PM', $image, $year),
    $detail('Reviewed Show', '7:30PM', $image, $year + 1), $detail('Reviewed Show', '7:30PM', 'https://evil.example/pic.jpg', $year),
    str_replace('100 Montana St', 'Other Street', $good)] as $bad) {
    $check($adapter->fromPages($index, [$url => $bad]) === [], 'A conflicting detail passed review.');
}
$source = ['url' => AlamodomeCalendar::URL, 'format' => 'alamodome-public', 'default_timezone' => 'America/Chicago',
    'default_country_code' => 'US', 'default_city' => 'San Antonio', 'default_venue_name' => 'Alamodome'];
$fetcher = new class($index, $good, $url) extends EventSourceFetcher {
    public array $calls = [];
    public function __construct(private string $index, private string $detail, private string $detailUrl) {}
    public function fetch(array $definition): string {
        $this->calls[] = $definition['url'];
        return match ($definition['url']) { AlamodomeCalendar::URL => $this->index, $this->detailUrl => $this->detail,
            default => throw new RuntimeException('Unexpected external fetch.') };
    }
};
$projection = $adapter->fetch($source, $fetcher);
$check($fetcher->calls === [AlamodomeCalendar::URL, $url], 'Unexpected pages were fetched.');
$parsed = app(EventFeedParser::class)->parse($projection, 'alamodome-public', AlamodomeCalendar::URL,
    ['timezone' => 'America/Chicago', 'country_code' => 'US', 'city' => 'San Antonio', 'venue_name' => 'Alamodome']);
$check(count($parsed) === 1 && $parsed[0]['source_url'] === $url, 'Parser lost the reviewed event.');
$configured = app(ConfiguredEventSources::class)->definition('alamodome-san-antonio');
$check($configured['enabled'] === true && $configured['fetch_enabled'] === true && $configured['auto_publish'] === true,
    'Reviewed Alamodome source is not configured to refresh.');
$facts = app(AnnouncedEventNormalizer::class)->normalize($parsed[0], $configured);
$check($facts['city'] === 'San Antonio' && $facts['country_code'] === 'US'
    && $facts['artwork_url'] === $image, 'Shared publication normalization lost the reviewed venue facts.');
$tampered = json_decode($projection, true, 16, JSON_THROW_ON_ERROR);
$tampered['events'][0]['artwork_url'] = 'https://evil.example/pic.jpg';
try {
    app(EventFeedParser::class)->parse(json_encode($tampered, JSON_THROW_ON_ERROR), 'alamodome-public', AlamodomeCalendar::URL,
        ['timezone' => 'America/Chicago', 'country_code' => 'US', 'city' => 'San Antonio', 'venue_name' => 'Alamodome']);
    throw new RuntimeException('Tampered projection passed.');
} catch (RuntimeException $error) {
    $check(str_contains($error->getMessage(), 'reviewed facts'), 'Projection failed for an unrelated reason.');
}
echo "Alamodome calendar smoke passed\n";
