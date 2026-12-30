<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('venue_calendar_candidates', function (Blueprint $table) {
            // One operator may publish separate, independently verified venue
            // calendars on different paths of the same official website.
            $table->dropUnique('venue_calendar_candidates_host_unique');
            $table->index('host', 'venue_calendar_candidates_host_index');
            $table->unique(['host', 'provider_item'], 'venue_calendar_candidates_host_provider_unique');
        });
    }

    public function down(): void
    {
        Schema::table('venue_calendar_candidates', function (Blueprint $table) {
            $table->dropUnique('venue_calendar_candidates_host_provider_unique');
            $table->dropIndex('venue_calendar_candidates_host_index');
            $table->unique('host', 'venue_calendar_candidates_host_unique');
        });
    }
};
