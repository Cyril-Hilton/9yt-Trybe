<?php

// Standing programme facts from the reviewed official source; synthetic HTML, fake HTTP, no imports.
use App\Services\EventSources\AnnouncedEventNormalizer;
use App\Services\EventSources\EventSourceFetcher;
use App\Services\EventSources\MoodWeeklyProgramme;
use App\Services\EventSources\PublicHostResolver;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
set_exception_handler(static function (Throwable $exception): void {
    fwrite(STDERR, 'FAIL '.get_class($exception).': '.$exception->getMessage()."\n"); exit(1);
});
config(['cache.default' => 'array']); Mail::fake();
CarbonImmutable::setTestNow('2026-12-06 12:00:00 UTC'); Carbon::setTestNow(CarbonImmutable::now());
$app->instance(PublicHostResolver::class, new class extends PublicHostResolver {
    public function resolve(string $host): array { return ['8.8.8.8']; }
});
$service = app(MoodWeeklyProgramme::class);
$facts = [
    ['Caribbean <br>Thursday', '', 'THURSDAYS', '8pM', '6AM', 'mood-caribbean.png'],
    ['RedRoom', 'redroom', 'FRIDAYS', '8pM', '6AM', 'mood-events-3.jpg'],
    ['House Therapy', 'house-therapy', 'SATURDAYS', '8pM', '6AM', 'mood-house-therapy.png'],
    ['Sundays', 'sundays', 'SUNDAYS', '8pM', '6AM', 'mood-events-1.jpg'],
    ['AfterMidnight', 'aftermidnight', 'MONDAYS', '2AM', '6AM', 'mood-aftermidnight.png'],
];
$reservation = 'https://wa.me/233256865333?text=Hi%20there,%20I%27d%20like%20to%20make%20a%20reservation';
$html = '<html><head><link rel="stylesheet" href="css/moodbaraccra.css"></head><body><p>Danquah Circle, Ring Road, Osu</p>';
$css = '';
foreach ($facts as [$name, $class, $day, $start, $end, $image]) {
    $html .= '<div class="featured-boss"><div class="featured-events'.($class ? ' '.$class : '').'"><h3>'.$name.'</h3></div><p class="paragraph-11">'.$day.'<br>FROM '.$start.' - '.$end.'</p><a class="main-button-white" href="'.$reservation.'">Reserve</a></div>';
    $css .= '.featured-events'.($class ? '.'.$class : '').'{background-image:url(\'../images/'.$image.'\');}';
}
$html .= '</body></html>';
$definition = ['url' => MoodWeeklyProgramme::URL, 'format' => 'json', 'allowed_hosts' => ['moodbaraccra.com'], 'artwork_hosts' => ['moodbaraccra.com'], 'ticket_hosts' => ['wa.me'],
    'enabled' => true, 'official' => true, 'auto_publish' => true, 'programme_fingerprint' => '29ba8ac5a4584f9587c80c8475e402d1b7157bc23448fa7fbedb5527fbe68862'];
