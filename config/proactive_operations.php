<?php

return [
    'enabled' => env('PROACTIVE_OPERATIONS_ENABLED', true),
    'max_seconds' => 30,
    'minimum_run_interval' => 300,
    'action_cadence' => 900,
    'retention_days' => 35,
    // Search partitions and measurable goals, never claims of current coverage.
    // Provider item IDs are Wikidata countries; actual venues/events still pass
    // the existing independent public-host, identity, location and date verifier.
    'targets' => [
        ['country_code' => 'GH', 'country_item' => 'Q117', 'country_name' => 'Ghana', 'city' => 'Accra', 'timezone' => 'Africa/Accra', 'minimum_upcoming' => 1000],
        ['country_code' => 'NG', 'country_item' => 'Q1033', 'country_name' => 'Nigeria', 'city' => 'Lagos', 'timezone' => 'Africa/Lagos', 'minimum_upcoming' => 100],
        ['country_code' => 'ZA', 'country_item' => 'Q258', 'country_name' => 'South Africa', 'city' => 'Johannesburg', 'timezone' => 'Africa/Johannesburg', 'minimum_upcoming' => 100],
        ['country_code' => 'KE', 'country_item' => 'Q114', 'country_name' => 'Kenya', 'city' => 'Nairobi', 'timezone' => 'Africa/Nairobi', 'minimum_upcoming' => 100],
        ['country_code' => 'GB', 'country_item' => 'Q145', 'country_name' => 'United Kingdom', 'city' => 'London', 'timezone' => 'Europe/London', 'minimum_upcoming' => 100],
        ['country_code' => 'FR', 'country_item' => 'Q142', 'country_name' => 'France', 'city' => 'Paris', 'timezone' => 'Europe/Paris', 'minimum_upcoming' => 100],
        ['country_code' => 'DE', 'country_item' => 'Q183', 'country_name' => 'Germany', 'city' => 'Berlin', 'timezone' => 'Europe/Berlin', 'minimum_upcoming' => 100],
        ['country_code' => 'US', 'country_item' => 'Q30', 'country_name' => 'United States', 'city' => 'New York', 'timezone' => 'America/New_York', 'minimum_upcoming' => 100],
        ['country_code' => 'CA', 'country_item' => 'Q16', 'country_name' => 'Canada', 'city' => 'Toronto', 'timezone' => 'America/Toronto', 'minimum_upcoming' => 100],
        ['country_code' => 'JP', 'country_item' => 'Q17', 'country_name' => 'Japan', 'city' => 'Tokyo', 'timezone' => 'Asia/Tokyo', 'minimum_upcoming' => 100],
        ['country_code' => 'AU', 'country_item' => 'Q408', 'country_name' => 'Australia', 'city' => 'Sydney', 'timezone' => 'Australia/Sydney', 'minimum_upcoming' => 100],
    ],
];
