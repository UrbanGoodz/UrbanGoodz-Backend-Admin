<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Restores columns that 2026_07_06_180000_create_urban_goodz_backend_modules_tables.php
 * already defines for urban_goodz_service_requests, but which were never actually present
 * on the live table — that migration is recorded as "Ran" on both staging and production,
 * so its current file content was evidently edited after it had already executed, and
 * Laravel skips migrations already marked ran. Without these columns,
 * ServiceBookingCustomerController@store 500s on every booking creation attempt
 * (SQLSTATE[42S22]: Column not found: 1054 Unknown column 'customer_name').
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('urban_goodz_service_requests', function (Blueprint $table) {
            if (!Schema::hasColumn('urban_goodz_service_requests', 'customer_name')) {
                $table->string('customer_name')->nullable()->after('user_id');
            }
            if (!Schema::hasColumn('urban_goodz_service_requests', 'customer_email')) {
                $table->string('customer_email')->nullable()->after('customer_name');
            }
            if (!Schema::hasColumn('urban_goodz_service_requests', 'customer_phone')) {
                $table->string('customer_phone')->nullable()->after('customer_email');
            }
            if (!Schema::hasColumn('urban_goodz_service_requests', 'service_type')) {
                $table->string('service_type')->nullable()->after('customer_phone');
            }
            if (!Schema::hasColumn('urban_goodz_service_requests', 'description')) {
                $table->text('description')->nullable()->after('service_type');
            }
            if (!Schema::hasColumn('urban_goodz_service_requests', 'assigned_vendor_id')) {
                $table->foreignId('assigned_vendor_id')->nullable()->after('description')->constrained('vendors')->nullOnDelete();
            }
        });
    }

    public function down(): void
    {
        Schema::table('urban_goodz_service_requests', function (Blueprint $table) {
            if (Schema::hasColumn('urban_goodz_service_requests', 'assigned_vendor_id')) {
                $table->dropConstrainedForeignId('assigned_vendor_id');
            }
            foreach (['customer_name', 'customer_email', 'customer_phone', 'service_type', 'description'] as $col) {
                if (Schema::hasColumn('urban_goodz_service_requests', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
};
