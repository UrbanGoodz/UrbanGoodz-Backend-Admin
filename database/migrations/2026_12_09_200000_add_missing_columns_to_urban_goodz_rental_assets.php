<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * RentalAIController (search/match) filters and reads passenger_capacity,
 * cargo_capacity_cuft, transmission, and fuel_type on urban_goodz_rental_assets,
 * but no migration ever defined them -- unlike the Services Booking schema-drift
 * case, this is not a "migration edited after it ran" situation, it's columns
 * the controller assumed would exist and never did. Adding them additively,
 * nullable, so existing rows and the existing fillable/cast list are
 * unaffected.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('urban_goodz_rental_assets', function (Blueprint $table) {
            if (!Schema::hasColumn('urban_goodz_rental_assets', 'passenger_capacity')) {
                $table->unsignedSmallInteger('passenger_capacity')->nullable()->after('year');
            }
            if (!Schema::hasColumn('urban_goodz_rental_assets', 'cargo_capacity_cuft')) {
                $table->unsignedSmallInteger('cargo_capacity_cuft')->nullable()->after('passenger_capacity');
            }
            if (!Schema::hasColumn('urban_goodz_rental_assets', 'transmission')) {
                $table->string('transmission')->nullable()->after('cargo_capacity_cuft');
            }
            if (!Schema::hasColumn('urban_goodz_rental_assets', 'fuel_type')) {
                $table->string('fuel_type')->nullable()->after('transmission');
            }
            if (!Schema::hasColumn('urban_goodz_rental_assets', 'features')) {
                $table->json('features')->nullable()->after('fuel_type');
            }
        });
    }

    public function down(): void
    {
        Schema::table('urban_goodz_rental_assets', function (Blueprint $table) {
            foreach (['passenger_capacity', 'cargo_capacity_cuft', 'transmission', 'fuel_type', 'features'] as $col) {
                if (Schema::hasColumn('urban_goodz_rental_assets', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
};
