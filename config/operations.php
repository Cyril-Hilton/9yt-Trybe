<?php
return [
    'enabled' => env('OPERATIONS_AGENT_ENABLED', true),
    // The ordinary supervisor checks the existing five-minute source job.
    'source_refresh_watchdog_enabled' => env('OPERATIONS_SOURCE_REFRESH_WATCHDOG_ENABLED', true),
    'report_email' => env('OPERATIONS_REPORT_EMAIL', '9yttrybe@gmail.com'),
    'recommendation_email' => env('OPERATIONS_RECOMMENDATION_EMAIL', 'cyrilhilton11@gmail.com'),
    'escalation_email' => env('OPERATIONS_ESCALATION_EMAIL', 'cyrilhilton11@gmail.com'),
    'hosting_case' => [
        'enabled' => env('AVESHOST_885566_ENABLED', false),
        'ticket_address' => env('AVESHOST_885566_TICKET_ADDRESS', ''),
        'registered_mailbox' => env('AVESHOST_885566_REGISTERED_MAILBOX', ''),
        'authorized_delegate' => env('AVESHOST_885566_AUTHORIZED_DELEGATE', ''),
        'sender_verified' => env('AVESHOST_885566_SENDER_VERIFIED', false),
        'receiving_gateway' => env('AVESHOST_885566_RECEIVING_GATEWAY', ''),
        'message_id' => env('AVESHOST_885566_MESSAGE_ID', ''),
        'subject' => env('AVESHOST_885566_SUBJECT', ''),
        'opened_at' => env('AVESHOST_885566_OPENED_AT', ''),
        'followup_hours' => 24,
    ],
    'report_day' => 1,
    'report_hour' => 8,
    'timezone' => 'Africa/Accra',
    // Optional trusted CI bridge. Never receive commands from chat, feeds or email.
    'incident_webhook' => env('OPERATIONS_INCIDENT_WEBHOOK'),
    'incident_webhook_secret' => env('OPERATIONS_INCIDENT_WEBHOOK_SECRET'),
    'incident_feed_key' => env('OPERATIONS_INCIDENT_FEED_KEY', ''),
    // Set by the trusted deployment process only after the matching release is live.
    'deployed_release_sha' => env('OPERATIONS_DEPLOYED_RELEASE_SHA', ''),
];
