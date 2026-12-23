<?php

// Isolated smoke coverage: memory SQLite, fake HTTP, and a temporary public storage disk.
use App\Models\Event;
use App\Models\EventSource;
use App\Models\EventSourceRecord;
use App\Services\EventSources\DiscoveredSourceTrust;
use App\Services\EventSources\PublicHostResolver;
use App\Services\EventSources\SourceArtworkCache;
use App\Services\EventSources\SourceUrlPolicy;
use Carbon\CarbonImmutable;
use GuzzleHttp\Psr7\Response;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\ParallelTesting;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
set_exception_handler(static function (Throwable $exception): void {
    fwrite(STDERR, 'FAIL '.get_class($exception).': '.$exception->getMessage()."\n");
    exit(1);
});
config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:', 'cache.default' => 'array', 'queue.default' => 'sync']);
DB::purge('sqlite');
DB::setDefaultConnection('sqlite');
CarbonImmutable::setTestNow('2026-12-06 12:00:00 UTC');
Carbon::setTestNow('2026-12-06 12:00:00 UTC');
Schema::create('event_sources', function (Blueprint $table): void {
    $table->id();
    $table->string('key');
    $table->boolean('enabled');
    $table->boolean('is_official');
    $table->boolean('auto_publish');
    $table->timestamp('verified_at')->nullable();
    $table->string('discovery_status')->nullable();
    $table->text('discovery_definition')->nullable();
    $table->text('verification_evidence')->nullable();
    $table->string('discovery_signature', 64)->nullable();
    $table->timestamps();
});
Schema::create('event_source_records', function (Blueprint $table): void {
    $table->id();
    $table->unsignedBigInteger('event_source_id');
    $table->text('payload');
    $table->timestamps();
});
Schema::create('events', function (Blueprint $table): void {
    $table->id();
    $table->string('title');
    $table->string('slug');
    $table->string('status');
    $table->boolean('is_external');
    $table->string('banner_image')->nullable();
    $table->unsignedBigInteger('event_source_record_id')->nullable();
    $table->dateTime('start_date');
    $table->dateTime('end_date');
    $table->softDeletes();
    $table->timestamps();
});
ParallelTesting::resolveTokenUsing(static fn () => 'source-artwork-'.getmypid());
Storage::fake('public');
$passed = 0;
$assert = static function (bool $condition, string $message) use (&$passed): void {
    if (! $condition) {
        throw new RuntimeException($message);
    }
    $passed++;
};
$definition = ['url' => 'https://official.example.com/', 'format' => 'json', 'allowed_hosts' => ['official.example.com'], 'enabled' => true, 'official' => true, 'artwork_hosts' => ['flyers.example.com']];
config(['event_sources.sources.artwork' => $definition]);
$source = EventSource::create(['key' => 'artwork', 'enabled' => true, 'is_official' => true, 'auto_publish' => true, 'verified_at' => now()->subDay()]);
$make = static function (string $url) use ($source): Event {
    $record = EventSourceRecord::create(['event_source_id' => $source->id, 'payload' => ['artwork_url' => $url]]);

    return Event::createQuietly(['title' => 'Official fixture', 'slug' => 'fixture-'.bin2hex(random_bytes(5)), 'status' => 'approved', 'is_external' => true, 'banner_image' => $url, 'event_source_record_id' => $record->id, 'start_date' => now()->addDay(), 'end_date' => now()->addDays(2)]);
};
$resolver = new class extends PublicHostResolver
{
    public function resolve(string $host): array
    {
        return ['1.1.1.1'];
    }
};
$service = new SourceArtworkCache(new SourceUrlPolicy, $resolver);
$image = imagecreatetruecolor(2200, 1100);
imagefill($image, 0, 0, imagecolorallocate($image, 30, 140, 230));
imagestring($image, 5, 50, 50, 'OFFICIAL EVENT ARTWORK', imagecolorallocate($image, 250, 250, 250));
ob_start();
imagepng($image);
$png = ob_get_clean();
imagedestroy($image);
$fake = static function ($body, int $status = 200, array $headers = ['Content-Type' => 'image/png']) {
    Http::swap(new Factory);
    Http::preventStrayRequests();
    Http::fake(['*' => Http::response($body, $status, $headers)]);
};
$event = $make('https://flyers.example.com/show.png');
$options = null;
Http::swap(new Factory);
Http::preventStrayRequests();
Http::fake(function ($request, $requestOptions) use ($png, &$options) {
    $options = $requestOptions;

    return Http::response($png, 200, ['Content-Type' => 'image/png']);
});
$result = $service->refresh($event);
$assert($result['status'] === 'cached', 'An eligible official flyer was not cached.');
$assert(Storage::disk('public')->exists(SourceArtworkCache::relativePath($event->banner_image)), 'The optimized flyer is missing from local public storage.');
$info = getimagesizefromstring(Storage::disk('public')->get($result['path']));
$assert($info[0] === 1600 && $info[1] === 800 && $info[2] === IMAGETYPE_WEBP, 'Optimization changed aspect ratio, dimensions or output format.');
$assert($event->fresh()->banner_image === 'https://flyers.example.com/show.png', 'Optimization overwrote the source URL or editorial ownership.');
$assert(($options['allow_redirects'] ?? null) === false && ($options['proxy'] ?? null) === '' && ($options['verify'] ?? null) === true, 'Remote image fetching follows redirects or proxies or disables TLS verification.');
$assert(($options['curl'][CURLOPT_RESOLVE][0] ?? null) === 'flyers.example.com:443:1.1.1.1', 'Artwork HTTPS fetching did not pin the verified public address.');
$assert(($options['decode_content'] ?? null) === false, 'Compressed response bodies can bypass the download bound.');
foreach ([['progress', [SourceArtworkCache::MAX_BYTES + 1, 0]], ['progress', [0, SourceArtworkCache::MAX_BYTES + 1]]] as [$callback, $args]) {
    try {
        $options[$callback](...$args);
        $rejected = false;
    } catch (RuntimeException $exception) {
        $rejected = true;
    }
    $assert($rejected, 'The streaming download callback accepted an oversized body.');
}
try {
    $options['on_headers'](new Response(200, ['Content-Length' => SourceArtworkCache::MAX_BYTES + 1]));
    $rejected = false;
} catch (RuntimeException $exception) {
    $rejected = true;
}
$assert($rejected, 'The image download accepted an oversized Content-Length header.');
$assert(! $service->isDue($event->banner_image), 'A successful flyer is downloaded again before its daily recheck.');
$result = $service->refresh($event);
$assert($result['status'] === 'fresh', 'Fresh artwork is not reused.');
Http::assertSentCount(1);
$assert($service->cachedPath($event->banner_image) === SourceArtworkCache::relativePath($event->banner_image), 'A rendered cached path was not found.');
$firstUrl = $service->cachedUrl($event->banner_image);
$assert(is_string($firstUrl) && preg_match('/[?&]v=[a-f0-9]{24}$/D', $firstUrl) === 1, 'Cached image URL has a safe local version token.');
$app->instance(SourceArtworkCache::class, $service);
DB::enableQueryLog();
DB::flushQueryLog();
$assert($event->banner_url === $firstUrl && DB::getQueryLog() === [], 'An imported event renders its versioned cache without database queries.');
DB::disableQueryLog();
$editorial = new Event(['banner_image' => 'events/editorial-upload.jpg', 'is_external' => false]);
$assert($editorial->banner_url === asset('storage/events/editorial-upload.jpg'), 'Editorial artwork keeps its original media URL.');
$assert($service->cachedUrl('https://flyers.example.com/not-cached.png') === null, 'Missing local artwork has no invented cache URL.');
$firstBytes = Storage::disk('public')->get(SourceArtworkCache::relativePath($event->banner_image));
$stateKey = 'event-source-artwork:'.hash('sha256', $event->banner_image);
Cache::forget($stateKey);
$fake($png);
$identical = $service->refresh($event);
$assert($identical['status'] === 'fresh' && $identical['unchanged'] && $service->cachedUrl($event->banner_image) === $firstUrl, 'Identical refreshed pixels keep the same public URL without cache churn.');
$assert(Storage::disk('public')->get(SourceArtworkCache::relativePath($event->banner_image)) === $firstBytes, 'Identical refresh preserves exact local bytes.');
$changedImage = imagecreatetruecolor(2200, 1100);
imagefill($changedImage, 0, 0, imagecolorallocate($changedImage, 230, 30, 90));
ob_start();
imagepng($changedImage);
$changedPng = ob_get_clean();
imagedestroy($changedImage);
Cache::forget($stateKey);
$fake($changedPng);
$changed = $service->refresh($event);
$changedUrl = $service->cachedUrl($event->banner_image);
$assert($changed['status'] === 'cached' && ! $changed['unchanged'] && $changedUrl !== $firstUrl, 'Changed pixels at the same remote URL invalidate the public URL even in the same second.');
$assert($event->banner_url === $changedUrl && $event->fresh()->banner_image === 'https://flyers.example.com/show.png', 'New poster is rendered without changing source ownership or its remote URL.');
Cache::forget($stateKey);
$fake($changedPng);
$assert($service->refresh($event)['status'] === 'fresh' && $service->cachedUrl($event->banner_image) === $changedUrl, 'A second identical monthly poster refresh is stable.');
Storage::disk('public')->delete(SourceArtworkCache::relativePath($event->banner_image));
$assert($service->isDue($event->banner_image), 'A missing local asset remains suppressed by a stale success marker.');
$fake($png);
$assert($service->refresh($event)['status'] === 'cached', 'Missing cached artwork could not recover.');
$old = Storage::disk('public')->get(SourceArtworkCache::relativePath($event->banner_image));
$oldUrl = $service->cachedUrl($event->banner_image);
Carbon::setTestNow('2026-12-07 13:00:00 UTC');
$fake('unavailable', 503, ['Content-Type' => 'text/plain']);
$result = $service->refresh($event);
$assert($result['status'] === 'failed' && $result['retained'] === true, 'An upstream failure discarded previously verified artwork.');
$assert(Storage::disk('public')->get(SourceArtworkCache::relativePath($event->banner_image)) === $old, 'Failed refresh replaced the good local asset.');
$assert($service->cachedUrl($event->banner_image) === $oldUrl && $event->banner_url === $oldUrl, 'Upstream failure retains the last-good versioned public URL.');
$assert(! $service->isDue($event->banner_image), 'Upstream failures do not back off.');
$assert(! str_contains(json_encode($result), 'unavailable'), 'Provider response text leaked into operational output.');

