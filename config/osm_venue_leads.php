<?php

return [
    // Leave disabled until pyosmium and the production PHP smoke checks pass.
    'enabled' => (bool) env('OSM_VENUE_LEADS_ENABLED', false),
    'python' => env('OSM_VENUE_LEADS_PYTHON', 'python3'),
    'daily_download_limit' => 2,
    'daily_database_write_limit' => 30,
    'daily_probe_limit' => 20,
    'country' => 'CV',
];
