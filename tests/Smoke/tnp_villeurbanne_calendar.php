<?php

$root = getenv('TRYBE_APP_ROOT') ?: dirname(__DIR__, 2);
require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();
set_exception_handler(static function (Throwable $exception): void {
    fwrite(STDERR, 'FAIL '.get_class($exception).': '.$exception->getMessage()."\n");
    exit(1);
});

use App\Services\EventSources\AnnouncedEventNormalizer;
use App\Services\EventSources\EventFeedParser;
use App\Services\EventSources\EventSourceFetcher;
use App\Services\EventSources\TnpVilleurbanneCalendar;

$zone = new DateTimeZone('Europe/Paris');
$reference = new DateTimeImmutable('now', $zone);
$day = $reference->modify('+10 days')->setTime(20, 0)->format('Y-m-d');
$nextDay = $reference->modify('+11 days')->setTime(20, 0)->format('Y-m-d');
$showA = 'https://www.tnp-villeurbanne.com/spectacle/fixture-zone-dattente/';
$showB = 'https://www.tnp-villeurbanne.com/spectacle/fixture-mobile-homes/';
$showC = 'https://www.tnp-villeurbanne.com/spectacle/fixture-unmatched-title/';
$imageA = 'https://www.tnp-villeurbanne.com/app/uploads/2026/04/6_Zone_dattente.jpg';
$imageB = 'https://www.tnp-villeurbanne.com/app/uploads/2026/11/Mobile_Homes_1.jpg';
$card = static function (string $name, string $url, string $time, string $room, bool $booking = true): string {
    return '<li class="agenda__month-day-post"><div class="agenda-manifestation-item">'
        .'<time class="agenda-manifestation-item__time" datetime="'.$time.'">'.$time.'</time>'
        .'<a class="agenda-manifestation-item__title" href="'.$url.'">'.$name.'</a>'
        .'<p class="manifestation-place">'.$room.'</p>'
        .($booking ? '<a href="https://indiv.themisweb.fr/0193/fEventChoiceIsMade.aspx?idstructure=0193&amp;idevent=886">Réserver</a>' : '')
        .'</div></li>';
};
$dayGroup = static function (string $date, string $cards): string {
    return '<li class="agenda__month-day"><h3 class="agenda__month-day-title"><time datetime="'.$date.'">'.$date.'</time></h3>'
        .'<ul class="agenda__month-day-posts">'.$cards.'</ul></li>';
};
$index = '<html><head><title>Agenda - Théâtre National Populaire</title></head><body><ul>'
    .$dayGroup($day,
        $card('Zone d’Attente', $showA, '20:00', 'salle Roger-Planchon')
        .$card('Offsite', $showA, '21:00', 'Another theatre')
        .$card('No exact time', $showA, 'TBA', 'salle Roger-Planchon')
        .$card('Unmatched Title', $showC, '19:00', 'salle Roger-Planchon'))
    .$dayGroup($nextDay,
        $card('Mobile Homes', $showB, '18:30', 'salle Jean-Bouise', false)
        .$card('Outside host', 'https://unrelated.example/spectacle/wrong/', '20:00', 'salle Jean-Bouise'))
    .'</ul></body></html>';
$detail = static function (string $name, string $image): string {
    return '<html><head><meta property="og:image" content="'.$image.'"></head><body><h1>'.$name.'</h1></body></html>';
};
$details = [
    $showA => $detail('Zone d’Attente', $imageA),
    $showB => $detail('Mobile Homes', $imageB),
    $showC => $detail('A different show', $imageA),
];
$adapter = app(TnpVilleurbanneCalendar::class);
$rows = $adapter->fromPages($index, $details, $reference);
if (count($rows) !== 2 || $rows[0]['source_url'] !== $showA || $rows[0]['artwork_url'] !== $imageA
    || $rows[0]['summary'] !== 'salle Roger-Planchon at Théâtre National Populaire.'
    || $rows[0]['external_ticket_url'] !== $showA
    || $rows[1]['source_url'] !== $showB || $rows[1]['external_ticket_url'] !== null
    || $rows[1]['summary'] !== 'salle Jean-Bouise at Théâtre National Populaire.'
    || count($adapter->reviewIssues()) < 4) {
    throw new RuntimeException('TNP admitted an offsite, wrong-hall, undated or unmatched show.');
}
$definition = config('event_sources.sources.tnp-villeurbanne-official');
if (($definition['enabled'] ?? false) !== true || ($definition['fetch_enabled'] ?? false) !== true
    || ($definition['auto_publish'] ?? false) !== true || empty($definition['verified_at'])) {
    throw new RuntimeException('The reviewed TNP source is not configured for verified publication.');
}
$normalized = app(AnnouncedEventNormalizer::class)->normalize($rows[0], $definition);
if ($normalized['city'] !== 'Villeurbanne' || $normalized['country_code'] !== 'FR'
    || $normalized['artwork_url'] !== $imageA || $normalized['time_to_be_confirmed']
    || $normalized['venue_address'] !== '8 Place Lazare-Goujon, 69100 Villeurbanne, France') {
    throw new RuntimeException('TNP session did not pass shared publication guards.');
}
$fetcher = new class($index, $details) extends EventSourceFetcher {
    public array $calls = [];
    public function __construct(private string $index, private array $details) {}
    public function fetch(array $definition): string
    {
        $url = $definition['url'] ?? '';
        $this->calls[] = $url;
        if ($url === TnpVilleurbanneCalendar::URL) return $this->index;
        if (isset($this->details[$url])) return $this->details[$url];
        throw new RuntimeException('Test fetched an unreviewed show URL.');
    }
};
$projection = $adapter->fetch([...$definition, '_dry_run' => true], $fetcher);
if (count($fetcher->calls) !== 4 || $fetcher->calls[0] !== TnpVilleurbanneCalendar::URL) {
    throw new RuntimeException('TNP fetch exceeded or skipped its reviewed show set.');
}
$parser = app(EventFeedParser::class);
$parsed = $parser->parse($projection, 'tnp-villeurbanne-public', TnpVilleurbanneCalendar::URL,
    ['timezone' => 'Europe/Paris', 'country_code' => 'FR', 'city' => 'Villeurbanne', 'venue_name' => 'Théâtre National Populaire']);
if (count($parsed) !== 2 || count($parser->reviewIssues()) < 4) {
    throw new RuntimeException('TNP fetch projection failed the standard source parser.');
}
$tampered = json_decode($projection, true, 24, JSON_THROW_ON_ERROR);
$tampered['events'][0]['artwork_url'] = 'https://unrelated.example/art.jpg';
try {
    $parser->parse(json_encode($tampered, JSON_THROW_ON_ERROR), 'tnp-villeurbanne-public', TnpVilleurbanneCalendar::URL,
        ['timezone' => 'Europe/Paris', 'country_code' => 'FR', 'city' => 'Villeurbanne', 'venue_name' => 'Théâtre National Populaire']);
    throw new RuntimeException('A changed TNP artwork origin was accepted.');
} catch (RuntimeException $exception) {
    if (! str_contains($exception->getMessage(), 'reviewed date')) throw $exception;
}
echo "PASS TNP Villeurbanne exact sessions and first-party artwork guards\n";
