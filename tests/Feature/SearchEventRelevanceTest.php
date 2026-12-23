<?php

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class SearchEventRelevanceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Schema::create('companies', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->text('description')->nullable();
        });
        Schema::create('categories', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('slug');
            $table->text('description')->nullable();
        });
        Schema::create('events', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id')->nullable();
            $table->string('title');
            $table->string('slug');
            $table->string('status');
            $table->text('summary')->nullable();
            $table->string('venue_name')->nullable();
            $table->timestamp('start_date');
            $table->string('banner_image')->nullable();
            $table->softDeletes();
            $table->timestamps();
        });
        Schema::create('event_category', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('event_id');
            $table->unsignedBigInteger('category_id');
            $table->timestamps();
        });
    }

    public function test_two_word_artist_search_excludes_one_word_noise_and_prefers_upcoming(): void
    {
        $this->event('Young Jonn Live', 'young-jonn-live', now()->addDays(2));
        $this->event('Young Jonn Rewind', 'young-jonn-rewind', now()->subYear());
        $this->event('Young Voices', 'young-voices', now()->addDay());
        $this->event('Jonn Classics', 'jonn-classics', now()->addDay());

        $response = $this->withHeader('X-Requested-With', 'XMLHttpRequest')
            ->get('/search?type=events&q=Young%20Jonn');
        $response->assertOk()->assertJsonCount(2, 'events')
            ->assertJsonPath('events.0.slug', 'young-jonn-live')
            ->assertJsonPath('events.1.slug', 'young-jonn-rewind');
    }

    public function test_artist_and_venue_words_can_match_across_fields(): void
    {
        $this->event('Afrobeats Weekend', 'afrobeats-enzo', now()->addDay(), 'Enzo');
        $this->event('Afrobeats Weekend', 'afrobeats-elsewhere', now()->addDay(), 'Other Club');

        $response = $this->withHeader('X-Requested-With', 'XMLHttpRequest')
            ->get('/search?type=events&q=Afrobeats%20Enzo');
        $response->assertOk()->assertJsonCount(1, 'events')
            ->assertJsonPath('events.0.slug', 'afrobeats-enzo');
    }

    private function event(string $title, string $slug, $start, ?string $venue = null): void
    {
        DB::table('events')->insert([
            'title' => $title, 'slug' => $slug, 'status' => 'approved',
            'start_date' => $start, 'venue_name' => $venue,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }
}
