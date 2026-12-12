<?php

namespace Tests\Feature;

use App\Contracts\ServiceBookingPaymentGateway;
use App\Models\Module;
use App\Models\Store;
use App\Models\UrbanGoodzPaymentTransaction;
use App\Models\UrbanGoodzProviderAvailability;
use App\Models\UrbanGoodzProviderService;
use App\Models\UrbanGoodzServiceProvider;
use App\Models\UrbanGoodzServiceProviderEarning;
use App\Models\UrbanGoodzServiceRequest;
use App\Models\Vendor;
use App\Models\Zone;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * End-to-end coverage of the vendor-side Services Booking workflow against
 * the real Vendor\ServiceBookingController and ServiceBookingWorkflow state
 * machine: receiving a booking, quoting/accepting it, fulfilling it through
 * completion (with earnings recorded), and canceling an already-paid booking
 * with a refund. Also locks in the confirmed->canceled vs confirmed->declined
 * distinction that the vendor app's cancel button got wrong (see
 * service_bookings_controller_test.dart on the vendor_app side).
 */
class VendorServiceBookingWorkflowTest extends TestCase
{
    use DatabaseTransactions;

    private Vendor $vendor;
    private UrbanGoodzServiceProvider $provider;
    private UrbanGoodzProviderService $fixedPriceService;
    private UrbanGoodzProviderService $quotedService;

    protected function setUp(): void
    {
        parent::setUp();

        $zone = Zone::firstOrCreate(
            ['name' => 'Vendor Service Booking Test Zone'],
            [
                'coordinates' => new \Illuminate\Database\Query\Expression("ST_GeomFromText('POLYGON((0 0, 0 100, 100 100, 100 0, 0 0))')"),
                'status' => 1,
            ]
        );
        $module = Module::firstOrCreate(
            ['module_name' => 'Food'],
            ['module_type' => 'food', 'status' => 1]
        );

        $suffix = Str::random(8);
        $this->vendor = Vendor::create([
            'f_name' => 'Service Provider Test Vendor',
            'phone' => '1'.random_int(1000000000, 1999999999),
            'email' => "service-provider-vendor-{$suffix}@example.test",
            'password' => bcrypt('password123'),
            'status' => 1,
            'auth_token' => 'test-vendor-token-'.$suffix,
        ]);
        Store::create([
            'vendor_id' => $this->vendor->id,
            'name' => 'Service Provider Test Store',
            'phone' => '2'.random_int(100000000, 199999999),
            'logo' => 'store.png',
            'address' => '1 Test St',
            'latitude' => 29.7,
            'longitude' => -95.3,
            'module_id' => $module->id,
            'zone_id' => $zone->id,
            'status' => 1,
        ]);

        $this->provider = UrbanGoodzServiceProvider::create([
            'vendor_id' => $this->vendor->id,
            'business_name' => 'Test Mobile Mechanic',
            'slug' => 'test-provider-'.$suffix,
            'contact_name' => 'Provider Contact',
            'email' => $this->vendor->email,
            'phone' => $this->vendor->phone,
            'approval_status' => 'approved',
            'is_verified' => true,
            'is_active' => true,
            'location_modes' => ['mobile'],
        ]);

        // Wide-open availability every day so the scheduled test times
        // always land inside a working window regardless of which weekday
        // the suite happens to run on.
        for ($day = 0; $day <= 6; $day++) {
            UrbanGoodzProviderAvailability::create([
                'provider_id' => $this->provider->id,
                'day_of_week' => $day,
                'starts_at' => '00:00:00',
                'ends_at' => '23:59:00',
                'timezone' => 'UTC',
                'is_active' => true,
            ]);
        }

        $this->fixedPriceService = UrbanGoodzProviderService::create([
            'provider_id' => $this->provider->id,
            'category' => 'mobile_mechanic',
            'name' => 'Oil change',
            'duration_minutes' => 60,
            'price_minor' => 8000,
            'deposit_minor' => 0,
            'currency' => 'USD',
            'requires_quote' => false,
            'is_active' => true,
        ]);

        $this->quotedService = UrbanGoodzProviderService::create([
            'provider_id' => $this->provider->id,
            'category' => 'mobile_mechanic',
            'name' => 'Engine diagnostic',
            'duration_minutes' => 90,
            'price_minor' => null,
            'deposit_minor' => 0,
            'currency' => 'USD',
            'requires_quote' => true,
            'is_active' => true,
        ]);
    }

    private function authHeaders(): array
    {
        return [
            'Authorization' => 'Bearer '.$this->vendor->auth_token,
            'vendorType' => 'owner',
        ];
    }

