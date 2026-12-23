<?php

require_once getenv('TRYBE_TEST_ROOT')
    ? rtrim(getenv('TRYBE_TEST_ROOT'), '/').'/vendor/autoload.php'
    : dirname(__DIR__, 2).'/vendor/autoload.php';
require_once getenv('TRYBE_TEST_CLASS') ?: dirname(__DIR__, 2).'/app/Services/EventSources/SquarespaceVenueJsonCalendar.php';

use App\Services\EventSources\SquarespaceVenueJsonCalendar;

$site = '60d7d51492e1dd1aae756ce0';
$collection = '60d7d61c6c3ab579ee689ca6';
$identity = ['names' => ['theoldbar'], 'name' => 'The Old Bar', 'country_code' => 'AU',
    'city' => 'Melbourne', 'timezone' => 'Australia/Melbourne',
    'latitude' => -37.798362, 'longitude' => 144.977083,
    'venue_address' => '74-76 Johnston Street, Fitzroy VIC 3065, Australia',
    'address_line1' => '74-76 Johnston Street',
    'address_line2_contains' => ['Fitzroy', '3065'], 'address_country' => 'Australia',
    'calendar_path' => 'gigs', 'squarespace_site_id' => $site, 'squarespace_collection_id' => $collection];
$source = ['allowed_hosts' => ['www.theoldbar.com.au'], 'timezone' => 'Australia/Melbourne',
    'country_code' => 'AU', 'verified_venue_identity' => $identity];
$start = (time() + 8 * 86400) * 1000;
$base = ['id' => str_repeat('a', 24), 'recordType' => 12, 'workflowState' => 1,
    'title' => '🌟 Live Music Friday 💫', 'fullUrl' => '/gigs/live-music-friday',
    'assetUrl' => 'https://images.squarespace-cdn.com/content/v1/'.$site.'/123456789/concert-poster.jpg',
    'startDate' => $start, 'endDate' => $start + 7200000,
    'location' => ['addressTitle' => 'The Old Bar', 'addressLine1' => '74-76 Johnston Street',
        'addressLine2' => 'Fitzroy, VIC, 3065', 'addressCountry' => 'Australia',
        'mapLat' => -37.798362, 'mapLng' => 144.977083]];
$offsite = $base;
$offsite['id'] = str_repeat('b', 24);
$offsite['location']['mapLat'] = -33.8688;
$data = ['website' => ['id' => $site, 'primaryDomain' => 'www.theoldbar.com.au',
    'timeZone' => 'Australia/Melbourne'],
    'collection' => ['id' => $collection, 'urlId' => 'gigs'],
    'upcoming' => [$base, $offsite]];
$parser = new SquarespaceVenueJsonCalendar;
$rows = $parser->parse(json_encode($data, JSON_THROW_ON_ERROR), 'https://www.theoldbar.com.au/gigs?format=json', $source);
if (count($rows) !== 1 || $rows[0]['title'] !== 'Live Music Friday'
    || $rows[0]['venue_name'] !== 'The Old Bar'
    || $rows[0]['external_ticket_url'] !== null || count($parser->reviewIssues()) !== 1) {
    throw new RuntimeException('An offsite or incomplete Squarespace venue event passed the gate.');
}
$data['website']['id'] = str_repeat('c', 24);
$changedPublisherHeld = false;
try {
    $parser->parse(json_encode($data, JSON_THROW_ON_ERROR), 'https://www.theoldbar.com.au/gigs?format=json', $source);
} catch (RuntimeException) {
    $changedPublisherHeld = true;
}
if (! $changedPublisherHeld) throw new RuntimeException('A changed Squarespace publisher was accepted.');
$dated = $base;
$dated['id'] = str_repeat('d', 24);
$dated['fullUrl'] = '/gigs/2027/2/13/club-night';
$dated['endDate'] = $dated['startDate'] + 25 * 3600000;
$data['website']['id'] = $site;
$data['upcoming'] = [$dated];
$longDurationHeld = false;
try {
    $parser->parse(json_encode($data, JSON_THROW_ON_ERROR), 'https://www.theoldbar.com.au/gigs?format=json', $source);
} catch (RuntimeException) {
    $longDurationHeld = true;
}
if (! $longDurationHeld) throw new RuntimeException('An implausibly long venue event passed the gate.');
$dated['endDate'] = $dated['startDate'] + 6 * 3600000;
$data['upcoming'] = [$dated];
$datedRows = $parser->parse(json_encode($data, JSON_THROW_ON_ERROR), 'https://www.theoldbar.com.au/gigs?format=json', $source);
if (count($datedRows) !== 1 || $datedRows[0]['source_url'] !== 'https://www.theoldbar.com.au/gigs/2027/2/13/club-night') {
    throw new RuntimeException('A valid dated calendar detail URL was rejected.');
}
$venueOnly = $source;
$venueOnly['verified_venue_identity']['venue_only_calendar'] = true;
$blank = $base;
$blank['location'] = ['addressTitle' => '', 'addressLine1' => '', 'addressLine2' => '',
    'addressCountry' => '', 'mapLat' => 40.7207559, 'mapLng' => -74.0007613];
$data['upcoming'] = [$blank];
$blankRows = $parser->parse(json_encode($data, JSON_THROW_ON_ERROR), 'https://www.theoldbar.com.au/gigs?format=json', $venueOnly);
if (count($blankRows) !== 1) throw new RuntimeException('The pinned venue-only placeholder was rejected.');
$blank['location']['addressTitle'] = 'Another Venue';
$data['upcoming'] = [$blank];
$conflictHeld = false;
try {
    $parser->parse(json_encode($data, JSON_THROW_ON_ERROR), 'https://www.theoldbar.com.au/gigs?format=json', $venueOnly);
} catch (RuntimeException) {
    $conflictHeld = true;
}
if (! $conflictHeld) throw new RuntimeException('An explicit conflicting venue passed the venue-only gate.');
echo "Squarespace venue JSON proof passed.\n";
