<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('events', function (Blueprint $table) {
            // Public source CDNs legitimately use long paths and signed query strings.
            // Application validation still limits source URLs to 2048 bytes and exact trusted hosts.
            $table->text('banner_image')->nullable()->change();
        });
    }

    public function down(): void
    {
        // Never truncate a newly imported flyer or an editorial upload during rollback.
        if (DB::table('events')->whereRaw('LENGTH(banner_image) > ?', [191])->exists()) {
            throw new \RuntimeException('Cannot narrow event artwork storage while artwork paths longer than 191 characters remain.');
        }
        Schema::table('events', function (Blueprint $table) {
            $table->string('banner_image', 191)->nullable()->change();
        });
    }
};
