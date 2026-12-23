<?php

namespace Tests\Feature;

use App\Models\Article;
use App\Models\Event;
use App\Services\Blog\AiBlogService;
use App\Support\MediaUrl;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\URL;
use Mockery;
use Tests\TestCase;

class SeoAutomationTest extends TestCase
{
    use RefreshDatabase;

    public function test_approved_events_receive_immediate_seo_metadata_and_are_queued_for_indexing(): void
    {
        $event = Event::factory()->create([
            'title' => 'Accra Future Music Festival',
            'summary' => null,
            'overview' => null,
            'region' => 'Greater Accra',
            'venue_name' => 'Independence Square',
            'start_date' => now()->addDays(5),
            'end_date' => now()->addDays(5)->addHours(4),
            'status' => 'approved',
            'meta_title' => null,
            'meta_description' => null,
            'ai_tags' => null,
            'ai_faqs' => null,
        ])->fresh();

        $this->assertNotEmpty($event->meta_title);
        $this->assertNotEmpty($event->meta_description);
        $this->assertContains('Greater Accra', $event->ai_tags);
        $this->assertNotEmpty($event->ai_faqs);
        $this->assertContains($event->public_url, Cache::get('seo:indexnow:pending_urls', []));
    }

    public function test_new_events_can_create_a_factual_roundup_without_an_ai_provider(): void
    {
        config(['app.url' => 'https://9yttrybe.com']);
        URL::forceRootUrl('https://9yttrybe.com');
        URL::forceScheme('https');
        foreach (['Accra Design Weekend', 'Accra Jazz Night', 'Accra Dance Showcase'] as $offset => $title) {
            Event::factory()->create([
                'title' => $title,
                'summary' => "{$title} is an announced Accra programme at the National Theatre, with live performances and venue information on the official event page.",
                'region' => 'Greater Accra',
                'venue_name' => 'National Theatre',
                'start_date' => now()->addDays(120 + $offset),
                'end_date' => now()->addDays(120 + $offset)->addHours(5),
                'approved_at' => now(),
                'status' => 'approved',
            ]);
        }

        $blog = Mockery::mock(AiBlogService::class);
        $blog->shouldNotReceive('generateWhatsOn');
        $this->app->instance(AiBlogService::class, $blog);

        $this->artisan('ai:generate-blog-posts', [
            '--count' => 1,
            '--type' => 'whats-on',
            '--auto-publish' => true,
            '--only-if-new-events' => true,
        ])->assertSuccessful();

        $article = Article::where('category', 'whats-on')->firstOrFail();
        $this->assertTrue($article->is_published);
        $this->assertStringContainsString('Accra Design Weekend', $article->content);
        $this->assertStringContainsString('Accra Jazz Night', $article->content);
        $this->assertStringContainsString('Accra Dance Showcase', $article->content);
        preg_match_all('~https://(?:www\.)?9yttrybe\.com/events/([A-Za-z0-9-]+)~i', $article->content, $links);
        $this->assertTrue(app(\App\Services\SEO\BlogIndexability::class)->indexable($article), sprintf(
            'Roundup indexing guard: %d words, %d event links, %d upcoming linked events.',
            str_word_count(strip_tags(preg_replace('~https?://\S+~', '', $article->content))),
            count(array_unique($links[1] ?? [])),
            Event::approved()->whereIn('slug', array_unique($links[1] ?? []))->where('start_date', '>=', now())->count(),
        ));
    }

    public function test_single_event_does_not_create_a_thin_regional_roundup(): void
    {
        Event::factory()->create(['region' => 'Greater Accra', 'start_date' => now()->addDays(5),
            'end_date' => now()->addDays(5)->addHours(4), 'approved_at' => now(), 'status' => 'approved']);

        $this->artisan('ai:generate-blog-posts', ['--count' => 1, '--type' => 'whats-on',
            '--auto-publish' => true, '--only-if-new-events' => true])->assertSuccessful();

        $this->assertSame(0, Article::where('category', 'whats-on')->count());
    }

    public function test_public_media_paths_are_not_forced_under_storage(): void
    {
        $this->assertSame(
            asset('ui/logo/9yt-trybe-logo-light.png'),
            MediaUrl::fromPath('ui/logo/9yt-trybe-logo-light.png')
        );
        $this->assertSame(
            asset('storage/events/example.jpg'),
            MediaUrl::fromPath('events/example.jpg')
        );
    }
}
