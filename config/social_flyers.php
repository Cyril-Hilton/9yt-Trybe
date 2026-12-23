<?php

return [
    // Enable only after the existing primary provider's vision capability is reviewed.
    'vision_enabled' => env('SOCIAL_FLYER_VISION_ENABLED', false),
    'daily_limit' => 20,
    'max_per_run' => 2,
    // Operator-reviewed exact public post targets; no arbitrary URLs from users/models.
    // key => ['post_hosts'=>[], 'image_hosts'=>[], 'timezone'=>'Africa/Accra',
    //         'location'=>['country_code'=>'GH', 'city'=>'Accra', 'venue_names'=>[]],
    //         'posts'=>[['url'=>..., 'image_url'=>..., 'published_at'=>...,
    //                    'hosted_at_source_venue'=>true]]]
    // The optional assertion applies only to one reviewed post on the
    // verified venue's own source. It allows an omitted venue name on its
    // artwork to inherit the reviewed location; never use it for a repost.
    // Readable letters in a venue logo are treated as a printed venue name
    // only when they match this source's reviewed venue_names aliases.
    // Each key must also identify an enabled, verified official event_sources source.
    'sources' => [
        'bhimfestival-com' => [
            'post_hosts' => ['www.bhimfestival.com'],
            'image_hosts' => ['res.cloudinary.com'],
            'timezone' => 'Africa/Accra',
            'location' => ['country_code' => 'GH', 'city' => 'Accra', 'venue_names' => ['UG-Sports Stadium Legon', 'UG Sports Stadium', 'University Of Ghana Sports Stadium', 'University of Ghana Sports Stadium, Legon']],
            'posts' => [[
                'url' => 'https://www.bhimfestival.com/news',
                'image_url' => 'https://res.cloudinary.com/dg8kkh3xx/image/upload/v1792926227/events/dv83fnkhstmucrvwhju8.jpg',
                'published_at' => null,
                'ticket_url' => 'https://www.veetickets.com/events/bhimfestival2026',
                'ussd_code' => '*714*2026#',
                // Read the genuine current flyer as a controlled knowledge probe.
                // This never creates or changes the already approved event.
                'existing_event_id' => 14,
                'expected_title_keywords' => ['bhim'],
            ]],
        ],
    ],
];