    private function makeBooking(array $overrides = []): UrbanGoodzServiceRequest
    {
        return UrbanGoodzServiceRequest::create(array_merge([
            'customer_name' => 'Jane Customer',
            'customer_email' => 'jane@example.test',
            'customer_phone' => '15550001234',
            'service_type' => 'mobile_mechanic',
            'status' => 'requested',
            'assigned_vendor_id' => $this->vendor->id,
            'provider_id' => $this->provider->id,
            'provider_service_id' => $this->fixedPriceService->id,
            'currency' => 'USD',
            'payment_status' => 'pending',
            'requested_start_at' => Carbon::now()->addDays(2),
            'scheduled_at' => Carbon::now()->addDays(2),
        ], $overrides));
    }

    public function test_vendor_sees_an_incoming_booking_request(): void
    {
        $booking = $this->makeBooking();

        $response = $this->withHeaders($this->authHeaders())
            ->getJson('/api/v1/vendor/service-bookings/bookings');

        $response->assertOk();
        $response->assertJsonPath('data.0.id', $booking->id);
    }

    public function test_vendor_can_quote_a_requested_booking_and_not_a_second_time(): void
    {
        $booking = $this->makeBooking([
            'provider_service_id' => $this->quotedService->id,
            'quoted_amount_minor' => null,
        ]);

        $response = $this->withHeaders($this->authHeaders())
            ->postJson("/api/v1/vendor/service-bookings/bookings/{$booking->id}/quote", [
                'amount_minor' => 15000,
                'deposit_minor' => 5000,
                'scheduled_at' => Carbon::now()->addDays(3)->toIso8601String(),
                'notes' => 'Will need to inspect the engine first.',
            ]);

        $response->assertOk();
        $booking->refresh();
        $this->assertSame('quoted', $booking->status);
        $this->assertSame(15000, $booking->quoted_amount_minor);
        $this->assertNotNull($booking->active_quote_id);

        // A booking that has already been quoted may not be quoted again.
        $second = $this->withHeaders($this->authHeaders())
            ->postJson("/api/v1/vendor/service-bookings/bookings/{$booking->id}/quote", [
                'amount_minor' => 20000,
                'scheduled_at' => Carbon::now()->addDays(3)->toIso8601String(),
            ]);
        $second->assertStatus(409);
    }

    public function test_vendor_accepts_a_fixed_price_booking(): void
    {
        $booking = $this->makeBooking(['quoted_amount_minor' => 8000]);

        $response = $this->withHeaders($this->authHeaders())
            ->postJson("/api/v1/vendor/service-bookings/bookings/{$booking->id}/status", [
                'status' => 'accepted',
            ]);

        $response->assertOk();
        $booking->refresh();
        $this->assertSame('accepted', $booking->status);
        $this->assertNotNull($booking->accepted_at);
    }

    public function test_full_fulfillment_through_completion_records_an_earning(): void
    {
        $booking = $this->makeBooking([
            'status' => 'confirmed',
            'quoted_amount_minor' => 8000,
            'payment_status' => 'paid',
            'amount_paid_minor' => 8000,
            'scheduled_end_at' => Carbon::now()->addDays(2)->addHour(),
        ]);

        $enRoute = $this->withHeaders($this->authHeaders())
            ->postJson("/api/v1/vendor/service-bookings/bookings/{$booking->id}/status", ['status' => 'en_route']);
        $enRoute->assertOk();

        $started = $this->withHeaders($this->authHeaders())
            ->postJson("/api/v1/vendor/service-bookings/bookings/{$booking->id}/status", ['status' => 'started']);
        $started->assertOk();

        $completed = $this->withHeaders($this->authHeaders())
            ->postJson("/api/v1/vendor/service-bookings/bookings/{$booking->id}/status", ['status' => 'completed']);
        $completed->assertOk();

        $booking->refresh();
        $this->assertSame('completed', $booking->status);
        $this->assertNotNull($booking->completed_at);

        $earning = UrbanGoodzServiceProviderEarning::where('service_request_id', $booking->id)->first();
        $this->assertNotNull($earning, 'Completing a booking must record a provider earning.');
        $this->assertSame(8000, $earning->gross_amount_minor);
        $this->assertSame(1200, $earning->platform_fee_minor); // 15% default platform fee
        $this->assertSame(6800, $earning->provider_amount_minor);

        $earningsResponse = $this->withHeaders($this->authHeaders())
            ->getJson('/api/v1/vendor/service-bookings/earnings');
        $earningsResponse->assertOk();
        $earningsResponse->assertJsonFragment(['status' => 'pending', 'amount_minor' => '6800']);
    }

    public function test_completing_an_unpaid_booking_is_rejected(): void
    {
        $booking = $this->makeBooking([
            'status' => 'confirmed',
            'quoted_amount_minor' => 8000,
            'payment_status' => 'pending',
            'scheduled_end_at' => Carbon::now()->addDays(2)->addHour(),
        ]);

        $response = $this->withHeaders($this->authHeaders())
            ->postJson("/api/v1/vendor/service-bookings/bookings/{$booking->id}/status", ['status' => 'completed']);

        $response->assertStatus(409);
        $booking->refresh();
        $this->assertSame('confirmed', $booking->status);
    }

