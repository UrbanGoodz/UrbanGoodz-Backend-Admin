<?php

namespace Tests\Feature;

use App\Models\Module;
use App\Models\Store;
use App\Models\UrbanGoodzServiceProvider;
use App\Models\Vendor;
use App\Models\Zone;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Option C: a vendor with zero Stores but an approved UrbanGoodzServiceProvider
 * profile can now log in and use vendor/service-bookings/* -- a change scoped
 * to the login controller's null-store branch (dead for every vendor who
 * already has a store) and a new route-scoped middleware
 * (VendorTokenIsValidServiceBookingOnly). Every other vendor route keeps
 * using the original VendorTokenIsValid, unchanged -- this file's job is to
 * prove that scoping actually held, not just that the happy path works.
 */
class ServiceBookingStorelessProviderTest extends TestCase
{
    use DatabaseTransactions;

    private Zone $zone;
    private Module $module;

    protected function setUp(): void
    {
        parent::setUp();

        $this->zone = Zone::firstOrCreate(
            ['name' => 'Storeless Provider Test Zone'],
            [
                'coordinates' => new \Illuminate\Database\Query\Expression("ST_GeomFromText('POLYGON((0 0, 0 100, 100 100, 100 0, 0 0))')"),
                'status' => 1,
            ]
        );
        $this->module = Module::firstOrCreate(
            ['module_name' => 'Food'],
            ['module_type' => 'food', 'status' => 1]
        );
    }

    private function makeVendor(): Vendor
    {
        $suffix = Str::random(8);

        return Vendor::create([
            'f_name' => 'Storeless Provider Test Vendor',
            'phone' => '1'.random_int(1000000000, 1999999999),
            'email' => "storeless-provider-{$suffix}@example.test",
            'password' => bcrypt('password123'),
            'status' => 1,
        ]);
    }

    private function makeApprovedProvider(Vendor $vendor): UrbanGoodzServiceProvider
    {
        return UrbanGoodzServiceProvider::create([
            'vendor_id' => $vendor->id,
            'business_name' => 'Storeless Test Provider',
            'slug' => 'storeless-test-provider-'.Str::random(8),
            'approval_status' => 'approved',
            'is_verified' => true,
            'is_active' => true,
        ]);
    }

    private function makeStore(Vendor $vendor): Store
    {
        return Store::create([
            'vendor_id' => $vendor->id,
            'name' => 'Storeless Provider Test Store',
            'phone' => '2'.random_int(100000000, 199999999),
            'logo' => 'store.png',
            'address' => '1 Test St',
            'latitude' => 29.7,
            'longitude' => -95.3,
            'module_id' => $this->module->id,
            'zone_id' => $this->zone->id,
            'status' => 1,
        ]);
    }

    public function test_login_succeeds_for_zero_store_approved_provider(): void
    {
        $vendor = $this->makeVendor();
        $this->makeApprovedProvider($vendor);

        $response = $this->postJson('/api/v1/auth/vendor/login', [
            'email' => $vendor->email,
            'password' => 'password123',
            'vendor_type' => 'owner',
        ]);

        $response->assertStatus(200);
        $response->assertJsonStructure(['token']);
        $this->assertNotNull($vendor->fresh()->auth_token);
    }

    public function test_login_still_rejects_zero_store_vendor_with_no_provider_profile(): void
    {
        $vendor = $this->makeVendor();

        $response = $this->postJson('/api/v1/auth/vendor/login', [
            'email' => $vendor->email,
            'password' => 'password123',
            'vendor_type' => 'owner',
        ]);

        $response->assertStatus(403);
        $response->assertJsonPath('errors.0.code', 'store_missing');
    }

    public function test_login_still_rejects_zero_store_vendor_with_a_pending_provider_profile(): void
    {
        $vendor = $this->makeVendor();
        $provider = $this->makeApprovedProvider($vendor);
        $provider->update(['approval_status' => 'pending']);

        $response = $this->postJson('/api/v1/auth/vendor/login', [
            'email' => $vendor->email,
            'password' => 'password123',
            'vendor_type' => 'owner',
        ]);

        $response->assertStatus(403);
        $response->assertJsonPath('errors.0.code', 'store_missing');
    }

    public function test_login_for_a_vendor_with_a_store_is_unaffected(): void
    {
        $vendor = $this->makeVendor();
        $this->makeStore($vendor);

        $response = $this->postJson('/api/v1/auth/vendor/login', [
            'email' => $vendor->email,
            'password' => 'password123',
            'vendor_type' => 'owner',
        ]);

        $response->assertStatus(200);
        $response->assertJsonStructure(['token', 'zone_wise_topic', 'module_type']);
    }

