<?php

use App\Services\Growth\BufferSocialPublisher;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;

$root = getenv('TRYBE_APP_ROOT') ?: dirname(__DIR__, 2);
require $root.'/vendor/autoload.php';
foreach (['APP_ENV' => 'testing', 'DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => ':memory:',
    'CACHE_STORE' => 'array', 'LOG_CHANNEL' => 'null'] as $key => $value) {
    putenv($key.'='.$value);
}
$app = require $root.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:',
    'cache.default' => 'array', 'app.url' => 'https://9yttrybe.com',
    'buffer_social.enabled' => false, 'buffer_social.api_key' => 'fixture-key',
    'buffer_social.organization_id' => 'org-test',
    'buffer_social.instagram_channel_id' => 'ig-test',
    'buffer_social.tiktok_channel_id' => 'tt-test',
    'buffer_social.twitter_channel_id' => 'x-test',
    'buffer_social.tiktok_photo_enabled' => false]);
DB::purge('sqlite');
DB::setDefaultConnection('sqlite');
Carbon::setTestNow('2026-12-21 12:00:00 UTC');
Schema::create('operations_runs', function (Blueprint $t) {
    $t->id(); $t->string('job'); $t->string('period'); $t->string('status');
    $t->json('result')->nullable(); $t->timestamp('started_at');
    $t->timestamp('finished_at')->nullable(); $t->timestamps();
    $t->unique(['job', 'period']);
});
Schema::create('event_sources', function (Blueprint $t) {
    $t->id(); $t->boolean('enabled'); $t->boolean('is_official');
    $t->boolean('auto_publish'); $t->timestamp('verified_at')->nullable();
});
Schema::create('event_source_records', function (Blueprint $t) {
    $t->id(); $t->unsignedBigInteger('event_source_id');
});
Schema::create('events', function (Blueprint $t) {
    $t->id(); $t->string('title'); $t->string('slug'); $t->string('status');
    $t->timestamp('start_date'); $t->timestamp('end_date');
    $t->timestamp('approved_at')->nullable();
    $t->string('banner_image')->nullable(); $t->boolean('is_external')->default(false);
    $t->unsignedBigInteger('event_source_record_id')->nullable();
    $t->string('venue_name')->nullable(); $t->string('city')->nullable();
    $t->softDeletes(); $t->timestamps();
});
DB::table('events')->insert([
    'title' => 'Verified December Night', 'slug' => 'verified-december-night',
    'status' => 'approved', 'start_date' => '2026-12-25 20:00:00',
    'approved_at' => '2026-12-20 12:00:00',
    'end_date' => '2026-12-26 02:00:00', 'banner_image' => 'events/verified-flyer.jpg',
    'is_external' => false, 'venue_name' => 'GHUD Park', 'city' => 'Accra',
]);
$publisher = app(BufferSocialPublisher::class);
Http::preventStrayRequests();
$dry = $publisher->run(true);
if ($dry['status'] !== 'dry_run' || $dry['event_id'] !== 1 || ! $dry['artwork_ready']) {
    throw new RuntimeException('Dry run must identify an approved upcoming event with owned artwork.');
}
if ($publisher->run()['status'] !== 'inactive' || DB::table('operations_runs')->count() !== 0) {
    throw new RuntimeException('Disconnected social publishing must not write or send.');
}

config(['buffer_social.enabled' => true]);
$mutations = 0;
$captions = [];
Http::fake(function ($request) use (&$mutations, &$captions) {
    if ($request->url() === 'https://uploads.buffer.com/uploads/url') {
        return Http::response(['id' => 'asset-test', 'status' => 'ready']);
    }
    if (str_contains((string) $request['query'], 'channels(')) {
        return Http::response(['data' => ['channels' => [
            ['id' => 'ig-test', 'name' => '9yt.trybe', 'service' => 'instagram',
                'isQueuePaused' => false, 'isDisconnected' => false, 'isLocked' => false],
            ['id' => 'tt-test', 'name' => '9yt.trybe', 'service' => 'tiktok',
                'isQueuePaused' => false, 'isDisconnected' => false, 'isLocked' => false],
            ['id' => 'x-test', 'name' => '9yttrybe', 'service' => 'twitter',
                'isQueuePaused' => false, 'isDisconnected' => false, 'isLocked' => false],
        ]]]);
    }
    if (str_contains((string) $request['query'], 'createPost(')) {
        $input = $request['variables']['input'] ?? [];
        $captions[$input['channelId'] ?? ''] = (string) ($input['text'] ?? '');
        if (($input['mode'] ?? '') !== 'customScheduled'
            || empty($input['dueAt'])) {
            throw new RuntimeException('Event promotion needs an explicit near-term publishing slot.');
        }
        if (($input['channelId'] ?? '') === 'ig-test'
            && ($input['metadata']['instagram']['type'] ?? '') !== 'post') {
            throw new RuntimeException('Instagram requires an explicit feed-post type.');
        }
        $mutations++;
        return Http::response(['data' => ['createPost' => ['post' =>
            ['id' => 'post-'.$mutations, 'dueAt' => '2026-12-22T09:00:00Z']]]]);
    }
    throw new RuntimeException('Unexpected Buffer request');
});
$queued = $publisher->run();
if ($queued['status'] !== 'queued' || $mutations !== 2
    || DB::table('operations_runs')->where('status', 'completed')->count() !== 2) {
    throw new RuntimeException('One verified event should queue on Instagram and X while TikTok photos are disabled.');
}
if (! str_contains($captions['ig-test'] ?? '', 'Save this for your plans')
    || str_contains($captions['ig-test'], '?utm_source=')
    || ! str_contains($captions['x-test'] ?? '', 'utm_source=x')
    || mb_strlen($captions['x-test']) > 280
    || $captions['ig-test'] === $captions['x-test']) {
    throw new RuntimeException('Instagram and X need distinct usable captions.');
}
$periods = DB::table('operations_runs')->where('job', 'buffer-social')->pluck('period')->all();
if (in_array('2026-12-21:tiktok', $periods, true)) {
    throw new RuntimeException('TikTok photo incident must prevent queuing TikTok image posts.');
}
$publisher->run();
if ($mutations !== 2) {
    throw new RuntimeException('Repeated runs must not create duplicate posts.');
}
DB::table('operations_runs')->delete();
config(['buffer_social.tiktok_photo_enabled' => true]);
if ($publisher->run()['status'] !== 'queued' || $mutations !== 5
    || ! str_contains($captions['tt-test'] ?? '', 'Your next plan?')
    || str_contains($captions['tt-test'], '?utm_source=')) {
    throw new RuntimeException('TikTok needs its own concise photo caption when enabled.');
}
echo "Buffer social publishing smoke passed.\n";