    public function test_canceling_a_confirmed_paid_booking_triggers_a_refund(): void
    {
        $this->app->bind(ServiceBookingPaymentGateway::class, fn () => new class implements ServiceBookingPaymentGateway {
            public function charge($booking, string $paymentToken, string $idempotencyKey, ?int $amountMinor = null): array
            {
                return ['id' => 'pi_fake', 'status' => 'succeeded'];
            }

            public function refund(string $providerPaymentId, int $amountMinor, string $currency, string $idempotencyKey): array
            {
                return ['id' => 're_fake_'.$idempotencyKey, 'status' => 'succeeded'];
            }
        });

        $booking = $this->makeBooking([
            'status' => 'confirmed',
            'quoted_amount_minor' => 8000,
            'payment_status' => 'paid',
            'amount_paid_minor' => 8000,
            'scheduled_end_at' => Carbon::now()->addDays(2)->addHour(),
        ]);
        UrbanGoodzPaymentTransaction::create([
            'payable_type' => UrbanGoodzServiceRequest::class,
            'payable_id' => $booking->id,
            'provider' => 'stripe',
            'environment' => 'sandbox',
            'transaction_type' => 'full',
            'internal_status' => 'succeeded',
            'amount_minor' => 8000,
            'currency' => 'USD',
            'provider_payment_id' => 'pi_fake',
            'idempotency_key' => 'original-charge-'.$booking->id,
            'processed_at' => now(),
        ]);

        $response = $this->withHeaders($this->authHeaders())
            ->postJson("/api/v1/vendor/service-bookings/bookings/{$booking->id}/status", [
                'status' => 'canceled',
                'notes' => 'Customer requested cancellation.',
            ]);

        $response->assertOk();
        $booking->refresh();
        $this->assertSame('canceled', $booking->status);
        $this->assertSame(8000, $booking->refunded_amount_minor);
        $this->assertSame('refunded', $booking->payment_status);
        $this->assertSame('provider', $booking->canceled_by);

        $refundTransaction = UrbanGoodzPaymentTransaction::where('payable_id', $booking->id)
            ->where('transaction_type', 'refund')
            ->first();
        $this->assertNotNull($refundTransaction);
        $this->assertSame('succeeded', $refundTransaction->internal_status);
        $this->assertSame(8000, $refundTransaction->amount_minor);
    }

    /**
     * This is the backend contract behind the vendor app's cancel-button
     * fix: ServiceBookingWorkflow's state machine allows confirmed ->
     * canceled, but NOT confirmed -> declined. Before the fix, the app's
     * cancelBooking() always sent 'declined', so canceling an already
     * confirmed/paid booking from the app would always 409 here and never
     * actually cancel or refund anything.
     */
    public function test_declining_an_already_confirmed_booking_is_an_illegal_transition(): void
    {
        $booking = $this->makeBooking([
            'status' => 'confirmed',
            'quoted_amount_minor' => 8000,
            'payment_status' => 'paid',
            'amount_paid_minor' => 8000,
            'scheduled_end_at' => Carbon::now()->addDays(2)->addHour(),
        ]);

        $response = $this->withHeaders($this->authHeaders())
            ->postJson("/api/v1/vendor/service-bookings/bookings/{$booking->id}/status", [
                'status' => 'declined',
            ]);

        $response->assertStatus(409);
        $booking->refresh();
        $this->assertSame('confirmed', $booking->status);
    }

    public function test_vendor_cannot_act_on_another_providers_booking(): void
    {
        $otherVendor = Vendor::create([
            'f_name' => 'Other Vendor',
            'phone' => '1'.random_int(1000000000, 1999999999),
            'email' => 'other-vendor-'.Str::random(8).'@example.test',
            'password' => bcrypt('password123'),
            'status' => 1,
            'auth_token' => 'other-vendor-token-'.Str::random(8),
        ]);
        Store::create([
            'vendor_id' => $otherVendor->id,
            'name' => 'Other Store',
            'phone' => '2'.random_int(100000000, 199999999),
            'logo' => 'store.png',
            'address' => '2 Test St',
            'latitude' => 29.7,
            'longitude' => -95.3,
            'module_id' => Module::first()->id,
            'zone_id' => Zone::first()->id,
            'status' => 1,
        ]);
        UrbanGoodzServiceProvider::create([
            'vendor_id' => $otherVendor->id,
            'business_name' => 'Other Provider',
            'slug' => 'other-provider-'.Str::random(8),
            'approval_status' => 'approved',
            'is_verified' => true,
            'is_active' => true,
        ]);

        $booking = $this->makeBooking(['quoted_amount_minor' => 8000]);

        $response = $this->withHeaders([
            'Authorization' => 'Bearer '.$otherVendor->auth_token,
            'vendorType' => 'owner',
        ])->postJson("/api/v1/vendor/service-bookings/bookings/{$booking->id}/status", [
            'status' => 'accepted',
        ]);

        $response->assertStatus(404);
    }
}