    public function test_storeless_approved_provider_can_use_service_bookings_routes(): void
    {
        $vendor = $this->makeVendor();
        $this->makeApprovedProvider($vendor);
        $vendor->auth_token = 'storeless-provider-token-'.Str::random(8);
        $vendor->save();

        $response = $this->withHeaders([
            'Authorization' => 'Bearer '.$vendor->auth_token,
            'vendorType' => 'owner',
        ])->getJson('/api/v1/vendor/service-bookings/bookings');

        $response->assertOk();
    }

    public function test_storeless_vendor_without_provider_profile_is_rejected_on_service_bookings_routes(): void
    {
        $vendor = $this->makeVendor();
        $vendor->auth_token = 'storeless-no-provider-token-'.Str::random(8);
        $vendor->save();

        $response = $this->withHeaders([
            'Authorization' => 'Bearer '.$vendor->auth_token,
            'vendorType' => 'owner',
        ])->getJson('/api/v1/vendor/service-bookings/bookings');

        $response->assertStatus(403);
        $response->assertJsonPath('errors.0.code', 'store_inactive');
    }

    /**
     * This is the test that proves the scoping held: the same storeless
     * provider token that just succeeded on vendor/service-bookings/bookings
     * must still be rejected by every other vendor route, because those
     * routes still use the original, unmodified VendorTokenIsValid.
     */
    public function test_storeless_provider_is_still_rejected_on_every_other_vendor_route(): void
    {
        $vendor = $this->makeVendor();
        $this->makeApprovedProvider($vendor);
        $vendor->auth_token = 'storeless-provider-scope-token-'.Str::random(8);
        $vendor->save();

        $headers = [
            'Authorization' => 'Bearer '.$vendor->auth_token,
            'vendorType' => 'owner',
        ];

        $serviceBookingsResponse = $this->withHeaders($headers)
            ->getJson('/api/v1/vendor/service-bookings/bookings');
        $serviceBookingsResponse->assertOk();

        $profileResponse = $this->withHeaders($headers)
            ->getJson('/api/v1/vendor/profile');
        $profileResponse->assertStatus(403);
        $profileResponse->assertJsonPath('errors.0.code', 'store_inactive');

        $notificationsResponse = $this->withHeaders($headers)
            ->getJson('/api/v1/vendor/notifications');
        $notificationsResponse->assertStatus(403);
        $notificationsResponse->assertJsonPath('errors.0.code', 'store_inactive');
    }

    public function test_storeless_provider_can_save_a_push_token_and_log_out(): void
    {
        $vendor = $this->makeVendor();
        $this->makeApprovedProvider($vendor);
        $vendor->auth_token = 'storeless-push-token-'.Str::random(8);
        $vendor->save();
        $headers = ['Authorization' => 'Bearer '.$vendor->auth_token, 'vendorType' => 'owner'];

        $this->withHeaders($headers)
            ->putJson('/api/v1/vendor/service-bookings/fcm-token', ['fcm_token' => 'device-token-abc'])
            ->assertOk();
        $this->assertSame('device-token-abc', $vendor->fresh()->firebase_token);

        $this->withHeaders($headers)
            ->putJson('/api/v1/vendor/service-bookings/fcm-token', [])
            ->assertStatus(422);

        $this->withHeaders($headers)
            ->postJson('/api/v1/vendor/service-bookings/logout')
            ->assertOk();
        $fresh = $vendor->fresh();
        $this->assertNull($fresh->auth_token);
        $this->assertNull($fresh->firebase_token);

        // The old token no longer works after logout.
        $this->withHeaders($headers)
            ->getJson('/api/v1/vendor/service-bookings/bookings')
            ->assertStatus(401);
    }

    public function test_push_token_and_logout_routes_reject_a_vendor_with_no_provider_profile(): void
    {
        $vendor = $this->makeVendor();
        $vendor->auth_token = 'storeless-no-provider-push-'.Str::random(8);
        $vendor->save();
        $headers = ['Authorization' => 'Bearer '.$vendor->auth_token, 'vendorType' => 'owner'];

        $this->withHeaders($headers)
            ->putJson('/api/v1/vendor/service-bookings/fcm-token', ['fcm_token' => 'x'])
            ->assertStatus(403);
        $this->withHeaders($headers)
            ->postJson('/api/v1/vendor/service-bookings/logout')
            ->assertStatus(403);
        $this->assertNotNull($vendor->fresh()->auth_token);
    }
}
