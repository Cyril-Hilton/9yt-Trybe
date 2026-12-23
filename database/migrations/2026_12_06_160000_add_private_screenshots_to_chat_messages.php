<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('chat_messages', function (Blueprint $table) {
            $table->string('screenshot_path', 191)->nullable();
            $table->string('diagnostic_status', 30)->nullable()->index();
            $table->text('diagnostic_summary')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('chat_messages', function (Blueprint $table) {
            $table->dropIndex(['diagnostic_status']);
            $table->dropColumn(['screenshot_path', 'diagnostic_status', 'diagnostic_summary']);
        });
    }
};
