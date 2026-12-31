<?php

$root = getenv('TRYBE_APP_ROOT') ?: dirname(__DIR__, 2);
require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();

set_exception_handler(static function (Throwable $error): void {
    fwrite(STDERR, 'FAIL '.get_class($error).': '.$error->getMessage()."\n");
    exit(1);
});
use App\Services\EventSources\AnnouncedEventNormalizer;
use App\Services\EventSources\EventFeedParser;
use App\Services\EventSources\HubberVenueCalendar;

$reference = new DateTimeImmutable('2026-12-23 12:00:00', new DateTimeZone('Europe/Paris'));
$cases = [
    'folies-bergere-hubber' => [
        'www.foliesbergere.com', 'Folies Bergère', 'hubber_site_foliesbergere8',
        'KINKY BOOTS', 'Kinky-Boots-La-Comedie-Musicale-2027-Billetterie-Paris',
        'kinky-boots.jpg', '2027-02-12', 'Vendredi 12 février 2027 - 20:00',
        '20:00', 'folies_bergere', '2027-02-12T20:00:00+01:00',
    ],
    'casino-de-paris-hubber' => [
        'www.casinodeparis.fr', 'Casino de Paris', 'hubber_site_casinodeparis8',
        "HEREDIS - Show Assassin's Creed", 'Heredis-Show-Assassin-S-Creed-Du-21-Janvier-Au-7-Fevrier-2027-Billetterie-Paris',
        'heredis.jpg', '2027-01-21', 'Jeudi 21 janvier 2027 - 20:00',
        '20:00', 'casino_de_paris', '2027-01-21T20:00:00+01:00',
    ],
];

