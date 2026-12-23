<?php

return [
    // Requires a Search Console property grant for this service account. The
    // credential file must live outside the application root.
    'enabled' => (bool) env('SEARCH_CONSOLE_ENABLED', false),
    'property' => env('SEARCH_CONSOLE_PROPERTY', 'sc-domain:9yttrybe.com'),
    'service_account_file' => env('SEARCH_CONSOLE_SERVICE_ACCOUNT_FILE', ''),
    'sample_paths' => ['/', '/events', '/news', '/places', '/blog'],
];