foreach ([
    ['https://flyers.example.com/redirect.png', '', 302, ['Content-Type' => 'image/png', 'Location' => 'http://127.0.0.1/private']],
    ['https://flyers.example.com/svg.png', '<svg xmlns="http://www.w3.org/2000/svg"/>', 200, ['Content-Type' => 'image/svg+xml']],
    ['https://flyers.example.com/disguised.png', '<svg/>', 200, ['Content-Type' => 'image/png']],
    ['https://flyers.example.com/corrupt.png', 'not an image', 200, ['Content-Type' => 'image/png']],
    ['https://flyers.example.com/oversize.png', str_repeat('x', SourceArtworkCache::MAX_BYTES + 1), 200, ['Content-Type' => 'image/png']],
] as [$url, $body, $status, $headers]) {
    $fake($body, $status, $headers);
    $fixture = $make($url);
    $result = $service->refresh($fixture);
    $assert($result['status'] === 'failed' && $service->cachedPath($url) === null, 'Unsafe, redirected, corrupt or oversized image was published: '.$url);
}
$large = substr_replace($png, pack('NN', 10000, 4000), 16, 8);
$fake($large);
$bomb = $make('https://flyers.example.com/pixel-bomb.png');
$assert($service->refresh($bomb)['status'] === 'failed', 'An image above the pixel decoding limit was accepted.');
$fixture = $make('https://unapproved.example.org/private.png');
$fake($png);
$assert($service->refresh($fixture)['status'] === 'failed', 'Artwork escaped its source-specific exact host allowlist.');
Http::assertNothingSent();
$fixture = $make('https://flyers.example.com/editorial.png');
$fixture->banner_image = 'https://flyers.example.com/editorial-replacement.png';
$fake($png);
$assert($service->refresh($fixture)['status'] === 'failed', 'An editorial replacement image was treated as source-owned.');
Http::assertNothingSent();
$fixture = $make('https://flyers.example.com/draft.png');
$fixture->status = 'draft';
$fake($png);
$assert($service->refresh($fixture)['status'] === 'failed', 'Draft event artwork was processed.');
Http::assertNothingSent();
$private = new class extends PublicHostResolver
{
    public function resolve(string $host): array
    {
        throw new RuntimeException('Source hosts must resolve only to public addresses.');
    }
};
$fixture = $make('https://flyers.example.com/rebinding.png');
$fake($png);
$assert((new SourceArtworkCache(new SourceUrlPolicy, $private))->refresh($fixture)['status'] === 'failed', 'Private DNS results were accepted.');
Http::assertNothingSent();
$fake($png);
$fixture = $make('https://flyers.example.com/octets.png');
$fake($png, 200, ['Content-Type' => 'binary/octet-stream']);
$assert($service->refresh($fixture)['status'] === 'cached', 'A raster-validated official CDN octet-stream image was rejected.');

