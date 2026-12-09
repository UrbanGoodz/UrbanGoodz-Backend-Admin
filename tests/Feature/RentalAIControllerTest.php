<?php

namespace Tests\Feature;

use App\Models\UrbanGoodzRentalAsset;
use App\Models\UrbanGoodzRentalBooking;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Laravel\Passport\Passport;
use Tests\TestCase;

/**
 * Covers RentalAIController end to end. Before this fix, searchAssets,
 * matchAssets, and checkAvailability all 500'd with
 * "Unknown column 'start_date'" (the real booking columns are start_at/
 * end_at), requestExtension and the returnInspection mileage block crashed
 * the same way via $booking->end_date, and reportDamage/returnInspection
 * both fatally crashed on $this->packageScanAI, which was never injected.
 * returnInspection's mileage overage calculation also referenced an
 * undefined variable ($includedMilesin instead of $includedMiles), which
 * silently billed nearly all miles driven as "excess" rather than only the
 * miles over the included allowance.
 */
class RentalAIControllerTest extends TestCase
{
    use DatabaseTransactions;

    private User $customer;
    private UrbanGoodzRentalAsset $asset;

    protected function setUp(): void
    {
        parent::setUp();

        $suffix = Str::random(8);
        $this->customer = User::create([
            'f_name' => 'Rental AI Test',
            'l_name' => 'Customer',
            'phone' => '1' . random_int(1000000000, 1999999999),
            'email' => "rental-ai-test-{$suffix}@example.test",
            'password' => bcrypt('password123'),
            'is_phone_verified' => 1,
        ]);
        Passport::actingAs($this->customer);

        $this->asset = UrbanGoodzRentalAsset::create([
            'business_type_slug' => 'rental-ai-test',
            'title' => 'Rental AI Test Sedan',
            'asset_type' => 'car',
            'make' => 'Toyota',
            'model' => 'Camry',
            'year' => '2024',
            'daily_rate' => 50,
            'hourly_rate' => 8,
            'deposit_amount' => 200,
            'pickup_location' => 'Test City',
            'return_location' => 'Test City',
            'status' => 'available',
            'is_active' => true,
            'passenger_capacity' => 5,
            'transmission' => 'automatic',
            'fuel_type' => 'gas',
            'features' => ['gps', 'bluetooth'],
        ]);
    }

    public function test_search_assets_does_not_crash_on_booking_date_columns(): void
    {
        $response = $this->postJson('/api/v1/urban-goodz/rentals/ai/search', [
            'start_date' => now()->addDays(5)->toDateString(),
            'end_date' => now()->addDays(7)->toDateString(),
        ]);

        $response->assertStatus(200);
        $response->assertJsonPath('success', true);
        $this->assertGreaterThanOrEqual(1, $response->json('total_found'));
    }

    public function test_search_assets_filters_by_passenger_capacity_and_transmission(): void
    {
        $response = $this->postJson('/api/v1/urban-goodz/rentals/ai/search', [
            'start_date' => now()->addDays(5)->toDateString(),
            'end_date' => now()->addDays(7)->toDateString(),
            'passengers' => 5,
            'transmission' => 'automatic',
        ]);

        $response->assertStatus(200);
        $this->assertSame(1, $response->json('total_found'));
    }

    public function test_match_assets_does_not_crash_on_booking_date_columns(): void
    {
        $response = $this->postJson('/api/v1/urban-goodz/rentals/ai/match', [
            'requirements' => ['passengers' => 4],
            'start_date' => now()->addDays(5)->toDateString(),
            'end_date' => now()->addDays(7)->toDateString(),
        ]);

        $response->assertStatus(200);
        $response->assertJsonPath('success', true);
    }

    public function test_check_availability_does_not_crash_and_reflects_confirmed_booking(): void
    {
        UrbanGoodzRentalBooking::create([
            'rental_asset_id' => $this->asset->id,
            'customer_id' => $this->customer->id,
            'customer_name' => 'Someone Else',
            'start_at' => now()->addDays(10),
            'end_at' => now()->addDays(12),
            'status' => 'confirmed',
        ]);

        $response = $this->postJson('/api/v1/urban-goodz/rentals/ai/availability', [
            'asset_id' => $this->asset->id,
            'start_date' => now()->addDays(10)->toDateString(),
            'end_date' => now()->addDays(11)->toDateString(),
        ]);

        $response->assertStatus(200);
        $response->assertJsonPath('is_available', false);
    }

    public function test_generate_quote_returns_a_breakdown(): void
    {
        $response = $this->postJson('/api/v1/urban-goodz/rentals/ai/quote', [
            'asset_id' => $this->asset->id,
            'start_date' => now()->addDays(5)->toDateString(),
            'end_date' => now()->addDays(7)->toDateString(),
        ]);

        $response->assertStatus(200);
        $response->assertJsonPath('success', true);
        $response->assertJsonStructure(['quote' => ['total', 'deposit', 'breakdown']]);
    }

