<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * RentalAIController@reportDamage inserts into urban_goodz_rental_damages,
 * but no migration ever created this table -- any real call to the
 * damage-report endpoint crashed with "Base table or view not found".
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('urban_goodz_rental_damages')) {
            Schema::create('urban_goodz_rental_damages', function (Blueprint $table) {
                $table->id();
                $table->foreignId('rental_booking_id')->constrained('urban_goodz_rental_bookings')->cascadeOnDelete();
                $table->foreignId('reported_by')->nullable()->constrained('users')->nullOnDelete();
                $table->json('photos')->nullable();
                $table->text('description')->nullable();
                $table->string('damage_type');
                $table->string('location_on_vehicle');
                $table->string('severity');
                $table->timestamp('occurred_at')->nullable();
                $table->json('ai_analysis')->nullable();
                $table->string('status')->default('reported');
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('urban_goodz_rental_damages');
    }
};