$passed = 0;
$assert = static function (bool $condition, string $message) use (&$passed): void {
    if (! $condition) { throw new RuntimeException($message); } $passed++;
};
$assert($service->fingerprint($html, $css) === $definition['programme_fingerprint'], 'Synthetic factual fixture differs from the human-reviewed live programme.');
$rows = $service->read($html, $css, CarbonImmutable::now(), $definition);
$assert(count($rows) === 10 && count(array_unique(array_column($rows, 'id'))) === 10, 'The next14days did not yield exactly two distinct occurrences of each published weekly night.');
$assert($rows === $service->read($html, $css, CarbonImmutable::now(), $definition), 'Repeated fresh reads created unstable occurrence IDs or dates.');
$monday = collect($rows)->first(fn ($row) => str_contains($row['id'], '/after-midnight/'));
$assert($monday['start_date'] === '2026-12-07T02:00:00+00:00' && $monday['end_date'] === '2026-12-07T06:00:00+00:00', 'Monday2AM was shifted to Monday night or Tuesday.');
$sunday = collect($rows)->first(fn ($row) => str_contains($row['id'], '/sundays/'));
$assert($sunday['start_date'] === '2026-12-06T20:00:00+00:00' && $sunday['end_date'] === '2026-12-07T06:00:00+00:00', 'Explicit20:00→06:00 did not cross midnight correctly.');
foreach ($rows as $row) {
    $normalized = app(AnnouncedEventNormalizer::class)->normalize($row, $definition);
    $assert($normalized['country_code'] === 'GH' && $normalized['city'] === 'Accra' && str_contains($normalized['summary'], 'regular')
        && $normalized['recurrence'] === null && ! isset($row['recurrence']), 'Standing programme lost factual location/label or invented an announced recurrence end date.');
}
$reject = static function (string $html, string $css, CarbonImmutable $at, array $definition) use ($service): bool {
    try { $service->read($html, $css, $at, $definition); return false; } catch (RuntimeException) { return true; }
};
$assert($reject($html, $css, CarbonImmutable::now()->subSeconds(901), $definition), 'Stale cached HTML extended the programme dates without a fresh fetch.');
$assert($reject($html, $css, CarbonImmutable::now()->addSecond(), $definition), 'A future claimed fetch timestamp was accepted.');
foreach ([
    [str_replace('FRIDAYS', 'SATURDAYS', $html), $css],
    [str_replace('FROM 8pM', 'FROM 9pM', $html), $css],
    [str_replace('RedRoom', 'Different Event', $html), $css],
    [$html, str_replace('mood-events-3.jpg', 'new-poster.jpg', $css)],
    [str_replace('css/moodbaraccra.css', 'css/new-programme.css', $html), $css],
    [str_replace('Danquah Circle', 'Different City', $html), $css],
    [str_replace('233256865333', '123456789', $html), $css],
] as [$changedHtml, $changedCss]) {
    $assert($reject($changedHtml, $changedCss, CarbonImmutable::now(), $definition), 'A changed weekday/time/title/artwork/venue/reservation silently extended future dates.');
}
$assert($reject($html, $css, CarbonImmutable::now(), [...$definition, 'enabled' => false]), 'A paused programme continued generating dates.');
$assert($reject($html, $css, CarbonImmutable::now(), [...$definition, 'programme_fingerprint' => '']), 'An unreviewed programme granted itself authority.');
Http::swap(new Factory); Http::preventStrayRequests();
Http::fake([MoodWeeklyProgramme::URL => Http::response($html), MoodWeeklyProgramme::CSS_URL => Http::response($css)]);
$assert($service->fetch($definition) === $rows, 'Secure live-fetch entry point did not use the reviewed programme.'); Http::assertSentCount(2);
Http::swap(new Factory); Http::preventStrayRequests();
Http::fake([MoodWeeklyProgramme::URL => Http::response($html), MoodWeeklyProgramme::CSS_URL => Http::response($css)]);
$delegated = json_decode(app(EventSourceFetcher::class)->fetch([...$definition, 'programme_adapter' => 'mood-weekly-reviewed-v1']), true, 32, JSON_THROW_ON_ERROR);
$assert($delegated['events'] === $rows, 'Reviewed programme fetch delegation changed explicit programme facts.'); Http::assertSentCount(2);
Http::swap(new Factory); Http::preventStrayRequests(); Http::fake([MoodWeeklyProgramme::URL => Http::response('unavailable', 503)]);
try { $service->fetch($definition); $failed = false; } catch (RuntimeException) { $failed = true; }
$assert($failed, 'An unsuccessful live fetch fell back to old rows and extended dates.'); Http::assertSentCount(1);
CarbonImmutable::setTestNow('2026-12-07 03:00:00 UTC'); Carbon::setTestNow(CarbonImmutable::now());
$ongoing = $service->read($html, $css, CarbonImmutable::now(), $definition);
$assert(collect($ongoing)->contains(fn ($row) => $row['start_date'] === '2026-12-06T20:00:00+00:00'), 'An overnight Sunday programme disappeared while still happening early Monday.');
$assert(collect($ongoing)->every(fn ($row) => CarbonImmutable::parse($row['end_date'])->gt(CarbonImmutable::now()) && CarbonImmutable::parse($row['start_date'])->lt(CarbonImmutable::now()->addDays(14))), 'Programme occurrences escaped the rolling14-day start horizon or included finished nights.');
Mail::assertNothingSent(); $passed++;
echo "PASS {$passed} reviewed weekly programme, explicit Monday/overnight clocks, stable IDs,14-day horizon, stale/pattern-change guards and secure fresh fetch checks. No live HTTP, mail or database writes.\n";
