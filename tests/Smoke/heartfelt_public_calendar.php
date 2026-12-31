<?php

use App\Services\EventSources\EventSourceFetcher;
use App\Services\EventSources\HeartfeltPublicCalendar;
use App\Services\EventSources\PublicHostResolver;
use App\Services\EventSources\SourceUrlPolicy;
use Illuminate\Contracts\Console\Kernel;

$root = getenv('TRYBE_TEST_ROOT') ?: dirname(__DIR__, 2);
require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

set_exception_handler(static function (Throwable $error): void {
    fwrite(STDERR, 'FAIL '.get_class($error).': '.$error->getMessage()."\n");
    exit(1);
});
$url = 'https://www.heartfeltarena.co.za/events/night-of-music';
$index = '<div data-w-tab="All Events"><div role="listitem"><a href="/events/night-of-music">Details</a></div>'
    .'<div role="listitem"><a href="/events/night-of-music">Duplicate</a></div>'
    .'<div role="listitem"><a href="https://untrusted.example.com/events/other">Other host</a></div></div>';
$detail = '<h1 class="event-title">Night of Music</h1><img class="event-thumbnail" src="https://cdn.prod.website-files.com/events/night-of-music.jpg">'
    .'<div class="event-tag-div"><p class="event-tag-text">Main Arena</p></div>'
    .'<div class="event-info-div"><p class="event-info bold">Start Date:</p><div class="date-div"><p>16</p><p>December 2027</p><p>at</p><p>12:00 pm</p></div></div>'
    .'<div class="event-info-div"><p class="event-info bold">End Date:</p><div class="date-div"><p>16</p><p>December 2027</p><p>at</p><p>10:00 pm</p></div></div>'
    .'<div class="event-rich-text">A concert at the venue.</div><div class="event-ticket-div"><a href="https://www.howler.co.za/events/night-of-music">Buy Tickets</a></div>';
$fetcher = new class(app(SourceUrlPolicy::class), app(PublicHostResolver::class)) extends EventSourceFetcher
{
    public array $pages = [];
    public array $fetched = [];

    public function fetch(array $definition): string
    {
        $url = $definition['url'];
        $this->fetched[] = $url;

        return $this->pages[$url] ?? throw new RuntimeException('Unexpected source fetch.');
    }
};
$fetcher->pages = [HeartfeltPublicCalendar::INDEX => $index, $url => $detail];
$adapter = app(HeartfeltPublicCalendar::class);
$definition = ['url' => HeartfeltPublicCalendar::INDEX, 'allowed_hosts' => ['www.heartfeltarena.co.za']];
$projection = $adapter->fetch($definition, $fetcher);
$rows = $adapter->parse($projection, ['timezone' => 'Africa/Johannesburg', 'country_code' => 'ZA', 'city' => 'Pretoria']);
if (count($rows) !== 1 || $fetcher->fetched !== [HeartfeltPublicCalendar::INDEX, $url]
    || $rows[0]['start_date'] !== '2027-12-16T12:00:00+02:00'
    || $rows[0]['end_date'] !== '2027-12-16T22:00:00+02:00'
    || $rows[0]['city'] !== 'Pretoria' || $rows[0]['country_code'] !== 'ZA') {
    throw new RuntimeException('The bounded official calendar did not preserve unique, timed Pretoria events.');
}
foreach (['Other Arena' => str_replace('Main Arena', 'Other Arena', $detail),
    'Missing Time' => str_replace('12:00 pm', 'time TBA', $detail),
    'Untrusted Image' => str_replace('https://cdn.prod.website-files.com/', 'https://untrusted.example.com/', $detail)] as $label => $invalid) {
    $fetcher->fetched = [];
    $fetcher->pages[$url] = $invalid;
    try {
        $adapter->fetch($definition, $fetcher);
    } catch (RuntimeException) {
        continue;
    }
    throw new RuntimeException($label.' did not block publication.');
}
$fetcher->pages[HeartfeltPublicCalendar::INDEX] = '<div data-w-tab="All Events"><div class="w-dyn-empty"><div>No items found.</div></div></div>';
$fetcher->fetched = [];
$emptyRows = $adapter->parse($adapter->fetch($definition, $fetcher),
    ['timezone' => 'Africa/Johannesburg', 'country_code' => 'ZA', 'city' => 'Pretoria']);
if ($emptyRows !== [] || $fetcher->fetched !== [HeartfeltPublicCalendar::INDEX]
    || $adapter->reviewIssues() !== ['The official venue calendar currently lists no events.']) {
    throw new RuntimeException('The explicit empty official calendar did not remain safely empty.');
}
$fetcher->pages[HeartfeltPublicCalendar::INDEX] = '<div data-w-tab="All Events"><p>Calendar content failed to render.</p></div>';
try {
    $adapter->fetch($definition, $fetcher);
    throw new RuntimeException('A missing calendar was treated as a confirmed empty calendar.');
} catch (RuntimeException $error) {
    if ($error->getMessage() !== 'The official venue calendar has no linked announcements.') {
        throw $error;
    }
}
echo "Official calendar uniqueness, timing, unsafe-detail rejection and explicit empty state passed.\n";