// A valid server-attested discovered calendar has the same artwork path as a static source.
// Unsigned edits and an administrator's pause must still deny the download.
config(['app.key' => 'isolated-artwork-discovery-signing-key']);
$dynamicDefinition = [...$definition, 'format' => 'jsonld', 'auto_publish' => true, 'verified_venue_identity' => ['name' => 'Official venue']];
$evidence = ['authority' => 'wikidata-venue-worker-v1', 'origin_host' => 'official.example.com'];
$dynamic = EventSource::create(['key' => 'discovered-artwork', 'enabled' => true, 'is_official' => true, 'auto_publish' => true, 'verified_at' => now()->subDay(),
    'discovery_status' => 'verified', 'discovery_definition' => json_encode($dynamicDefinition), 'verification_evidence' => json_encode($evidence),
    'discovery_signature' => app(DiscoveredSourceTrust::class)->signature($dynamicDefinition, $evidence)]);
$discoveredFixture = static function (string $url) use ($make, $dynamic): Event {
    $fixture = $make($url);
    $fixture->sourceRecord->update(['event_source_id' => $dynamic->id]);

    return $fixture->fresh();
};
$fixture = $discoveredFixture('https://flyers.example.com/discovered.png');
$fake($png);
$assert($service->refresh($fixture)['status'] === 'cached', 'A signed verified discovered source could not cache its official artwork.');
$assert($fixture->fresh()->banner_image === 'https://flyers.example.com/discovered.png', 'Discovered artwork caching rewrote the remote ownership URL.');
$dynamic->update(['discovery_definition' => json_encode([...$dynamicDefinition, 'artwork_hosts' => ['unapproved.example.org']])]);
$fixture = $discoveredFixture('https://unapproved.example.org/tampered.png');
$fake($png);
$assert($service->refresh($fixture)['status'] === 'failed', 'An unsigned discovered-source host edit granted artwork access.');
Http::assertNothingSent();
$dynamic->update(['discovery_definition' => json_encode($dynamicDefinition), 'enabled' => false]);
$fixture = $discoveredFixture('https://flyers.example.com/paused-discovered.png');
$fake($png);
$assert($service->refresh($fixture)['status'] === 'failed', 'Artwork caching ignored a human pause on a discovered calendar.');
Http::assertNothingSent();

