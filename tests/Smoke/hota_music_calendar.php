<?php

$root = getenv('TRYBE_APP_ROOT') ?: dirname(__DIR__, 2);
require $root.'/vendor/autoload.php';
if (getenv('TRYBE_TEST_CLASS')) require getenv('TRYBE_TEST_CLASS');
$app = require $root.'/bootstrap/app.php';
$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();
set_exception_handler(static function (Throwable $exception): void {
    fwrite(STDERR, 'FAIL '.get_class($exception).': '.$exception->getMessage()."\n");
    exit(1);
});

use App\Services\EventSources\AnnouncedEventNormalizer;
use App\Services\EventSources\EventSourceFetcher;
use App\Services\EventSources\HotaMusicCalendar;

$start = (new DateTimeImmutable('now', new DateTimeZone('Australia/Brisbane')))->modify('+15 days')->setTime(19, 0);
$date = $start->format('Y-m-d');
$display = $start->format('l j F, g:i a');
$index = '<html><body><div id="events-list"><article><h3><a href="/events/sample-show">Sample Show</a></h3></article></div>'
    .'<p>Showing <!-- -->1<!-- -->–<!-- -->1<!-- --> of<!-- --> <!-- -->1<!-- --> event<!-- -->s</p></body></html>';
$detail = '<html><head><link rel="canonical" href="https://hota.com.au/events/sample-show"/></head><body>'
    .'<div class="tn-event-detail" data-tn-item-date="'.$date.'" data-tn-item-name="Sample Show">'
    .'<section><img src="/api/img/5aa7/6bb8/sample-show-poster.jpg?v=abc&amp;w=1220"/></section>'
    .'<h1>Sample Show</h1><div><p>Where</p><p>Theatre 1</p></div>'
    .'<div><h3>Location</h3><p>135 Bundall Rd, Surfers Paradise, QLD 4217</p></div>'
    .'<div><p>Times</p><ul><li><a href="/events/sample-show/tickets?performanceId=987">'.$display.' →</a></li></ul></div>'
    .'</div></body></html>';
$source = config('event_sources.sources.hota-music-official') ?: [
    'url' => HotaMusicCalendar::URL, 'allowed_hosts' => ['hota.com.au'],
    'ticket_hosts' => ['hota.com.au'], 'artwork_hosts' => ['hota.com.au'],
    'artwork_host_path_prefixes' => ['hota.com.au' => ['/api/img/', '/uploads/']],
    'default_timezone' => 'Australia/Brisbane', 'default_country_code' => 'AU',
    'verified_venue_identity' => ['names' => ['hotahomeofthearts'], 'name' => 'HOTA - Home of the Arts',
        'country_code' => 'AU', 'country_names' => ['au', 'australia'],
        'city' => 'Gold Coast', 'latitude' => -28.0015, 'longitude' => 153.416],
];
$check = static function (string $indexHtml, string $detailHtml) use ($source): array {
    $fetcher = new class($indexHtml, $detailHtml) extends EventSourceFetcher {
        public array $requests = [];
        public function __construct(private string $index, private string $detail) {}
        public function fetch(array $definition): string
        {
            $url = $definition['url'] ?? '';
            $this->requests[] = $url;
            if (($definition['format'] ?? null) !== 'jsonld') {
                throw new RuntimeException('HOTA reader used an unreviewed transport format.');
            }
            if ($url === HotaMusicCalendar::URL) return $this->index;
            if ($url === 'https://hota.com.au/events/sample-show') return $this->detail;
            throw new RuntimeException('HOTA reader requested an unreviewed URL.');
        }
    };
    $reader = new HotaMusicCalendar;
    $body = $reader->fetch($source, $fetcher);
    $rows = $reader->parse($body, $source['url'], [
        'allowed_hosts' => $source['allowed_hosts'], 'timezone' => $source['default_timezone'],
        'country_code' => $source['default_country_code'],
    ]);

    return [$rows, $reader->reviewIssues(), $reader->nextPageUrls(), $fetcher->requests, $body];
};
[$rows, $issues, $next, $requests, $body] = $check($index, $detail);
if (count($rows) !== 1 || $issues !== [] || $next !== [] || count($requests) !== 2
    || $rows[0]['start_date'] !== $start->format(DATE_ATOM)
    || $rows[0]['source_url'] !== 'https://hota.com.au/events/sample-show'
    || $rows[0]['venue_address'] !== '135 Bundall Rd, Surfers Paradise, QLD 4217') {
    throw new RuntimeException('The fake HOTA calendar did not preserve the exact dated venue show.');
}
$facts = app(AnnouncedEventNormalizer::class)->normalize($rows[0], $source);
if ($facts['city'] !== 'Gold Coast' || ! str_contains($facts['artwork_url'], '/api/img/')
    || $facts['external_ticket_url'] !== $rows[0]['source_url']) {
    throw new RuntimeException('The HOTA show failed publication normalization.');
}
foreach ([
    str_replace('Theatre 1', 'Other Theatre', $detail),
    str_replace('135 Bundall Rd', '555 Other Rd', $detail),
    str_replace('sample-show-poster.jpg', 'placeholder.jpg', $detail),
    str_replace('data-tn-item-date="'.$date.'"', 'data-tn-item-date="2030-01-01"', $detail),
] as $changed) {
    [$held, $reasons] = $check($index, $changed);
    if ($held !== [] || count($reasons) !== 1) {
        throw new RuntimeException('An offsite room, address, generic artwork or conflicting date was accepted.');
    }
}
$pageOne = json_decode($body, true, 32, JSON_THROW_ON_ERROR);
$pageOne['total'] = 11;
$pageOne['next'] = 'https://hota.com.au/events?category=music&page=2';
$continuation = new HotaMusicCalendar;
$continuation->parse(json_encode($pageOne, JSON_THROW_ON_ERROR), $source['url'], [
    'allowed_hosts' => $source['allowed_hosts'], 'timezone' => $source['default_timezone'],
    'country_code' => $source['default_country_code'],
]);
if ($continuation->nextPageUrls() !== ['https://hota.com.au/events?category=music&page=2']) {
    throw new RuntimeException('The bounded second HOTA page was not queued.');
}
$bad = json_decode($body, true, 32, JSON_THROW_ON_ERROR);
$bad['next'] = 'https://hota.com.au/events?category=music&page=2';
try {
    (new HotaMusicCalendar)->parse(json_encode($bad, JSON_THROW_ON_ERROR), $source['url'], [
        'allowed_hosts' => $source['allowed_hosts'], 'timezone' => $source['default_timezone'],
        'country_code' => $source['default_country_code'],
    ]);
    throw new RuntimeException('A skipped HOTA continuation was accepted.');
} catch (RuntimeException $exception) {
    if (! str_contains($exception->getMessage(), 'continuation')) throw $exception;
}
echo "PASS HOTA music fake HTTP and publication proof.\n";
