<?php

use App\Services\EventSources\AnnouncedEventNormalizer;
use App\Services\EventSources\ConfiguredEventSources;
use App\Services\EventSources\EventFeedParser;
use App\Services\EventSources\WhiteRockPublicCalendar;
use Illuminate\Contracts\Console\Kernel;

$root = getenv('TRYBE_APP_ROOT') ?: dirname(__DIR__, 2);
require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$check = static function (bool $ok, string $message): void {
    if (! $ok) {
        throw new RuntimeException($message);
    }
};
$source = $app->make(ConfiguredEventSources::class)->definition('white-rock-hastings');
$adapter = $app->make(WhiteRockPublicCalendar::class);
$check(str_starts_with($adapter->endpoint($source), WhiteRockPublicCalendar::INDEX.'/'), 'The source endpoint is not official.');
$day = now('Europe/London')->addDays(10)->format('Ymd');
$event = [
    'pid' => 12345, 'title' => 'Official Future Show', 'slug' => 'official-future-show',
    'event_date' => (int) $day, 'doors' => '1930',
    'event_venue' => [['name' => 'Main Auditorium', 'slug' => 'main-auditorium']],
    'main_image' => '/wp-content/uploads/2026/12/show.jpg',
    'all_ticket_link' => 'https://store.whiterocktheatre.org.uk/webshop/webticket/shop?event=123',
    'cancelled_status' => false,
];
$body = json_encode([['date' => $day, 'results' => true, 'top-tier' => [
    $event,
    [...$event, 'pid' => 12346, 'slug' => 'studio-show', 'event_venue' => [['name' => 'Studio 27', 'slug' => 'studio']], 'all_ticket_link' => 'https://attacker.example.com/checkout'],
    [...$event, 'pid' => 12347, 'event_venue' => [['name' => 'Other', 'slug' => 'other']]],
    [...$event, 'pid' => 12348, 'event_date' => 20200101],
], 'community' => []]], JSON_THROW_ON_ERROR);
$parser = $app->make(EventFeedParser::class);
$parserContext = ['timezone' => $source['default_timezone'], 'country_code' => $source['default_country_code']];
$rows = $parser->parse($body, 'white-rock-public', $source['url'], $parserContext);
$check(count($rows) === 2 && count($parser->reviewIssues()) === 2, 'Invalid venue or date escaped the reviewed exclusions.');
$check($rows[0]['id'] === 'white-rock-12345-'.$day && $rows[0]['external_ticket_url'] === $event['all_ticket_link'], 'Official occurrence identity or booking link was lost.');
$check($rows[1]['external_ticket_url'] === null && $rows[1]['venue_name'] === 'White Rock Theatre', 'An untrusted booking URL or venue escaped review.');
$normal = $app->make(AnnouncedEventNormalizer::class)->normalize($rows[0], $source);
$check($normal['country_code'] === 'GB' && $normal['city'] === 'Hastings'
    && $normal['end_time_to_be_confirmed'] && $normal['artwork_url'] === 'https://whiterocktheatre.org.uk/wp-content/uploads/2026/12/show.jpg',
    'Normalized location, uncertain end or official artwork is wrong.');
$again = $parser->parse($body, 'white-rock-public', $source['url'], $parserContext);
$check($again[0]['id'] === $rows[0]['id'], 'Occurrence identity changed across refreshes.');

$portsmouth = $app->make(ConfiguredEventSources::class)->definition('portsmouth-guildhall');
$check(str_starts_with($adapter->endpoint($portsmouth), WhiteRockPublicCalendar::PORTSMOUTH_INDEX.'/'),
    'The Portsmouth endpoint is not its first-party calendar.');
$portEvent = [...$event, 'pid' => 67890, 'slug' => 'portsmouth-show',
    'event_venue' => [['name' => 'The Lens Studio', 'slug' => 'guildhall-studio']],
    'all_ticket_link' => 'https://studio.portsmouthguildhall.org.uk/webshop/webticket/shop?event=456'];
$portBody = json_encode([['date' => $day, 'results' => true, 'top-tier' => [
    $portEvent,
    [...$portEvent, 'pid' => 67891, 'slug' => 'outside-ticket', 'all_ticket_link' => 'https://bongosbingo.co.uk/checkout'],
    [...$portEvent, 'pid' => 67892, 'event_venue' => [['name' => 'Other', 'slug' => 'other']]],
], 'community' => []]], JSON_THROW_ON_ERROR);
$portContext = ['timezone' => $portsmouth['default_timezone'], 'country_code' => $portsmouth['default_country_code']];
$portRows = $parser->parse($portBody, 'guildhall-trust-public', $portsmouth['url'], $portContext);
$check(count($portRows) === 2 && count($parser->reviewIssues()) === 1, 'Portsmouth ambiguous room was not held.');
$check($portRows[0]['id'] === 'portsmouth-guildhall-67890-'.$day
    && $portRows[0]['external_ticket_url'] === $portEvent['all_ticket_link']
    && $portRows[1]['external_ticket_url'] === null, 'Portsmouth occurrence identity or ticket host check failed.');
$portNormalized = $app->make(AnnouncedEventNormalizer::class)->normalize($portRows[0], $portsmouth);
$check($portNormalized['city'] === 'Portsmouth' && $portNormalized['venue_name'] === 'Portsmouth Guildhall'
    && $portNormalized['country_code'] === 'GB', 'Portsmouth venue identity was not bound.');
echo "PASS Guildhall Trust official adapters: verified event parsing, holds, identity and normalization. No production data writes.\n";
