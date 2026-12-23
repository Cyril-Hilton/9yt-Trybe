<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('events', function (Blueprint $table) {
            $table->string('admission_type', 8)->nullable()->index();
            $table->string('admission_evidence_url', 500)->nullable();
            $table->timestamp('admission_verified_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('events', function (Blueprint $table) {
            $table->dropIndex(['admission_type']);
            $table->dropColumn(['admission_type', 'admission_evidence_url', 'admission_verified_at']);
        });
    }
};
