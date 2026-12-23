<?php

// Read-only live proof for a previously verified cinema source. Never publishes.
$root = getenv('TRYBE_TEST_ROOT') ?: dirname(__DIR__, 2);
require_once $root.'/vendor/autoload.php';
require_once getenv('TRYBE_TEST_CLASS') ?: $root.'/app/Services/EventSources/VenueCalendarVerifier.php';
$app = require $root.'/bootstrap/app.php';
$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$candidate = \Illuminate\Support\Facades\DB::table('venue_calendar_candidates')
    ->where('host', 'krone-theater.de')->first();
if (! $candidate) throw new RuntimeException('The verified venue evidence is missing.');
$venue = json_decode($candidate->provider_evidence, true, 32, JSON_THROW_ON_ERROR);
$proof = $app->make(\App\Services\EventSources\VenueCalendarVerifier::class)
    ->verify($venue, microtime(true) + 42, true);
$rows = $proof['rows'];
echo json_encode([
    'format' => $proof['definition']['format'],
    'url' => $proof['definition']['url'],
    'rows' => count($rows),
    'unique_details' => count(array_unique(array_column($rows, 'source_url'))),
], JSON_THROW_ON_ERROR)."\n";
