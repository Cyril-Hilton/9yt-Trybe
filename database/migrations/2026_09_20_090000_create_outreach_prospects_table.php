<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('outreach_prospects', function (Blueprint $table) {
            $table->id();
            $table->string('organisation');
            $table->string('email')->unique();
            $table->string('segment')->nullable();
            $table->string('source_url', 2048)->nullable();
            $table->string('status')->default('ready')->index();
            $table->timestamp('opted_out_at')->nullable()->index();
            $table->timestamp('first_contacted_at')->nullable()->index();
            $table->timestamp('last_contacted_at')->nullable()->index();
            $table->timestamp('next_follow_up_at')->nullable()->index();
            $table->text('last_error')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('outreach_prospects');
    }
};
