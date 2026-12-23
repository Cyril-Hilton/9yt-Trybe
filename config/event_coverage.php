<?php

return [
    // Operational warning thresholds, never targets used to manufacture listings.
    'targets' => [
        ['country_code' => 'GH', 'city' => 'Accra', 'timezone' => 'Africa/Accra', 'days' => 60, 'minimum_upcoming' => (int) env('EVENT_COVERAGE_ACCRA_MINIMUM', 1000)],
    ],
    'daily_window_days' => 30,
    'venue_stale_days' => 7,
    'source_stale_hours' => 24,
    'venue_watchlist' => [
        ['name' => 'Enzo', 'aliases' => ['Enzo']],
        ['name' => 'G+', 'aliases' => ['G+', 'G Plus', 'GPlus']],
        ['name' => 'ACE', 'aliases' => ['ACE']],
        ['name' => 'Kruna', 'aliases' => ['Kruna']],
        ['name' => 'Kona', 'aliases' => ['Kona']],
        ['name' => 'MOOD', 'aliases' => ['MOOD']],
        ['name' => 'Bloom', 'aliases' => ['Bloom']],
        ['name' => 'Club Rave', 'aliases' => ['Club Rave', 'ClubRave']],
        ['name' => 'Frozen Cabana', 'aliases' => ['Frozen Cabana', 'FrozenCabana']],
    ],
];
