<?php

return [
    'enabled' => env('COMPLIANCE_MONITOR_ENABLED', true),
    // Explicit operational scope, never inferred from a person's email or language.
    'operating_countries' => ['GH'],
    // Populate only after a qualified reviewer has vetted the stated scope.
    // 'GH' => ['reviewed_at' => 'YYYY-MM-DD', 'valid_until' => 'YYYY-MM-DD',
    //          'scope' => 'Specific reviewed activities', 'reference_ids' => ['ghana']],
    // An official reference being reachable does not create a vetted review.
    'country_reviews' => [],
];
