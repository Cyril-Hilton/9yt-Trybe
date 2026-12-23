<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up(): void {
        Schema::table('event_payouts', function (Blueprint $table) {
            $table->unsignedBigInteger('payment_account_id')->nullable()->change();
            $table->string('payout_method')->nullable()->change();
        });
    }
    public function down(): void {
        if (DB::table('event_payouts')->whereNull('payment_account_id')->orWhereNull('payout_method')->exists()) {
            throw new RuntimeException('Complete pending payout details before reverting this migration.');
        }
        Schema::table('event_payouts', function (Blueprint $table) {
            $table->unsignedBigInteger('payment_account_id')->nullable(false)->change();
            $table->string('payout_method')->nullable(false)->change();
        });
    }
};
