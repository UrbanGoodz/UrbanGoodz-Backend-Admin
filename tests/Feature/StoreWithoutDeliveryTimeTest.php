<?php

namespace Tests\Feature;

use App\CentralLogics\Helpers;
use App\Http\Middleware\ActivationCheckMiddleware;
use App\Models\Item;
use App\Models\Vendor;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/** A new store has no delivery time yet. That used to stop its settings page and any list its items were in. */
class StoreWithoutDeliveryTimeTest extends TestCase
{
    use DatabaseTransactions;

    private Vendor $vendor;

    private int $storeId;

    private int $moduleId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ActivationCheckMiddleware::class);
        $key = Str::random(10);
        $this->moduleId = DB::table('modules')->insertGetId(['module_name' => $key, 'module_type' => 'food', 'status' => 1, 'stores_count' => 1]);
        $zone = DB::table('zones')->insertGetId(['name' => $key, 'coordinates' => DB::raw("ST_GeomFromText('POLYGON((0 0, 0 1, 1 1, 1 0, 0 0))')"), 'status' => 1]);
        $vendorId = DB::table('vendors')->insertGetId([
            'f_name' => 'New', 'l_name' => 'Seller', 'phone' => '+1'.random_int(1000000000, 9999999999),
            'email' => "{$key}@example.test", 'password' => 'x', 'status' => 1, 'login_remember_token' => 'token', 'created_at' => now(),
        ]);
        $this->storeId = DB::table('stores')->insertGetId([
            'name' => 'New Store', 'phone' => '+1'.random_int(1000000000, 9999999999), 'email' => "s{$key}@example.test",
            'address' => 'x', 'latitude' => '29', 'longitude' => '-95', 'vendor_id' => $vendorId,
            'zone_id' => $zone, 'module_id' => $this->moduleId, 'status' => 1, 'delivery_time' => null,
        ]);
        $this->vendor = Vendor::findOrFail($vendorId);
    }

    public function test_the_seller_can_open_the_pages_they_use_most(): void
    {
        foreach (['store-setup', 'item/list', 'wallet'] as $page) {
            $path = $page === 'store-setup' ? 'business-settings/store-setup' : $page;
            $this->actingAs($this->vendor, 'vendor')->withSession(['login_remember_token' => 'token'])
                ->get("/vendor-panel/{$path}")->assertOk();
        }
    }

    public function test_shoppers_still_get_the_item_list(): void
    {
        DB::table('items')->insert([
            'name' => 'First Item', 'price' => 5, 'store_id' => $this->storeId, 'module_id' => $this->moduleId, 'status' => 1,
            'category_ids' => '[]', 'variations' => '[]', 'add_ons' => '[]', 'attributes' => '[]', 'choice_options' => '[]', 'food_variations' => '[]',
        ]);
        $items = Item::withoutGlobalScopes()->with('store')->where('store_id', $this->storeId)->get();

        $result = Helpers::product_data_formatting($items, true);

        $this->assertCount(1, $result);
        $this->assertSame(0, $result[0]['min_delivery_time']);
        $this->assertSame(0, $result[0]['max_delivery_time']);
    }

    public function test_the_seller_app_can_sign_in_when_online_payment_was_never_set_up(): void
    {
        DB::table('business_settings')->where('key', 'digital_payment')->delete();
        $token = Str::random(60);
        DB::table('vendors')->where('id', $this->vendor->id)->update(['auth_token' => $token]);

        $this->withHeaders(['Authorization' => "Bearer {$token}", 'vendorType' => 'owner'])
            ->getJson('/api/v1/vendor/profile')->assertOk()->assertJsonPath('stores.0.name', 'New Store');
    }
}
