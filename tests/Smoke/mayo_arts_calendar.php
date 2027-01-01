<?php

use App\Services\EventSources\AnnouncedEventNormalizer;
use App\Services\EventSources\ConfiguredEventSources;
use App\Services\EventSources\EventFeedParser;
use App\Services\EventSources\MayoArtsCalendar;
use App\Services\EventSources\SourceUrlPolicy;
use Illuminate\Contracts\Console\Kernel;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$identity = json_encode(['@type' => 'PerformingArtsTheater',
    'name' => 'Mayo Performing Arts Center', 'url' => 'https://www.mayoarts.org',
    'address' => ['streetAddress' => '100 South Street', 'addressLocality' => 'Morristown',
        'addressRegion' => 'NJ', 'postalCode' => '07960'],
    'geo' => ['latitude' => 40.794340, 'longitude' => -74.477970]], JSON_THROW_ON_ERROR);
$date = (new DateTimeImmutable('now', new DateTimeZone('America/New_York')))->modify('+5 days')->setTime(20, 0);
$another = $date->modify('+1 day')->setTime(19, 30);
$card = static function (string $slug, string $title, string $dateText, string $imageHost = 'www.mayoarts.org',
    string $detailHost = 'www.mayoarts.org'): string {
    $detail = 'https://'.$detailHost.'/shows/'.$slug.'/';
    return '<div class="show excerpt rel"><a class="image featured" href="'.$detail.'">'
        .'<img data-lazy-src="https://'.$imageHost.'/wp-content/uploads/2026/12/'.$slug.'-poster-519x600.jpg"></a>'
        .'<a class="button tickets single" href="https://secure.mayoarts.org/12345/67890">Tickets</a>'
        .'<div class="meta time"><div class="datetime">'.$dateText.'</div></div>'
        .'<a href="'.$detail.'"><h3>'.$title.'</h3></a></div>';
};
$html = '<script type="application/ld+json">'.$identity.'</script><main id="events">'
    .$card('reviewed-first', 'Reviewed First', $date->format('D M j, Y @ g:i a'))
    .$card('reviewed-second', 'Reviewed Second', $another->format('D M j, Y @ g:i a'))
    .$card('date-range', 'Uncertain Run', $date->format('M j, Y').' - '.$another->format('M j, Y'))
    .$card('other-origin', 'Other Origin', $date->format('D M j, Y @ g:i a'), 'unrelated.example.com')
    .$card('offsite-detail', 'Offsite Detail', $date->format('D M j, Y @ g:i a'), 'www.mayoarts.org', 'unrelated.example.com')
    .'</main>';
$defaults = ['allowed_hosts' => ['www.mayoarts.org'], 'timezone' => 'America/New_York', 'country_code' => 'US'];
$parser = new MayoArtsCalendar(app(SourceUrlPolicy::class));
$rows = $parser->parse($html, MayoArtsCalendar::URL, $defaults);
$dispatched = app(EventFeedParser::class)->parse($html, 'mayo-arts-public', MayoArtsCalendar::URL, $defaults);
if (count($rows) !== 2 || count($parser->reviewIssues()) !== 3
    || count($dispatched) !== 2
    || $rows[0]['title'] !== 'Reviewed First' || $rows[1]['title'] !== 'Reviewed Second'
    || $rows[0]['source_url'] !== 'https://www.mayoarts.org/shows/reviewed-first/'
    || $rows[0]['end_time_to_be_confirmed'] !== true) {
    throw new RuntimeException('The official single-performance cards were parsed or excluded incorrectly.');
}
$source = config('event_sources.sources.mayo-arts-official');
if (! is_array($source) || ($source['url'] ?? null) !== MayoArtsCalendar::URL
    || ($source['format'] ?? null) !== 'mayo-arts-public') {
    throw new RuntimeException('The official MPAC source is not configured for its scoped adapter.');
}
$defined = app(ConfiguredEventSources::class)->definition('mayo-arts-official');
if (($defined['format'] ?? null) !== 'mayo-arts-public') {
    throw new RuntimeException('The official MPAC source failed the configured-source validation gate.');
}
$normalized = app(AnnouncedEventNormalizer::class)->normalize($rows[0], $source);
if ($normalized['artwork_url'] !== $rows[0]['artwork_url']
    || $normalized['external_ticket_url'] !== 'https://secure.mayoarts.org/12345/67890') {
    throw new RuntimeException('The verified card did not survive source binding and normalization.');
}
foreach ([['https://other.example.com/events/', $html],
    [MayoArtsCalendar::URL, str_replace('100 South Street', 'Wrong Street', $html)]] as [$url, $body]) {
    try {
        $parser->parse($body, $url, $defaults);
        throw new RuntimeException('A changed origin or venue identity was accepted.');
    } catch (RuntimeException $error) {
        if ($error->getMessage() === 'A changed origin or venue identity was accepted.') throw $error;
    }
}
echo "MPAC official calendar proof passed.\n";