foreach ($cases as $key => [$host, $venue, $site, $title, $slug, $image, $date, $full, $short, $productVenue, $expected]) {
    $definition = config('event_sources.sources.'.$key);
    $defaults = [
        'timezone' => $definition['default_timezone'], 'country_code' => $definition['default_country_code'],
        'city' => $definition['default_city'], 'venue_name' => $definition['default_venue_name'],
        'allowed_hosts' => $definition['allowed_hosts'], 'artwork_hosts' => $definition['artwork_hosts'],
        'ticket_hosts' => $definition['ticket_hosts'],
    ];
    $detail = 'https://'.$host.'/fr/'.$slug;
    $marker = '/sites/'.$site.'/files/2026/12/'.$image;
    $index = '<html><head><title>'.$venue.'</title></head><body><img src="'.$marker.'">'
        .'<a href="/fr/'.$slug.'">Show 1</a><a href="/fr/Another-Show-Billetterie-Paris">Show 2</a>'
        .'<a href="/fr/Show-D%C3%A9cembre-2027-Billetterie-Paris">Show 3</a>'
        .'<a href="https://evil.example/fr/Unsafe-Billetterie-Paris">Unrelated</a></body></html>';
    $parser = app(EventFeedParser::class);
    $parser->parse($index, 'hubber-venue-public', $definition['url'], $defaults);
    $linked = $parser->nextPageUrls();
    sort($linked);
    $expectedLinks = [$detail, 'https://'.$host.'/fr/Another-Show-Billetterie-Paris',
        'https://'.$host.'/fr/Show-D%C3%A9cembre-2027-Billetterie-Paris'];
    sort($expectedLinks);
    if ($linked !== $expectedLinks) {
        throw new RuntimeException('The first-party index did not expose exactly its bounded official details.');
    }
    $meeting = static fn (string $id, string $day, string $time, string $clock, string $label, string $path) => [
        'id' => $id, 'date' => $day, 'time' => $time, 'time_short' => $clock,
        'title' => $label, 'url' => $path, 'is_sale' => true, 'classname' => 'sale', 'infos' => '',
    ];
    $product = '/fr/product/2349/'.$productVenue.'/'.($productVenue === 'folies_bergere' ? 'kinky_boots' : 'heredis_show_assassin_s_creed');
    $events = [
        $meeting('2343', $date, $full, $short, $title, $product),
        $meeting('2344', $date, 'Lundi 12 février 2027 - 20:00', $short, $title, $product),
        $meeting('2345', $date, $full, $short, 'Another Show', $product),
        $meeting('2346', $date, $full, $short, $title, '/fr/product/2349/other_venue/unsafe'),
        $meeting('2347', $date, $full, $short, $title, $product),
    ];
    $events[4]['classname'] = 'cancelled';
    if ($key === 'folies-bergere-hubber') {
        $events[] = $meeting('2680', '2027-05-09', 'Dimanche 9 mai 2027 - 15:00', '15:00', $title,
            '/fr/product/2686/folies_bergere/kinky_boots');
    }
    $json = htmlspecialchars(json_encode(['events' => $events], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $body = '<html><head><title>'.$title.' | '.$venue.'</title></head><body>'
        .'<picture><img src="'.$marker.'" alt="'.$title.' - '.$venue.' - Billetterie - Paris"></picture>'
        .'<h1 class="manifestation-title">'.$title.'</h1><div class="manifestation-venue">'.$venue.'</div>'
        .'<input type="hidden" name="meeting_calendar[calendar_events]" value="'.$json.'"></body></html>';
    $adapter = app(HubberVenueCalendar::class);
    $rows = $adapter->parse($body, $detail, $defaults, $reference);
    if (count($rows) !== ($key === 'folies-bergere-hubber' ? 2 : 1) || count($adapter->reviewIssues()) !== 4
        || $rows[0]['start_date'] !== $expected || $rows[0]['end_date'] !== $date
        || $rows[0]['end_time_to_be_confirmed'] !== true
        || $rows[0]['external_ticket_url'] !== 'https://'.$host.$product
        || $rows[0]['artwork_url'] !== 'https://'.$host.$marker) {
        throw new RuntimeException('A Hubber show admitted an invented or unrelated occurrence.');
    }
    if ($key === 'folies-bergere-hubber' && $rows[1]['start_date'] !== '2027-05-09T15:00:00+02:00') {
        throw new RuntimeException('The Paris summer-time offset was lost.');
    }
    $normalized = app(AnnouncedEventNormalizer::class)->normalize($rows[0], $definition);
    if ($normalized['time_to_be_confirmed'] || ! $normalized['end_time_to_be_confirmed']
        || $normalized['venue_name'] !== $venue || $normalized['country_code'] !== 'FR') {
        throw new RuntimeException('The exact first-party meeting failed normal event validation.');
    }
    $withoutMeetings = preg_replace('~<input type="hidden" name="meeting_calendar\[calendar_events\]"[^>]*>~', '', $body);
    if ($adapter->parse($withoutMeetings, $detail, $defaults, $reference) !== []
        || count($adapter->reviewIssues()) !== 1) {
        throw new RuntimeException('An undated show detail was not held for review.');
    }
    foreach ([
        ['https://elsewhere.example/fr/'.$slug, $defaults],
        [$detail, [...$defaults, 'venue_name' => 'Another Venue']],
    ] as [$url, $wrongDefaults]) {
        try {
            $adapter->parse($body, $url, $wrongDefaults, $reference);
            throw new RuntimeException('An unreviewed venue was accepted.');
        } catch (RuntimeException $exception) {
            if (! str_contains($exception->getMessage(), 'reviewed first-party')) {
                throw $exception;
            }
        }
    }
}

$definition = config('event_sources.sources.folies-bergere-hubber');
$defaults = [
    'timezone' => 'Europe/Paris', 'country_code' => 'FR', 'city' => 'Paris',
    'venue_name' => 'Folies Bergère', 'allowed_hosts' => $definition['allowed_hosts'],
    'artwork_hosts' => $definition['artwork_hosts'], 'ticket_hosts' => $definition['ticket_hosts'],
];
$links = implode('', array_map(static fn ($number) => '<a href="/fr/Show-'.$number.'-Billetterie-Paris">Show</a>', range(1, 24)));
$index = '<html><head><title>Folies Bergère</title></head><body>'
    .'<img src="/sites/hubber_site_foliesbergere8/files/marker.jpg">'.$links.'</body></html>';
$adapter = app(HubberVenueCalendar::class);
$adapter->parse($index, $definition['url'], $defaults, $reference);
$first = $adapter->nextPageUrls();
$adapter->parse($index, $definition['url'], $defaults, $reference->modify('+1 day'));
$second = $adapter->nextPageUrls();
if (count($first) !== HubberVenueCalendar::MAX_DETAILS || count($second) !== HubberVenueCalendar::MAX_DETAILS
    || count(array_unique([...$first, ...$second])) !== 24) {
    throw new RuntimeException('The bounded daily detail cursor did not cover the larger official index.');
}

echo "PASS first-party Hubber meeting calendars and publication guards\n";
