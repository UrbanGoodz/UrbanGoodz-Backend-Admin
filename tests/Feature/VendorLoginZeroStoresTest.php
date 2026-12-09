<?php

namespace Tests\Feature;

use App\Models\Module;
use App\Models\Store;
use App\Models\Vendor;
use App\Models\Zone;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Covers VendorLoginController@login's owner path for vendors with
 * zero/one/several stores, and a vendor whose only store was deleted.
 * Before the fix, `$vendor?->stores[0]` threw "Undefined array key 0" for
 * any vendor with an empty `stores` relation, a 500 instead of the clean
 * `store_missing` 403 that storeSubscriptionCheck() already returns when
 * handed a null store.
 */
class VendorLoginZeroStoresTest extends TestCase
{
    use DatabaseTransactions;

    private Zone $zone;
    private Module $module;

    protected function setUp(): void
    {
        parent::setUp();

        $this->zone = Zone::firstOrCreate(
            ['name' => 'Vendor Login Zero Stores Test Zone'],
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
            'f_name' => 'Zero Stores Test Vendor',
            'phone' => '1' . random_int(1000000000, 1999999999),
            'email' => "zero-stores-vendor-{$suffix}@example.test",
            'password' => bcrypt('password123'),
            'status' => 1,
        ]);
    }

    private function makeStore(Vendor $vendor, int $status = 1): Store
    {
        return Store::create([
            'vendor_id' => $vendor->id,
            'name' => 'Zero Stores Test Store',
            'phone' => '2' . random_int(100000000, 199999999),
            'logo' => 'store.png',
            'address' => '1 Test St',
            'latitude' => 29.7,
            'longitude' => -95.3,
            'module_id' => $this->module->id,
            'zone_id' => $this->zone->id,
            'status' => $status,
        ]);
    }

    public function test_vendor_with_zero_stores_gets_a_clean_error_not_a_crash(): void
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

    public function test_vendor_with_one_active_store_logs_in_successfully(): void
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

    public function test_vendor_with_several_stores_logs_in_without_crashing(): void
    {
        $vendor = $this->makeVendor();
        $this->makeStore($vendor);
        $this->makeStore($vendor);
        $this->makeStore($vendor);

        $response = $this->postJson('/api/v1/auth/vendor/login', [
            'email' => $vendor->email,
            'password' => 'password123',
            'vendor_type' => 'owner',
        ]);

        $response->assertStatus(200);
        $response->assertJsonStructure(['token', 'zone_wise_topic', 'module_type']);
    }

    public function test_vendor_whose_only_store_was_deleted_gets_a_clean_error_not_a_crash(): void
    {
        $vendor = $this->makeVendor();
        $store = $this->makeStore($vendor);
        $store->delete();

        $response = $this->postJson('/api/v1/auth/vendor/login', [
            'email' => $vendor->email,
            'password' => 'password123',
            'vendor_type' => 'owner',
        ]);

        $response->assertStatus(403);
        $response->assertJsonPath('errors.0.code', 'store_missing');
    }
}
