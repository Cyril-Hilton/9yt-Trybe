<?php

$root = getenv('TRYBE_APP_ROOT') ?: dirname(__DIR__, 2);
require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$messages = json_decode(file_get_contents(resource_path('outreach/messages.json')), true, 512, JSON_THROW_ON_ERROR);
foreach (array_keys($messages) as $locale) {
    $prospect = new \App\Models\OutreachProspect(['organisation' => 'Example Venue', 'locale' => $locale]);
    $copy = app(\App\Services\OutreachLanguage::class)->message($prospect, 'https://9yttrybe.com/unsubscribe/test');
    if (substr_count($copy['body'], 'utm_source=trybe_agent&utm_medium=email&utm_campaign=organizer_outreach') !== 2
        || ! str_contains($copy['body'], 'Example Venue')
        || ! str_contains($copy['body'], 'https://9yttrybe.com/unsubscribe/test')) {
        throw new RuntimeException('Outreach attribution changed the message or unsubscribe flow for '.$locale);
    }
}
echo 'Outreach campaign attribution passed for '.count($messages)." languages.\n";
