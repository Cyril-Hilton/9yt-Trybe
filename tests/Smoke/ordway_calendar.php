<?php

$root = getenv('TRYBE_APP_ROOT') ?: dirname(__DIR__, 2);
require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();

set_exception_handler(static function (Throwable $error): void {
    fwrite(STDERR, 'FAIL '.get_class($error).': '.$error->getMessage()."\n");
    exit(1);
});
$definition = config('event_sources.sources.ordway-saint-paul-official');
if (($definition['enabled'] ?? null) !== true || ($definition['auto_publish'] ?? null) !== true
    || ($definition['format'] ?? null) !== 'venue-index-jsonld'
    || ($definition['allow_local_datetime'] ?? null) !== true) {
    throw new RuntimeException('Reviewed Ordway source was not enabled after its live dry run.');
}
$url = 'https://ordway.org/events/oh-mary/';
$event = static fn (string $id, string $venue): array => [
    '@type' => 'TheaterEvent', '@id' => $url.'#/schema/event/'.$id,
    'url' => $url, 'name' => 'Oh, Mary!', 'startDate' => '2027-01-06T19:30',
    'endDate' => '2027-01-06T19:30',
    'location' => ['@type' => 'PerformingArtsTheater', 'name' => $venue,
        'address' => ['@type' => 'PostalAddress', 'streetAddress' => '345 Washington St',
            'addressLocality' => 'Saint Paul', 'addressRegion' => 'MN',
            'postalCode' => '55102', 'addressCountry' => 'US']],
    'image' => ['@type' => 'ImageObject',
        'url' => 'https://images.ctfassets.net/won472nmlkwa/5ZUQWKaJAwJpTpTnGGDC2X/example/oh-mary.png'],
    'offers' => ['@type' => 'Offer', 'url' => 'https://boxoffice.ordway.org/Online/mapSelect.asp?performance_ids=approved'],
];
$html = '<html><script type="application/ld+json">'.json_encode([
    '@context' => 'https://schema.org', '@graph' => [$event('verified', 'Ordway Music Theater')],
], JSON_THROW_ON_ERROR).'</script></html>';
$parser = app(\App\Services\EventSources\EventFeedParser::class);
$defaults = ['timezone' => $definition['default_timezone'], 'country_code' => 'US',
    'city' => 'Saint Paul', 'allow_local_datetime' => true, 'match_wall_timezone' => true,
    'only_source_url' => $url];
$rows = $parser->parse($html, 'jsonld', $url, $defaults);
if (count($rows) !== 1 || $rows[0]['start_date'] !== '2027-01-06T19:30:00-06:00') {
    throw new RuntimeException('Ordway local wall time did not use verified Saint Paul timezone.');
}
$normalized = app(\App\Services\EventSources\AnnouncedEventNormalizer::class)->normalize($rows[0], $definition);
if ($normalized['venue_name'] !== 'Ordway Music Theater' || $normalized['city'] !== 'Saint Paul'
    || $normalized['country_code'] !== 'US' || ! str_contains($normalized['artwork_url'], '/won472nmlkwa/')) {
    throw new RuntimeException('Official event venue, location or artwork was lost.');
}
$wrong = $parser->parse(str_replace('Ordway Music Theater', 'Other Theater', $html), 'jsonld', $url, $defaults);
try {
    app(\App\Services\EventSources\AnnouncedEventNormalizer::class)->normalize($wrong[0], $definition);
    throw new RuntimeException('An unrelated venue was admitted.');
} catch (InvalidArgumentException $expected) {
    // A different venue cannot borrow the Ordway address or timezone.
}
echo "PASS Ordway local-time source, named hall, artwork and mismatched-venue guard\n";
