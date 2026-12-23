<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
 public function up(): void {Schema::table('outreach_prospects',function(Blueprint $table){$table->string('locale',16)->nullable();$table->string('language_source',40)->nullable();});}
 public function down(): void {Schema::table('outreach_prospects',fn(Blueprint $table)=>$table->dropColumn(['locale','language_source']));}
};
