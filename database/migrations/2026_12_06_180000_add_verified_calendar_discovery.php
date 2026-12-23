<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('event_sources', function (Blueprint $table) {
            $table->string('discovery_status', 30)->nullable()->index();
            $table->json('discovery_definition')->nullable();
            $table->json('verification_evidence')->nullable();
            $table->string('discovery_signature', 64)->nullable();
        });
        Schema::create('venue_calendar_candidates', function (Blueprint $table) {
            $table->id();
            $table->string('host', 253)->unique();
            $table->string('provider_item', 32)->index();
            $table->text('official_url');
            $table->string('country_code', 2)->nullable()->index();
            $table->string('status', 30)->default('probing')->index();
            $table->timestamp('attempted_at')->index();
            $table->json('provider_evidence');
            $table->json('verification_evidence')->nullable();
            $table->text('review_reason')->nullable();
            $table->foreignId('event_source_id')->nullable()->constrained()->nullOnDelete();
            $table->unsignedInteger('events_imported')->default(0);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('venue_calendar_candidates');
        Schema::table('event_sources', function (Blueprint $table) {
            $table->dropIndex(['discovery_status']);
            $table->dropColumn(['discovery_status', 'discovery_definition', 'verification_evidence', 'discovery_signature']);
        });
    }
};
