<?php

$root = getenv('TRYBE_APP_ROOT') ?: dirname(__DIR__, 2);
require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();
set_exception_handler(static function (Throwable $exception): void {
    fwrite(STDERR, 'FAIL '.get_class($exception).': '.$exception->getMessage()."\n");
    exit(1);
});

use App\Services\EventSources\AfasLiveCalendar;
use App\Services\EventSources\AnnouncedEventNormalizer;
use App\Services\EventSources\EventFeedParser;
use App\Services\EventSources\EventSourceFetcher;

$zone = new DateTimeZone('Europe/Amsterdam');
$reference = new DateTimeImmutable('now', $zone);
$date = $reference->modify('+10 days')->setTime(20, 30);
$days = [1 => 'maandag', 'dinsdag', 'woensdag', 'donderdag', 'vrijdag', 'zaterdag', 'zondag'];
$months = [1 => 'januari', 'februari', 'maart', 'april', 'mei', 'juni',
    'juli', 'augustus', 'september', 'oktober', 'november', 'december'];
$dutchDate = $days[(int) $date->format('N')].' '.$date->format('d').' '.$months[(int) $date->format('n')].' '.$date->format('Y');
$shortDate = $date->format('j').' '.$months[(int) $date->format('n')].' '.$date->format('Y');
$url = 'https://www.afaslive.nl/agenda/fixture-live';
$stale = 'https://www.afaslive.nl/agenda/fixture-old';
$image = 'https://www.afaslive.nl/files/Agenda/2027/03.-maart/fixture-live.jpg';
$otherImage = 'https://www.afaslive.nl/files/Agenda/2027/03.-maart/fixture-old.jpg';
$card = static function (string $id, string $href, string $title, string $dateText, string $img, string $alt): string {
    return '<article id="_agenda_'.$id.'" class="agendaV2-item"><a class="rowImg" href="'.$href.'">'
        .'<img src="'.$img.'" alt="'.$alt.'"></a><a class="rowMain" href="'.$href.'">'
        .'<h4>'.$title.'</h4><p class="date"><span class="d">'.$dateText.'</span></p></a></article>';
};
$index = '<html><body>'
    .$card('1', $url, 'Fixture Live 20:30', $dutchDate, $image, 'Fixture Live | AFAS Live')
    .$card('2', $stale, 'Fixture Old 19:30', $dutchDate, $otherImage, 'Fixture Old | AFAS Live')
    .$card('3', 'https://outside.test/agenda/wrong', 'Outside 20:30', $dutchDate, $image, 'Outside | AFAS Live')
    .$card('4', $url, 'No time', $dutchDate, $image, 'No time | AFAS Live')
    .$card('5', $url, 'Wrong weekday 20:30', 'maandag 01 januari 2027', $image, 'Wrong weekday | AFAS Live')
    .'</body></html>';
$address = '<html><body><h1>Route & Parkeren</h1><p>Bezoekadres Hoofdentree</p>'
    .'<p>Johan Cruijff Boulevard 590</p><p>1101 DS Amsterdam</p></body></html>';
$detail = static fn (string $title, string $art, string $shownDate): string =>
    '<html><body><h2>'.$title.'</h2><img src="'.$art.'" alt="'.$title.' | AFAS Live">'
    .'<p>'.$shownDate.' - 20:30</p></body></html>';
$details = [$url => $detail('Fixture Live', $image, $shortDate),
    $stale => $detail('Fixture Old', $otherImage, '1 januari 2025')];
$adapter = app(AfasLiveCalendar::class);
$rows = $adapter->fromPages($index, $address, $details, $reference);
if (count($rows) !== 1 || $rows[0]['title'] !== 'Fixture Live' || $rows[0]['artwork_url'] !== $image
    || $rows[0]['external_ticket_url'] !== null || count($adapter->reviewIssues()) < 3) {
    throw new RuntimeException('AFAS reader admitted a stale, untimed, off-host or conflicting card.');
}
try {
    $adapter->fromPages($index, str_replace('Johan Cruijff Boulevard 590', 'Another venue', $address), $details, $reference);
    throw new RuntimeException('AFAS accepted a changed venue address.');
} catch (RuntimeException $error) {
    if (! str_contains($error->getMessage(), 'address')) throw $error;
}
$definition = config('event_sources.sources.afas-live-official');
if (($definition['enabled'] ?? false) !== true || ($definition['fetch_enabled'] ?? false) !== true
    || ($definition['auto_publish'] ?? false) !== true || empty($definition['verified_at'])) {
    throw new RuntimeException('The reviewed AFAS source is not configured for verified publication.');
}
$normalized = app(AnnouncedEventNormalizer::class)->normalize($rows[0], $definition);
if ($normalized['venue_address'] !== AfasLiveCalendar::ADDRESS || $normalized['country_code'] !== 'NL'
    || $normalized['artwork_url'] !== $image || $normalized['time_to_be_confirmed']) {
    throw new RuntimeException('AFAS fixture did not pass shared publication guards.');
}
$fetcher = new class($index, $address, $details) extends EventSourceFetcher {
    public array $calls = [];
    public function __construct(private string $index, private string $address, private array $details) {}
    public function fetch(array $definition): string
    {
        $url = $definition['url'] ?? '';
        $this->calls[] = $url;
        if ($url === AfasLiveCalendar::URL) return $this->index;
        if ($url === AfasLiveCalendar::ADDRESS_URL) return $this->address;
        if (isset($this->details[$url])) return $this->details[$url];
        throw new RuntimeException('AFAS fake HTTP requested an unreviewed host.');
    }
};
$projection = $adapter->fetch([...$definition, '_dry_run' => true], $fetcher);
if (count($fetcher->calls) !== 4 || $fetcher->calls[0] !== AfasLiveCalendar::ADDRESS_URL
    || $fetcher->calls[1] !== AfasLiveCalendar::URL) {
    throw new RuntimeException('AFAS fetch skipped identity proof or exceeded its fake HTTP detail set.');
}
$parser = app(EventFeedParser::class);
$parsed = $parser->parse($projection, 'afas-live-public', AfasLiveCalendar::URL, $definition);
if (count($parsed) !== 1) throw new RuntimeException('AFAS projection failed the shared parser.');
$tampered = json_decode($projection, true, 24, JSON_THROW_ON_ERROR);
$tampered['events'][0]['artwork_url'] = 'https://outside.test/fake.jpg';
try {
    $parser->parse(json_encode($tampered, JSON_THROW_ON_ERROR), 'afas-live-public', AfasLiveCalendar::URL, $definition);
    throw new RuntimeException('AFAS accepted an off-host flyer.');
} catch (RuntimeException $error) {
    if (! str_contains($error->getMessage(), 'reviewed performance')) throw $error;
}
echo "PASS AFAS Live exact timed first-party sessions and bounded fake HTTP fetch\n";
