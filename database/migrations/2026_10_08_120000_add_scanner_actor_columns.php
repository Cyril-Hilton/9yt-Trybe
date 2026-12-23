<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up(): void {
        Schema::table('event_attendees', function (Blueprint $table) {
            $table->foreignId('checked_in_by_staff_id')->nullable()->constrained('organization_staff')->nullOnDelete();
            $table->foreignId('checked_in_by_company_id')->nullable()->constrained('companies')->nullOnDelete();
        });
        Schema::table('complementary_tickets', function (Blueprint $table) {
            $table->foreignId('scanned_by_staff_id')->nullable()->constrained('organization_staff')->nullOnDelete();
            $table->foreignId('scanned_by_company_id')->nullable()->constrained('companies')->nullOnDelete();
        });
    }
    public function down(): void {
        Schema::table('event_attendees', function (Blueprint $table) {
            $table->dropConstrainedForeignId('checked_in_by_staff_id');
            $table->dropConstrainedForeignId('checked_in_by_company_id');
        });
        Schema::table('complementary_tickets', function (Blueprint $table) {
            $table->dropConstrainedForeignId('scanned_by_staff_id');
            $table->dropConstrainedForeignId('scanned_by_company_id');
        });
    }
};
