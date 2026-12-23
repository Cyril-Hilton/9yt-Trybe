<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('osm_venue_leads', function (Blueprint $table) {
            $table->id();
            $table->string('host', 253)->unique();
            $table->string('provider_item', 50)->index();
            $table->string('name', 190);
            $table->string('category', 50);
            $table->text('website');
            $table->char('country_code', 2)->index();
            $table->decimal('latitude', 10, 7);
            $table->decimal('longitude', 10, 7);
            $table->text('osm_url');
            $table->timestamp('osm_timestamp')->nullable();
            $table->string('extract_sha256', 64);
            $table->string('status', 40)->default('queued')->index();
            $table->timestamp('attempted_at')->nullable()->index();
            $table->timestamp('next_attempt_at')->nullable()->index();
            $table->json('provider_evidence');
            $table->json('verifier_evidence')->nullable();
            $table->text('review_reason')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('osm_venue_leads');
    }
};
