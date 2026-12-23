<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

return new class extends Migration
{
    public function up(): void
    {
        $duplicate = DB::table('event_payouts')->whereNotNull('event_id')
            ->select('event_id')->groupBy('event_id')
            ->havingRaw('COUNT(*) > 1')->exists();
        if ($duplicate) {
            throw new RuntimeException('Existing duplicate event payouts need review before adding the unique event guard.');
        }
        Schema::table('event_payouts', function (Blueprint $table) {
            $table->unique('event_id', 'event_payouts_event_id_unique');
        });
    }

    public function down(): void
    {
        Schema::table('event_payouts', function (Blueprint $table) {
            $table->dropUnique('event_payouts_event_id_unique');
        });
    }
};
