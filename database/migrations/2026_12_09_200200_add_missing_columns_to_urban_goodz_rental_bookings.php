<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * RentalAIController@returnInspection updates actual_end_date, end_mileage,
 * fuel_level, additional_charges, and charges_breakdown on
 * urban_goodz_rental_bookings, none of which any migration ever defined --
 * any real return-inspection call crashed (or would have, once the
 * preceding $this->packageScanAI null-dereference was fixed).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('urban_goodz_rental_bookings', function (Blueprint $table) {
            if (!Schema::hasColumn('urban_goodz_rental_bookings', 'actual_end_date')) {
                $table->timestamp('actual_end_date')->nullable()->after('end_at');
            }
            if (!Schema::hasColumn('urban_goodz_rental_bookings', 'end_mileage')) {
                $table->unsignedInteger('end_mileage')->nullable()->after('actual_end_date');
            }
            if (!Schema::hasColumn('urban_goodz_rental_bookings', 'fuel_level')) {
                $table->string('fuel_level')->nullable()->after('end_mileage');
            }
            if (!Schema::hasColumn('urban_goodz_rental_bookings', 'additional_charges')) {
                $table->decimal('additional_charges', 12, 2)->nullable()->after('fuel_level');
            }
            if (!Schema::hasColumn('urban_goodz_rental_bookings', 'charges_breakdown')) {
                $table->json('charges_breakdown')->nullable()->after('additional_charges');
            }
        });
    }

    public function down(): void
    {
        Schema::table('urban_goodz_rental_bookings', function (Blueprint $table) {
            foreach (['actual_end_date', 'end_mileage', 'fuel_level', 'additional_charges', 'charges_breakdown'] as $col) {
                if (Schema::hasColumn('urban_goodz_rental_bookings', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
};