    public function test_request_extension_does_not_crash_on_booking_relation_or_date_columns(): void
    {
        $booking = UrbanGoodzRentalBooking::create([
            'rental_asset_id' => $this->asset->id,
            'customer_id' => $this->customer->id,
            'customer_name' => 'Rental AI Test Customer',
            'start_at' => now()->addDay(),
            'end_at' => now()->addDays(3),
            'status' => 'confirmed',
        ]);

        $response = $this->postJson('/api/v1/urban-goodz/rentals/ai/extension', [
            'booking_id' => $booking->id,
            'additional_days' => 2,
        ]);

        $response->assertStatus(200);
        $response->assertJsonPath('success', true);
        $response->assertJsonPath('extension.additional_days', 2);
    }

    public function test_return_inspection_mileage_overage_uses_the_correct_included_miles_variable(): void
    {
        // A 2-day span (abs diffInDays = 2) gives 100 * (2 + 1) = 300 included
        // miles, matching the same inclusive "+1" day-counting generateQuote()
        // already uses for billing. Driving 400 miles should bill exactly 100
        // excess miles -- not a huge/negative number, which is what the
        // pre-fix bugs produced (an undefined variable, and Carbon 3's
        // diffInDays being signed when called in the wrong argument order).
        $booking = UrbanGoodzRentalBooking::create([
            'rental_asset_id' => $this->asset->id,
            'customer_id' => $this->customer->id,
            'customer_name' => 'Rental AI Test Customer',
            'start_at' => now()->subDays(2),
            'end_at' => now(),
            'status' => 'confirmed',
        ]);

        $response = $this->postJson('/api/v1/urban-goodz/rentals/ai/return-inspection', [
            'booking_id' => $booking->id,
            'photos' => ['fake-photo-1', 'fake-photo-2', 'fake-photo-3', 'fake-photo-4'],
            'mileage_start' => 1000,
            'mileage_end' => 1400,
        ]);

        $response->assertStatus(200);
        $charges = collect($response->json('inspection.charges'));
        $mileageCharge = $charges->firstWhere('type', 'excess_mileage');
        $this->assertNotNull($mileageCharge, 'Expected an excess_mileage charge for 400 miles over a 300-mile allowance.');
        $this->assertSame(100, $mileageCharge['miles']);
    }

    public function test_return_inspection_with_no_mileage_over_the_allowance_charges_nothing(): void
    {
        $booking = UrbanGoodzRentalBooking::create([
            'rental_asset_id' => $this->asset->id,
            'customer_id' => $this->customer->id,
            'customer_name' => 'Rental AI Test Customer',
            'start_at' => now()->subDays(2),
            'end_at' => now(),
            'status' => 'confirmed',
        ]);

        $response = $this->postJson('/api/v1/urban-goodz/rentals/ai/return-inspection', [
            'booking_id' => $booking->id,
            'photos' => ['fake-photo-1', 'fake-photo-2', 'fake-photo-3', 'fake-photo-4'],
            'mileage_start' => 1000,
            'mileage_end' => 1100,
        ]);

        $response->assertStatus(200);
        $charges = collect($response->json('inspection.charges'));
        $this->assertNull($charges->firstWhere('type', 'excess_mileage'));
    }

    public function test_report_damage_does_not_crash_on_the_missing_package_scan_service(): void
    {
        $booking = UrbanGoodzRentalBooking::create([
            'rental_asset_id' => $this->asset->id,
            'customer_id' => $this->customer->id,
            'customer_name' => 'Rental AI Test Customer',
            'start_at' => now()->subDay(),
            'end_at' => now()->addDay(),
            'status' => 'confirmed',
        ]);

        $response = $this->postJson('/api/v1/urban-goodz/rentals/ai/damage-report', [
            'booking_id' => $booking->id,
            'photos' => ['fake-photo-1'],
            'description' => 'Test scratch on rear bumper',
            'damage_type' => 'scratch',
            'location_on_vehicle' => 'rear bumper',
            'severity' => 'minor',
        ]);

        // Must not 500 regardless of whether the AI provider is configured
        // in this environment.
        $this->assertNotEquals(500, $response->getStatusCode());
    }

    public function test_handle_late_return_does_not_crash_and_returns_an_estimate(): void
    {
        $booking = UrbanGoodzRentalBooking::create([
            'rental_asset_id' => $this->asset->id,
            'customer_id' => $this->customer->id,
            'customer_name' => 'Rental AI Test Customer',
            'start_at' => now()->subDays(3),
            'end_at' => now()->subHours(2),
            'status' => 'confirmed',
        ]);

        $response = $this->postJson('/api/v1/urban-goodz/rentals/ai/late-return', [
            'booking_id' => $booking->id,
            'hours_late' => 2,
        ]);

        $response->assertStatus(200);
        $response->assertJsonPath('success', true);
        $response->assertJsonStructure(['late_return' => ['late_fee', 'options']]);
    }

    public function test_legacy_rental_customer_api_still_gated_while_authoritative_stack_works(): void
    {
        $gated = $this->getJson('/api/v1/rental/vehicle/search');
        $gated->assertStatus(410);

        $authoritative = $this->postJson('/api/v1/urban-goodz/rentals/ai/search', [
            'start_date' => now()->addDays(5)->toDateString(),
            'end_date' => now()->addDays(7)->toDateString(),
        ]);
        $authoritative->assertStatus(200);
    }
}
