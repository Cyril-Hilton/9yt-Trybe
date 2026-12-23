<?php

return [
    'enabled' => env('EVENT_PREVIEWS_ENABLED', true),
    'max_per_run' => 3,
    'daily_limit' => 24,
    'lookahead_days' => 180,
    'scan_limit' => 200,
    'priority_sources' => ['zaamadisco-com', 'live-gyakie-com', 'bhimfestival-com', 'afrofuture-com'],
    'excluded_sources' => ['mood-weekly', 'mood-accra-weekly'],
    'classified_sources' => [
        'newmorning-paris' => 'music',
        'vortex-london' => 'music',
        'atrane-berlin' => 'music',
        'oaf-sydney' => 'music',
        'horseshoe-toronto' => 'music',
    ],
];
