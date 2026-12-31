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
use App\Services\EventSources\CasaDaMusicaCalendar;
use App\Services\EventSources\EventFeedParser;

$defaults = ['timezone' => 'Europe/Lisbon', 'country_code' => 'PT', 'city' => 'Porto', 'venue_name' => 'Casa da Música'];
$source = config('event_sources.sources.casa-da-musica-official');
if (! ($source['enabled'] ?? false) || ! ($source['fetch_enabled'] ?? false)
    || ! ($source['official'] ?? false) || ! ($source['auto_publish'] ?? false)
    || empty($source['verified_at'])) {
    throw new RuntimeException('Reviewed Casa da Música source is not enabled for verified automatic refresh.');
}
$reference = new DateTimeImmutable('2026-12-23 12:00:00', new DateTimeZone('Europe/Lisbon'));
$card = static function (string $name, string $wall, string $room, string $slug, string $art,
    bool $booking = true): string {
    $detail = 'https://casadamusica.com/event/'.$slug.'/?selected_session=58359';
    $date = (new DateTimeImmutable($wall, new DateTimeZone('Europe/Lisbon')))->format('d.m.Y');
    return '<div itemscope itemtype="https://schema.org/Event"><div>'
        .'<div><div><time datetime="'.$wall.'">'.$date.'</time><time datetime="'.$wall.'">21:00</time></div>'
        .'<div class="text-right uppercase"><div>'.$room.'</div></div></div>'
        .'<div><a href="'.$detail.'"><img src="'.$art.'"></a></div>'
        .'<h2><a itemprop="name" href="'.$detail.'">'.$name.'</a></h2>'
        .($booking ? '<a href="https://casadamusica.com/bilheteira/events/0d46e448-0158-40b9-a803-c08f775fa66b/sessions/64a605e5-49c1-44c2-87a9-2a6d2beca732">Bilhetes</a>' : '')
        .'</div></div>';
};
$art = 'https://casadamusica.com/wp-content/uploads/2026/09/20261226-BuddaPowerBlues.jpg';
$body = '<html><head><title>Agenda - Casa da Música</title><link rel="next" href="https://casadamusica.com/agenda/page/2/"></head><body>'
    .$card('Budda Power Blues', '2026-12-26 21:00:00', 'Sala 2', 'budda-power-blues', $art)
    .$card('UHF', '2026-12-26 21:30:00', 'Sala Suggia', 'uhf', $art, false)
    .$card('Wrong venue', '2026-12-26 21:00:00', 'Other theatre', 'wrong-venue', $art)
    .$card('Bad poster', '2026-12-26 21:00:00', 'Sala 2', 'bad-poster', 'https://elsewhere.example/art.jpg')
    .$card('Old show', '2026-12-20 21:00:00', 'Sala 2', 'old-show', $art)
    .'</body></html>';
$adapter = app(CasaDaMusicaCalendar::class);
$rows = $adapter->parse($body, CasaDaMusicaCalendar::INDEX, $defaults, $reference);
if (count($rows) !== 2 || count($adapter->reviewIssues()) !== 3
    || $rows[0]['start_date'] !== '2026-12-26T21:00:00+00:00'
    || $rows[0]['venue_name'] !== 'Casa da Música'
    || count($adapter->nextPageUrls()) !== 1
    || $adapter->nextPageUrls()[0] !== 'https://casadamusica.com/agenda/page/2/'
    || $rows[1]['external_ticket_url'] !== null) {
    throw new RuntimeException('Casa da Música parser accepted a false session or missed safe pagination.');
}
$copyrightArtwork = 'https://casadamusica.com/wp-content/uploads/2026/12/20270109-Yuri-da-Cunha-©Indi-Nunez.jpg';
$encodedCopyrightArtwork = 'https://casadamusica.com/wp-content/uploads/2026/12/20270109-Yuri-da-Cunha-%C2%A9Indi-Nunez.jpg';
$copyrightRows = $adapter->parse(str_replace($art, $copyrightArtwork, $body),
    CasaDaMusicaCalendar::INDEX, $defaults, $reference);
if (count($copyrightRows) !== 2 || $copyrightRows[0]['artwork_url'] !== $encodedCopyrightArtwork
    || app(AnnouncedEventNormalizer::class)->normalize($copyrightRows[0], $source)['artwork_url'] !== $encodedCopyrightArtwork) {
    throw new RuntimeException('A verified publisher image with a copyright symbol was not safely URL-encoded.');
}
$pageTwoBody = str_replace(
    ['<title>Agenda - Casa da Música</title>', '<link rel="next" href="https://casadamusica.com/agenda/page/2/">'],
    ['<title>Agenda - Page 2 of 19 - Casa da Música</title>', ''], $body);
if (count($adapter->parse($pageTwoBody, 'https://casadamusica.com/agenda/page/2/', $defaults, $reference)) !== 2) {
    throw new RuntimeException('The verified second agenda page was not accepted.');
}
try {
    $adapter->parse(str_replace('Page 2 of 19', 'Page 3 of 19', $pageTwoBody),
        'https://casadamusica.com/agenda/page/2/', $defaults, $reference);
    throw new RuntimeException('A mismatched agenda page title was accepted.');
} catch (RuntimeException $exception) {
    if (! str_contains($exception->getMessage(), 'identity is absent')) throw $exception;
}
$normalized = app(AnnouncedEventNormalizer::class)->normalize($rows[0], config('event_sources.sources.casa-da-musica-official'));
if ($normalized['city'] !== 'Porto' || $normalized['country_code'] !== 'PT'
    || $normalized['artwork_url'] !== $art || $normalized['time_to_be_confirmed']
    || ! str_contains($normalized['external_ticket_url'], '/bilheteira/events/')) {
    throw new RuntimeException('Casa da Música session did not pass shared publication guards.');
}
$parser = app(EventFeedParser::class);
$future = new DateTimeImmutable('+7 days', new DateTimeZone('Europe/Lisbon'));
$dispatchBody = '<html><head><title>Agenda - Casa da Música</title>'
    .'<link rel="next" href="https://casadamusica.com/agenda/page/2/"></head><body>'
    .$card('Future concert one', $future->setTime(21, 0)->format('Y-m-d H:i:s'), 'Sala 2', 'future-concert-one', $art)
    .$card('Future concert two', $future->modify('+1 day')->setTime(21, 0)->format('Y-m-d H:i:s'), 'Sala Suggia', 'future-concert-two', $art)
    .'</body></html>';
$parsed = $parser->parse($dispatchBody, 'casa-da-musica-public', CasaDaMusicaCalendar::INDEX, $defaults);
if (count($parsed) !== 2 || $parser->nextPageUrls() !== ['https://casadamusica.com/agenda/page/2/']) {
    throw new RuntimeException('Casa da Música dispatch or next-page handoff failed.');
}
foreach ([
    ['https://unrelated.example/agenda/', $defaults],
    [CasaDaMusicaCalendar::INDEX, [...$defaults, 'city' => 'Lisbon']],
] as [$url, $source]) {
    try {
        $adapter->parse($body, $url, $source, $reference);
        throw new RuntimeException('Casa da Música accepted an unreviewed source.');
    } catch (RuntimeException $exception) {
        if (! str_contains($exception->getMessage(), 'reviewed origin')) {
            throw $exception;
        }
    }
}
echo "PASS Casa da Música bounded official session agenda\n";
