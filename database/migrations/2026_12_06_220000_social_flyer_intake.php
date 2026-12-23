<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('social_flyer_intakes', function (Blueprint $table) {
            $table->id();
            $table->string('source_key', 100);
            $table->string('post_hash', 64)->unique();
            $table->text('post_url');
            $table->text('image_url')->nullable();
            $table->timestamp('post_published_at')->nullable();
            $table->string('image_sha256', 64)->nullable();
            $table->string('optimized_sha256', 64)->nullable();
            $table->string('artifact_path')->nullable();
            $table->json('extraction')->nullable();
            $table->string('status', 30)->default('pending')->index();
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->timestamp('next_attempt_at')->nullable()->index();
            $table->string('review_code', 100)->nullable();
            $table->timestamps();
        });
        Schema::create('social_flyer_vision_attempts', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('intake_id');
            $table->timestamp('attempted_at')->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('social_flyer_vision_attempts');
        Schema::dropIfExists('social_flyer_intakes');
    }
};
