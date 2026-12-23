<?php

require_once getenv('TRYBE_TEST_ROOT')
    ? rtrim(getenv('TRYBE_TEST_ROOT'), '/').'/vendor/autoload.php'
    : dirname(__DIR__, 2).'/vendor/autoload.php';

$root = getenv('TRYBE_TEST_ROOT') ?: dirname(__DIR__, 2);
$app = require $root.'/bootstrap/app.php';
$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$config = require (getenv('TRYBE_TEST_CONFIG') ?: $root.'/config/event_sources.php');
$source = $config['sources']['newmorning-paris'];
$body = file_get_contents(getenv('TRYBE_TEST_HTML') ?: throw new RuntimeException('A live homepage snapshot is required.'));
$parser = $app->make(\App\Services\EventSources\EventFeedParser::class);
$rows = $parser->parse($body, 'jsonld', $source['url'], [
    'timezone' => $source['default_timezone'],
    'country_code' => $source['default_country_code'],
    'city' => $source['default_city'],
    'venue_name' => $source['default_venue_name'],
]);
$binder = $app->make(\App\Services\EventSources\VerifiedVenueIdentity::class);
$urls = [];
$valid = 0;
foreach ($rows as $row) {
    if (! is_string($row['source_url'] ?? null)
        || ! preg_match('~^https://www\.newmorning\.com/[0-9]{8}-[0-9]+-[a-z0-9-]+\.html$~D', $row['source_url'])) {
        throw new RuntimeException('A concert lacks its distinct official detail page.');
    }
    $bound = $binder->bind($row, $source);
    if ($bound['city'] !== 'Paris' || $bound['country_code'] !== 'FR'
        || \App\Services\EventSources\VerifiedVenueIdentity::distance(
            (float) ($row['venue_latitude'] ?? 0), (float) ($row['venue_longitude'] ?? 0),
            48.87306825765204, 2.3533229065468597) > .25) {
        throw new RuntimeException('A concert is not physically bound to New Morning Paris.');
    }
    $urls[$row['source_url']] = true;
    if (strtotime($row['start_date']) > time()) $valid++;
}
if ($valid < 2 || count($urls) < 2) throw new RuntimeException('The source is not a repeatable future calendar.');
echo json_encode(['rows' => count($rows), 'future' => $valid, 'distinct_detail_pages' => count($urls)])."\n";
