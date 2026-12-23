<?php

return [
    'enabled' => env('BUFFER_SOCIAL_ENABLED', false),
    'api_key' => env('BUFFER_API_KEY', ''),
    'organization_id' => env('BUFFER_ORGANIZATION_ID', ''),
    'instagram_channel_id' => env('BUFFER_INSTAGRAM_CHANNEL_ID', ''),
    'tiktok_channel_id' => env('BUFFER_TIKTOK_CHANNEL_ID', ''),
    'twitter_channel_id' => env('BUFFER_TWITTER_CHANNEL_ID', ''),
    'account_name' => env('BUFFER_SOCIAL_ACCOUNT_NAME', '9yt.trybe'),
    'twitter_account_name' => env('BUFFER_TWITTER_ACCOUNT_NAME', '9yttrybe'),
    // Buffer is currently investigating failed TikTok photo posts. Keep this
    // off until photo publishing succeeds again; video publishing is separate.
    'tiktok_photo_enabled' => env('BUFFER_TIKTOK_PHOTO_ENABLED', false),
    'daily_limit' => 1,
    'lookahead_days' => 45,
];
