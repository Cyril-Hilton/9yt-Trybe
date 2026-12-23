<?php
namespace Tests\Feature;

use App\Models\Article;
use App\Services\News\NewsService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class LandingFeedsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // Exercise the real owned-news query in the same disposable database as cached feeds.
        Schema::create('companies', fn (Blueprint $table) => $table->id());
        Schema::create('admins', fn (Blueprint $table) => $table->id());
        foreach ([
            '2025_10_29_000001_create_events_table.php',
            '2026_01_14_120000_create_news_articles_table.php',
            '2026_02_01_000001_add_blog_fields_to_news_articles_table.php',
            '2026_12_06_210000_add_source_event_previews_to_articles.php',
        ] as $migration) {
            (require database_path('migrations/'.$migration))->up();
        }
        config(['services.maps.enabled' => true, 'services.maps.provider' => 'google', 'services.google.maps_api_key' => 'test-server-key']);
    }

    public function test_google_places_returns_real_provider_photos_and_does_not_expose_key(): void
    {
        Http::preventStrayRequests();
        Http::fake(['places.googleapis.com/v1/places:searchNearby' => Http::response(['places' => [[
            'id' => 'test-place', 'displayName' => ['text' => 'Test restaurant'],
            'formattedAddress' => 'Accra', 'location' => ['latitude' => 5.604, 'longitude' => -.187],
            'types' => ['restaurant'], 'businessStatus' => 'OPERATIONAL',
            'photos' => [['name' => 'places/test-place/photos/test-photo', 'authorAttributions' => [['displayName' => 'Photographer', 'uri' => 'https://maps.google.com/contrib/test']]]],
        ]]])]);
        $response = $this->getJson('/api/nearby-venues?lat=5.6037&lng=-0.187&category=all');
        $response->assertOk()->assertJsonPath('provider', 'google')->assertJsonPath('places.0.name', 'Test restaurant')
            ->assertJsonPath('places.0.photo_is_placeholder', false)->assertJsonPath('places.0.category', 'restaurant');
        $this->assertStringNotContainsString('test-server-key', $response->getContent());
        $this->assertStringContainsString('/api/venue-photo/new_', $response->json('places.0.photo_url'));
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        Http::assertSent(fn($request) => $request->method() === 'POST' && $request['languageCode'] === 'en' && in_array('night_club', $request['includedTypes']));
    }

    public function test_provider_outage_never_returns_static_sample_venues(): void
    {
        Http::fake(['*' => Http::response([], 503)]);
        $this->getJson('/api/nearby-venues?lat=5.6037&lng=-0.187&category=bar')
            ->assertOk()->assertJsonPath('places', [])->assertJsonPath('provider', 'unavailable');
    }

    public function test_cached_news_keeps_local_and_international_content_separate(): void
    {
        Cache::put('news:landing:entertainment', [
            ['title' => 'Ghana musician releases album', 'description' => 'Music', 'source' => 'MyJoyOnline', 'url' => 'https://www.myjoyonline.com/story', 'country_code' => 'gh'],
            ['title' => 'World film festival', 'description' => 'Film', 'source' => 'BBC', 'url' => 'https://www.bbc.com/story'],
        ]);
        Http::preventStrayRequests();
        $this->getJson('/api/news?view=landing&scope=local&location=Ghana')->assertOk()->assertJsonCount(1, 'articles')->assertJsonPath('articles.0.source', 'MyJoyOnline');
        $this->getJson('/api/news?view=landing&scope=international&location=Ghana')->assertOk()->assertJsonCount(1, 'articles')->assertJsonPath('articles.0.source', 'BBC');
        Http::assertNothingSent();
    }

    public function test_invalid_place_coordinates_are_rejected_before_provider_call(): void
    {
        Http::preventStrayRequests();
        $this->getJson('/api/nearby-venues?lat=100&lng=-0.187&category=all')->assertUnprocessable();
        Http::assertNothingSent();
    }

    public function test_owned_news_is_read_from_database_and_merged_with_cached_feed_without_network(): void
    {
        Http::preventStrayRequests();
        Article::create([
            'title' => 'Accra music concert preview', 'slug' => 'accra-music-preview', 'type' => 'news',
            'description' => 'Music event details in Accra.', 'content' => 'Verified event information.',
            'source_name' => '9YT !TRYBE event previews', 'source_url' => 'https://9yttrybe.com/events/accra-music',
            'is_published' => true, 'published_at' => now()->subMinute(), 'country_code' => 'GH', 'city' => 'Accra',
        ]);
        Cache::put('news:landing:entertainment', [
            ['title' => 'International film festival', 'description' => 'Film', 'source' => 'BBC', 'url' => 'https://www.bbc.com/film-story', 'country_code' => 'gb'],
        ]);

        $this->getJson('/api/news?view=landing&scope=local&location=Accra')
            ->assertOk()->assertJsonCount(1, 'articles')
            ->assertJsonPath('articles.0.title', 'Accra music concert preview')
            ->assertJsonPath('articles.0.city', 'Accra');
        $this->getJson('/api/news?view=landing&scope=international&location=Accra')
            ->assertOk()->assertJsonCount(1, 'articles')->assertJsonPath('articles.0.source', 'BBC');
        Http::assertNothingSent();
    }
}
