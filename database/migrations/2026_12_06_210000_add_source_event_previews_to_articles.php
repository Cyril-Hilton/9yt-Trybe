<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('news_articles', function (Blueprint $table) {
            $table->foreignId('source_event_id')->nullable()->unique()->constrained('events')->nullOnDelete();
            $table->string('source_facts_hash', 64)->nullable();
            $table->string('source_render_hash', 64)->nullable();
            $table->json('source_event_facts')->nullable();
            $table->string('event_preview_status', 32)->nullable()->index();
            $table->string('country_code', 2)->nullable();
            $table->string('city', 191)->nullable();
            $table->text('image_path')->nullable()->change();
        });
        Schema::create('event_preview_publications', function (Blueprint $table) {
            $table->id();
            $table->foreignId('event_id')->unique()->constrained('events')->cascadeOnDelete();
            $table->foreignId('article_id')->nullable()->unique()->constrained('news_articles')->nullOnDelete();
            $table->timestamp('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('event_preview_publications');
        Schema::table('news_articles', function (Blueprint $table) {
            $table->dropForeign(['source_event_id']);
            $table->dropUnique(['source_event_id']);
            $table->dropIndex(['event_preview_status']);
            $table->dropColumn(['source_event_id', 'source_facts_hash', 'source_render_hash', 'source_event_facts', 'event_preview_status', 'country_code', 'city']);
        });
        // Keep TEXT artwork: rollback must never truncate verified long CDN URLs.
    }
};
