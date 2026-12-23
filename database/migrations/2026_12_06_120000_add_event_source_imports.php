<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('event_sources', function (Blueprint $table) {
            $table->id();
            $table->string('key', 100)->unique();
            $table->string('name');
            $table->text('url');
            $table->string('format', 20)->default('json');
            $table->boolean('enabled')->default(false);
            $table->boolean('is_official')->default(false);
            $table->boolean('auto_publish')->default(false);
            $table->timestamp('verified_at')->nullable();
            $table->timestamp('last_fetched_at')->nullable();
            $table->timestamp('last_succeeded_at')->nullable();
            $table->text('last_error')->nullable();
            $table->timestamps();
        });

        Schema::create('event_source_records', function (Blueprint $table) {
            $table->id();
            $table->foreignId('event_source_id')->constrained()->cascadeOnDelete();
            $table->string('external_id', 191);
            $table->foreignId('event_id')->nullable()->constrained()->nullOnDelete();
            $table->text('source_url')->nullable();
            $table->string('fingerprint', 64)->nullable()->index();
            $table->string('payload_hash', 64)->nullable();
            $table->json('payload')->nullable();
            $table->string('review_status', 30)->default('needs_review')->index();
            $table->text('review_notes')->nullable();
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamp('imported_at')->nullable();
            $table->timestamps();
            $table->unique(['event_source_id', 'external_id'], 'event_source_external_unique');
        });

        Schema::table('events', function (Blueprint $table) {
            $table->foreignId('event_source_record_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('recurrence_parent_id')->nullable()->constrained('events')->nullOnDelete();
            $table->string('source_import_key', 64)->nullable()->unique();
            $table->string('country_code', 2)->nullable()->index();
            $table->string('city')->nullable();
            $table->boolean('time_to_be_confirmed')->default(false);
            $table->boolean('end_time_to_be_confirmed')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('events', function (Blueprint $table) {
            $table->dropConstrainedForeignId('event_source_record_id');
            $table->dropConstrainedForeignId('recurrence_parent_id');
            $table->dropUnique(['source_import_key']);
            $table->dropIndex(['country_code']);
            $table->dropColumn(['source_import_key', 'country_code', 'city', 'time_to_be_confirmed', 'end_time_to_be_confirmed']);
        });
        Schema::dropIfExists('event_source_records');
        Schema::dropIfExists('event_sources');
    }
};