// Verify a rotating bounded command progresses beyond its first batch and skips old/fresh events.
DB::table('events')->delete();
DB::table('event_source_records')->delete();
Cache::flush();
for ($i = 0; $i < 5; $i++) {
    $make('https://flyers.example.com/batch-'.$i.'.png');
}
$app->instance(SourceArtworkCache::class, $service);
$fake($png);
$assert(Artisan::call('events:cache-artwork', ['--limit' => 2, '--max-seconds' => 5]) === 0, 'The first bounded artwork batch failed.');
$first = json_decode(trim(Artisan::output()), true);
$cursorOne = Cache::get('events:cache-artwork:cursor');
$assert($first['cached'] === 2 && $first['scanned'] === 2, 'The command exceeded its configured attempt bound.');
Artisan::call('events:cache-artwork', ['--limit' => 2, '--max-seconds' => 5]);
$second = json_decode(trim(Artisan::output()), true);
$assert($second['cached'] === 2 && Cache::get('events:cache-artwork:cursor') > $cursorOne, 'Later event images starved behind the first batch.');
Artisan::call('events:cache-artwork', ['--limit' => 2, '--max-seconds' => 5]);
$assert(json_decode(trim(Artisan::output()), true)['cached'] === 1, 'The final image in the rotating batch was skipped.');
Artisan::call('events:cache-artwork', ['--limit' => 2, '--max-seconds' => 5]);
$assert(json_decode(trim(Artisan::output()), true)['fresh'] === 5, 'The cursor did not wrap to reuse all fresh artwork.');
$lock = Cache::lock('events:cache-artwork', 30);
$lock->get();
Artisan::call('events:cache-artwork');
$assert(str_contains(Artisan::output(), 'already running'), 'Concurrent artwork batch lock was ignored.');
$lock->release();
Storage::disk('public')->deleteDirectory('events/source-artwork');
echo "PASS {$passed} artwork safety, optimization, retention and rotation checks.\n";
