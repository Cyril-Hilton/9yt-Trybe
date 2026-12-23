<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('growth_daily_metrics', function (Blueprint $table) {
            $table->date('day')->primary();
            $table->json('metrics');
            $table->timestamps();
        });

        Schema::create('growth_visit_markers', function (Blueprint $table) {
            $table->date('day');
            $table->char('digest', 64);
            $table->timestamp('created_at');
            $table->primary(['day', 'digest']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('growth_visit_markers');
        Schema::dropIfExists('growth_daily_metrics');
    }
};
