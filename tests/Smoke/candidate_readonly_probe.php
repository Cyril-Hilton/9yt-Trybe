<?php

// Read-only source-verification probe. No source or event record is written.
$root = getenv('TRYBE_APP_ROOT') ?: dirname(__DIR__, 2);
require $root.'/vendor/autoload.php';
if ($staged = getenv('TRYBE_STAGED_CLASS')) {
    require $staged;
}
$app = require $root.'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$host = $argv[1] ?? '';
if (! preg_match('/^[a-z0-9.-]{4,253}$/D', $host)) {
    throw new RuntimeException('Specify one existing candidate host.');
}
$row = Illuminate\Support\Facades\DB::table('venue_calendar_candidates')->where('host', $host)->first();
$venue = $row ? json_decode($row->provider_evidence, true) : null;
if (! is_array($venue) || ($venue['website'] ?? '') === '') {
    throw new RuntimeException('No stored candidate venue was found.');
}
try {
    $proof = app(App\Services\EventSources\VenueCalendarVerifier::class)
        ->verify($venue, microtime(true) + 35, true);
    echo json_encode(['status' => 'verified', 'format' => $proof['definition']['format'] ?? null,
        'rows' => count($proof['rows'] ?? []), 'identity' => $proof['evidence']['identity']['address_provider'] ?? 'structured'],
        JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n";
} catch (Throwable $error) {
    echo json_encode(['status' => 'held', 'reason' => mb_substr($error->getMessage(), 0, 300)],
        JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n";
}
