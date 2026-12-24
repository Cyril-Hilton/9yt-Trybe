<?php

use App\Services\EventSources\AnnouncedEventNormalizer;
use App\Services\EventSources\ConfiguredEventSources;
use App\Services\EventSources\EventFeedParser;
use App\Services\EventSources\EventSourceFetcher;
use App\Services\EventSources\QnccCalendar;
use Illuminate\Contracts\Console\Kernel;

$root = getenv('TRYBE_APP_ROOT') ?: dirname(__DIR__, 2);
require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
set_exception_handler(static function (Throwable $exception): void {
    fwrite(STDERR, 'FAIL '.get_class($exception).': '.$exception->getMessage()."\n");
    exit(1);
});
$assert = static function (bool $ok, string $message): void { if (! $ok) throw new RuntimeException($message); };
$zone = new DateTimeZone('Asia/Qatar');
$date = (new DateTimeImmutable('now', $zone))->modify('+30 days')->setTime(20, 0);
$image = 'https://static.wixstatic.com/media/1790be_05e1c6247ffa49d5957577735ee79172~mv2.jpg';
$entry = static function (string $slug, string $title, DateTimeImmutable $date, string $hall, string $image): array {
    return ['slug' => $slug, 'title' => $title, 'status' => 0, 'mainImage' => ['url' => $image],
        'location' => ['name' => $hall, 'coordinates' => ['lat' => 25.3219654, 'lng' => 51.4372725],
            'fullAddress' => ['country' => 'QA', 'streetAddress' => ['name' => 'Al Luqta Street']]],
        'scheduling' => ['config' => ['scheduleTbd' => false,
            'startDate' => $date->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.000\Z'),
            'timeZoneId' => 'Asia/Qatar', 'recurrences' => ['occurrences' => []]],
            'startDateFormatted' => $date->format('F j, Y'), 'startTimeFormatted' => $date->format('g:i A')]];
};
$first = $entry('reviewed-concert', 'Reviewed Concert', $date, 'Exhibition Hall 3', $image);
$second = $entry('second-show', 'Second Show', $date->modify('+1 day'), 'Exhibition Hall 8', $image);
$past = $entry('past-show', 'Past Show', $date->modify('-60 days'), 'Exhibition Hall 9', $image);
$index = static fn (array $events): string => '<html><body><h1>Qatar National Convention Centre event-calendar</h1>'
    .'<script type="application/json" id="wix-warmup-data">'
    .json_encode(['appsWarmupData' => ['app' => ['widget' => ['events' => ['events' => $events]]]]], JSON_THROW_ON_ERROR)
    .'</script></body></html>';
$detail = static function (array $event, DateTimeImmutable $date, string $place, string $image): string {
    $url = 'https://www.qncc.qa/event-details/'.$event['slug'];
    return '<html><head><title>'.$event['title'].' | QNCC</title><link rel="canonical" href="'.$url.'"></head>'
        .'<body><p data-hook="event-full-date">'.$date->format('M j, Y, g:i A').'</p>'
        .'<p data-hook="event-full-location">'.$place.', Al Luqta St, Ar Rayyan, Qatar</p>'
        .'<img src="'.$image.'"></body></html>';
};
$url1 = 'https://www.qncc.qa/event-details/reviewed-concert';
$url2 = 'https://www.qncc.qa/event-details/second-show';
$url3 = 'https://www.qncc.qa/event-details/past-show';
$details = [$url1 => $detail($first, $date, 'Exhibition Hall 3', $image),
    $url2 => $detail($second, $date->modify('+1 day'), 'Exhibition Hall 8', $image),
    $url3 => $detail($past, $date->modify('-60 days'), 'Exhibition Hall 9', $image)];
$adapter = app(QnccCalendar::class);
$rows = $adapter->fromPages($index([$first, $second, $past]), $details);
$assert(count($rows) === 2 && count($adapter->reviewIssues()) >= 1, 'Past event was accepted or future events lost.');
$assert($rows[0]['start_date'] === $date->format(DATE_ATOM) && $rows[0]['artwork_url'] === $image,
    'Exact local clock or event image changed.');
foreach ([
    [$first, $detail($first, $date, 'Exhibition Hall 8', $image)],
    [$first, $detail($first, $date->modify('+1 day'), 'Exhibition Hall 3', $image)],
    [$first, $detail($first, $date, 'Exhibition Hall 3', 'https://evil.example/image.jpg')],
    [[...$first, 'location' => [...$first['location'], 'coordinates' => ['lat' => 26, 'lng' => 51.4372725]]], $details[$url1]],
] as [$changed, $page]) {
    $assert($adapter->fromPages($index([$changed]), [$url1 => $page]) === [], 'A conflicting detail or venue was accepted.');
}
$source = app(ConfiguredEventSources::class)->definition('qncc-ar-rayyan');
$assert($source['enabled'] === true && $source['fetch_enabled'] === true && $source['auto_publish'] === true
    && $source['official'] === true && ! empty($source['verified_at']),
    'The reviewed QNCC source is not configured for verified publication.');
$normal = app(AnnouncedEventNormalizer::class)->normalize($rows[0], $source);
$assert($normal['country_code'] === 'QA' && $normal['city'] === 'Ar Rayyan'
    && $normal['artwork_url'] === $image && $normal['time_to_be_confirmed'] === false,
    'Shared event guards lost QNCC facts.');
$fetcher = new class($index([$first, $second, $past]), $details) extends EventSourceFetcher {
    public array $calls = [];
    public function __construct(private string $index, private array $details) {}
    public function fetch(array $source): string {
        $url = $source['url']; $this->calls[] = $url;
        if ($url === QnccCalendar::URL) return $this->index;
        if (isset($this->details[$url])) return $this->details[$url];
        throw new RuntimeException('Unreviewed fake HTTP destination.');
    }
};
$projection = $adapter->fetch([...$source, '_dry_run' => true], $fetcher);
$assert($fetcher->calls === [QnccCalendar::URL, $url1, $url2, $url3], 'QNCC fetch escaped its bounded official pages.');
$parser = app(EventFeedParser::class);
$parsed = $parser->parse($projection, 'qncc-public', QnccCalendar::URL,
    ['timezone' => 'Asia/Qatar', 'country_code' => 'QA', 'city' => 'Ar Rayyan', 'venue_name' => 'Qatar National Convention Centre']);
$assert(count($parsed) === 2, 'Standard parser lost QNCC events.');
$tampered = json_decode($projection, true, 16, JSON_THROW_ON_ERROR);
$tampered['events'][0]['venue_name'] = 'Another Venue';
try {
    $parser->parse(json_encode($tampered, JSON_THROW_ON_ERROR), 'qncc-public', QnccCalendar::URL,
        ['timezone' => 'Asia/Qatar', 'country_code' => 'QA', 'city' => 'Ar Rayyan', 'venue_name' => 'Qatar National Convention Centre']);
    throw new RuntimeException('Tampered venue was accepted.');
} catch (RuntimeException $error) {
    $assert(str_contains($error->getMessage(), 'reviewed date'), 'Tamper failed for an unrelated reason.');
}
echo "PASS QNCC exact official calendar and detail guards\n";
