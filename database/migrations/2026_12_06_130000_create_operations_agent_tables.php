<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
 public function up(): void {
  Schema::create('operations_incidents',function(Blueprint $t){$t->id();$t->string('fingerprint',64)->unique();$t->string('category',80);$t->string('summary',500);$t->string('status',30)->default('open');$t->json('context')->nullable();$t->unsignedInteger('occurrences')->default(1);$t->timestamp('first_seen_at');$t->timestamp('last_seen_at');$t->timestamp('resolved_at')->nullable();$t->timestamp('last_notified_at')->nullable();$t->timestamps();});
  Schema::create('operations_runs',function(Blueprint $t){$t->id();$t->string('job',100)->index();$t->string('period',80);$t->string('status',30);$t->json('result')->nullable();$t->timestamp('started_at');$t->timestamp('finished_at')->nullable();$t->timestamps();$t->unique(['job','period']);});
 }
 public function down(): void {Schema::dropIfExists('operations_runs');Schema::dropIfExists('operations_incidents');}
};
