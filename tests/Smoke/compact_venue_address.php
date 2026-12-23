<?php

// Run against the staged verifier on a server with the application installed.
$root = getenv('TRYBE_APP_ROOT') ?: dirname(__DIR__, 2);
require $root.'/vendor/autoload.php';
$stagedClass = getenv('TRYBE_STAGED_CLASS');
if ($stagedClass) {
    require $stagedClass;
}
$app = require $root.'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Services\EventSources\VerifiedVenueAddress;
use Illuminate\Support\Facades\Cache;

$verifier = new VerifiedVenueAddress;
$venue = ['name' => 'Gulbenkian Theatre', 'aliases' => [], 'country_code' => 'GB',
    'country_name' => 'United Kingdom', 'latitude' => 48.12345, 'longitude' => 1.23456];
$body = '<html><head><title>Contact - Gulbenkian</title></head><body>'
    .'<address>Gulbenkian, University of Kent, Canterbury, Kent CT2 7NB</address></body></html>';
$address = ['name' => 'Gulbenkian Theatre', 'country_code' => 'gb', 'city' => 'Canterbury',
    'postcode' => 'CT2 7NB', 'street' => 'Giles Lane', 'lat' => 48.12347, 'lon' => 1.23456,
    'distance' => 3, 'result_type' => 'amenity'];
$key = 'events:verified-venue-address:v1:'.hash('sha256', sprintf('%.5f,%.5f', 48.12345, 1.23456));
$assert = static function (bool $pass, string $message): void {
    if (! $pass) {
        throw new RuntimeException($message);
    }
};
try {
    Cache::put($key, $address, now()->addMinute());
    $proof = $verifier->resolve($body, $venue, 'https://gulbenkian.example.com/contact/', microtime(true) + 12);
    $assert(($proof['city'] ?? null) === 'Canterbury', 'The exact named compact address was rejected.');
    $assert($verifier->resolve(str_replace('CT2 7NB', 'CT2 7ZZ', $body), $venue,
        'https://gulbenkian.example.com/contact/', microtime(true) + 12) === null, 'A wrong postcode passed.');
    Cache::put($key, [...$address, 'name' => 'Another Theatre'], now()->addMinute());
    $assert($verifier->resolve($body, $venue, 'https://gulbenkian.example.com/contact/', microtime(true) + 12) === null,
        'A different mapped venue passed.');
    Cache::put($key, [...$address, 'lat' => 48.125, 'distance' => 120], now()->addMinute());
    $assert($verifier->resolve($body, $venue, 'https://gulbenkian.example.com/contact/', microtime(true) + 12) === null,
        'A distant mapped venue passed.');
    $contact = '<html><head><title>Contact - Gulbenkian Theatre</title></head><body>'
        .'<address>Gulbenkian Theatre, Giles Lane 5, Canterbury</address></body></html>';
    $noPostcode = [...$address, 'housenumber' => '5', 'postcode' => ''];
    Cache::put($key, $noPostcode, now()->addMinute());
    $proof = $verifier->resolve($contact, $venue, 'https://gulbenkian.example.com/contact/', microtime(true) + 12);
    $assert(($proof['address_provider'] ?? null) === 'geoapify-reverse-contact-v1',
        'An exact named contact address with independently mapped coordinates was rejected when the map omitted postcode.');
    $assert($verifier->resolve($contact, $venue, 'https://gulbenkian.example.com/events/', microtime(true) + 12) === null
        && $verifier->lastRejectionReason() === 'address_field_missing_postcode',
        'A calendar page cannot use the contact-only proof.');
    $assert($verifier->resolve(str_replace('Lane 5', 'Lane 8', $contact), $venue,
        'https://gulbenkian.example.com/contact/', microtime(true) + 12) === null,
        'A conflicting street number passed the contact proof.');
    Cache::put($key, [...$noPostcode, 'name' => 'Another Theatre'], now()->addMinute());
    $assert($verifier->resolve($contact, $venue, 'https://gulbenkian.example.com/contact/', microtime(true) + 12) === null,
        'A different mapped venue passed the contact proof.');
    echo "compact address: eight checks passed\n";
} finally {
    Cache::forget($key);
}
