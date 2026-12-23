<?php

use App\Services\EventSources\AnnouncedEventNormalizer;
use App\Services\EventSources\ConfiguredEventSources;
use App\Services\EventSources\EventFeedParser;
use Illuminate\Contracts\Console\Kernel;

$root = getenv('TRYBE_TEST_ROOT') ?: dirname(__DIR__, 2);
require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$source = app(ConfiguredEventSources::class)->definition('horseshoe-toronto');
$card = static function (string $name, string $slug, string $date, string $next, string $image, string $visibleDate, string $doors): string {
    $schema = ['@type' => 'Event', 'name' => $name, 'startDate' => $date, 'endDate' => $next,
        'eventStatus' => 'https://schema.org/EventScheduled',
        'location' => ['name' => 'Horseshoe Tavern', 'address' => ['streetAddress' => '370 Queen Street W',
            'addressLocality' => 'Toronto', 'addressRegion' => 'ON', 'postalCode' => 'M5V 2A2', 'addressCountry' => 'Canada']],
        'offers' => ['url' => '/event/'.$slug],
        'image' => 'https://cdn.prod.website-files.com/venue-generic.jpg'];

    return '<div class="collection-item"><script type="application/ld+json">'.json_encode($schema, JSON_THROW_ON_ERROR).'</script>'
        .'<div class="schedule-event"><a href="https://tixr.com/e/123"></a>'
        .'<img class="maxw" src="'.$image.'"><div class="schedule-speaker-name">'.$name.'</div>'
        .'<div class="schedule-event-time tp">'.$visibleDate.'</div><div class="schedule-event-time tp">Door Time:</div>'
        .'<div class="schedule-event-time tp">'.$doors.'</div></div></div>';
};
$one = $card('Night One', 'night-one', 'December 17, 2027', 'December 18, 2027',
    'https://cdn.prod.website-files.com/night-one.webp', 'Friday, December 17, 2027', '8:00 pm');
$two = $card('Night Two', 'night-two', 'December 18, 2027', 'December 19, 2027',
    'https://cdn.prod.website-files.com/night-two.webp', 'Saturday, December 18, 2027', '9:00 pm');
$parser = app(EventFeedParser::class);
$defaults = ['timezone' => 'America/Toronto', 'country_code' => 'CA'];
$rows = $parser->parse('<div id="shows">'.$one.$two.'</div>', 'horseshoe-public', $source['url'], $defaults);
if (count($rows) !== 2 || $parser->reviewIssues() !== []
    || $rows[0]['artwork_url'] !== 'https://cdn.prod.website-files.com/night-one.webp'
    || $rows[0]['start_date'] !== '2027-12-17') {
    throw new RuntimeException('Official calendar did not preserve matching show cards and specific artwork.');
}
$normalized = app(AnnouncedEventNormalizer::class)->normalize($rows[0], $source);
if (! $normalized['time_to_be_confirmed'] || ! $normalized['end_time_to_be_confirmed']) {
    throw new RuntimeException('Unannounced show times must stay unconfirmed.');
}
$bad = str_replace('Saturday, December 18, 2027', 'Sunday, December 19, 2027', $two);
$rows = $parser->parse('<div id="shows">'.$one.$bad.'</div>', 'horseshoe-public', $source['url'], $defaults);
if (count($rows) !== 1 || count($parser->reviewIssues()) !== 1) {
    throw new RuntimeException('A visibly conflicting date was not held for review.');
}
$bad = str_replace('https://cdn.prod.website-files.com/night-two.webp', 'https://evil.example.com/night-two.webp', $two);
$rows = $parser->parse('<div id="shows">'.$one.$bad.'</div>', 'horseshoe-public', $source['url'], $defaults);
if (count($rows) !== 1 || count($parser->reviewIssues()) !== 1) {
    throw new RuntimeException('An untrusted artwork host was not held for review.');
}
echo "Official Toronto card, artwork, date-only and unsafe-card checks passed.\n";
