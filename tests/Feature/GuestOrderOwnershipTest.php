<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\V1\OrderController;
use App\Models\Order;
use App\Models\OrderAnywhereRequest;
use App\Models\Store;
use App\Models\User;
use App\Models\Zone;
use App\Services\OrderAnywhereDispatchIntegrationService;
use App\Services\OrderAnywhereOrderConversionService;
use App\Traits\PlaceNewOrder;
use Illuminate\Database\Query\Expression;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Laravel\Passport\Passport;
use Tests\TestCase;

/**
 * Guest ids and customer ids share one numeric space. A guest's order must never belong to the customer
 * who happens to have the same number.
 */
class GuestOrderOwnershipTest extends TestCase
{
    use DatabaseTransactions;

    private User $customer;

    private int $guestId;

    private int $zoneId;

    private int $moduleId;

    private int $vendorId;

    private int $storeId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->customer = User::findOrFail(DB::table('users')->insertGetId([
            'f_name' => 'Same', 'l_name' => 'Number', 'phone' => '+1999' . random_int(1000000, 9999999),
            'email' => 'same' . Str::lower(Str::random(8)) . '@example.test', 'password' => bcrypt('x'),
            'is_phone_verified' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]));
        // The clash itself: a guest with exactly this customer's number.
        $this->guestId = $this->customer->id;
        DB::table('guests')->updateOrInsert(['id' => $this->guestId], $this->known('guests', ['ip_address' => '10.0.0.1', 'fcm_token' => null, 'created_at' => now(), 'updated_at' => now()]));

        $this->zoneId = $this->row('zones', ['name' => 'Guest zone ' . Str::random(6), 'status' => 1,
            'coordinates' => new Expression("ST_GeomFromText('POLYGON((-96 29, -96 31, -94 31, -94 29, -96 29))')")]);
        $this->moduleId = $this->row('modules', ['module_name' => 'Guest food', 'module_type' => 'food', 'status' => 1]);
        // An extra vendor first, so the vendor number and the store number cannot be equal by luck.
        $this->vendor();
        $this->vendorId = $this->vendor();
        $this->storeId = $this->row('stores', ['name' => 'Listed shop', 'phone' => '+1888' . random_int(1000000, 9999999), 'vendor_id' => $this->vendorId,
            'zone_id' => $this->zoneId, 'module_id' => $this->moduleId, 'status' => 1, 'active' => 1, 'address' => '1 Shop St',
            'latitude' => '29.76', 'longitude' => '-95.36', 'business_status' => 'public_sourced', 'fulfillment_mode' => 'order_anywhere_backend']);
        $this->assertNotSame($this->vendorId, $this->storeId);

        foreach (['guest_checkout_status' => '1', 'home_delivery_status' => '1', 'cash_on_delivery' => '{"status":1}'] as $key => $value) {
            DB::table('business_settings')->updateOrInsert(['key' => $key], ['value' => $value]);
        }
        foreach (['guest_checkout_status', 'home_delivery_status', 'cash_on_delivery'] as $key) {
            config(["{$key}_conf" => \App\Models\BusinessSetting::where('key', $key)->first()]);
        }

        // Local copies of the database keep zone maps as text, which MySQL cannot search. Only that lookup is replaced.
        $this->app->bind(OrderController::class, fn () => new class extends OrderController
        {
            use PlaceNewOrder;

            private function getZoneAndStore($request, $schedule_at)
            {
                $store = Store::find($request->store_id);

                return ['store' => $store, 'zone' => Zone::find($store->zone_id)];
            }
        });
    }

    private function vendor(): int
    {
        return $this->row('vendors', ['f_name' => 'V', 'l_name' => 'V', 'phone' => '+1777' . random_int(1000000, 9999999),
            'email' => 'v' . Str::lower(Str::random(8)) . '@example.test', 'password' => 'x', 'status' => 1]);
    }

    private function known(string $table, array $values): array
    {
        return array_intersect_key($values, array_flip(Schema::getColumnListing($table)));
    }

    private function row(string $table, array $values): int
    {
        return (int) DB::table($table)->insertGetId($this->known($table, $values + ['created_at' => now(), 'updated_at' => now()]));
    }

    private function checkout(array $extra = [])
    {
        return $this->withHeaders(['moduleId' => (string) $this->moduleId, 'zoneId' => json_encode([$this->zoneId])])
            ->postJson('/api/v1/customer/order/place', $extra + [
                'payment_method' => 'cash_on_delivery', 'order_type' => 'delivery', 'store_id' => $this->storeId, 'distance' => 2,
                'address' => '77 Guest Lane', 'latitude' => '29.77', 'longitude' => '-95.37', 'house' => 'Apt 9',
                'contact_person_name' => 'Gina Guest', 'contact_person_number' => '+19995550123', 'contact_person_email' => 'gina@example.test',
            ]);
    }

    private function guestRequest(): OrderAnywhereRequest
    {
        $this->checkout(['guest_id' => $this->guestId])->assertStatus(201);

        return OrderAnywhereRequest::latest('id')->firstOrFail();
    }

    private function convert(OrderAnywhereRequest $request): Order
    {
        OrderAnywhereRequest::withoutEvents(fn () => $request->forceFill(['status' => 'approved'])->save());

        return Order::withoutGlobalScopes()->findOrFail(app(OrderAnywhereOrderConversionService::class)->convertToOrder($request->fresh())->id);
    }

    public function test_a_guest_request_is_not_visible_to_the_customer_with_the_same_number(): void
    {
        $request = $this->guestRequest();

        $this->assertNull($request->customer_id);
        $this->assertSame($this->guestId, $request->guestId());

        Passport::actingAs($this->customer, [], 'api');
        $this->assertStringNotContainsString('Gina', $this->getJson('/api/v1/order-anywhere/customer/requests')->assertOk()->getContent());
        $this->getJson("/api/v1/order-anywhere/requests/{$request->id}")->assertNotFound();
    }

    public function test_the_order_stays_with_the_guest(): void
    {
        $order = $this->convert($this->guestRequest());

        $this->assertTrue((bool) $order->is_guest);
        $this->assertSame($this->guestId, (int) $order->user_id);
        $this->assertSame('Gina Guest', $order->placedByName());

        // The guest can still follow it with their phone number.
        $this->getJson('/api/v1/customer/order/track?' . http_build_query(['order_id' => $order->id, 'guest_id' => $this->guestId, 'contact_number' => '+19995550123']))
            ->assertOk()->assertJsonPath('delivery_address.address', '77 Guest Lane')->assertJsonPath('delivery_address.house', 'Apt 9');
    }

    public function test_the_customer_cannot_see_or_cancel_the_guests_order(): void
    {
        $order = $this->convert($this->guestRequest());

        $this->assertSame(0, Order::ofCustomer($this->customer->id)->count());
        foreach (['resolveTrackOrder' => [], 'resolveCancelOrder' => [], 'resolveRefundRequest' => ['reason'], 'resolveProvideEta' => [], 'resolveContactDriver' => []] as $method => $more) {
            $call = new \ReflectionMethod(\App\Http\Controllers\Api\V1\UrbanGoodz\SupportAIController::class, $method);
            $answer = $call->invoke(app(\App\Http\Controllers\Api\V1\UrbanGoodz\SupportAIController::class), $order->id, ...$more, ...[$this->customer->id]);
            $this->assertSame(['success' => false, 'message' => 'Order not found'], $answer, $method);
        }

        Passport::actingAs($this->customer, [], 'api');
        $this->withHeader('Authorization', 'Bearer test')->getJson("/api/v1/customer/order/track?order_id={$order->id}")->assertStatus(404);
        $this->assertSame('pending', $order->fresh()->order_status);
    }

    public function test_a_drivers_offer_carries_no_customer_and_a_readable_address(): void
    {
        $order = $this->convert($this->guestRequest());
        $driverId = $this->row('delivery_men', ['f_name' => 'D', 'l_name' => 'D', 'phone' => '+1666' . random_int(1000000, 9999999), 'email' => 'd' . Str::random(8) . '@example.test',
            'password' => 'x', 'zone_id' => $this->zoneId, 'application_status' => 'approved', 'active' => 1, 'status' => 1, 'auth_token' => Str::random(20)]);

        $dispatch = app(OrderAnywhereDispatchIntegrationService::class)->createDispatchForOrder($order, $driverId, ['created_by_type' => 'system', 'created_by_id' => null]);

        $this->assertNull($dispatch->customer_id);
        $this->assertNull($dispatch->created_by_id);
        $this->assertSame('77 Guest Lane', $dispatch->metadata['dropoff_address']);
    }

    public function test_a_signed_in_customer_keeps_their_request_and_order_even_if_the_app_also_sends_a_guest_id(): void
    {
        Passport::actingAs($this->customer, [], 'api');
        $this->withHeader('Authorization', 'Bearer test');
        $this->checkout(['guest_id' => 987654, 'is_guest' => true])->assertStatus(201);
        $request = OrderAnywhereRequest::latest('id')->firstOrFail();

        $this->assertSame($this->customer->id, $request->customer_id);
        $this->assertNull($request->guestId());
        $this->getJson("/api/v1/order-anywhere/requests/{$request->id}")->assertOk();

        $order = $this->convert($request);
        $this->assertFalse((bool) $order->is_guest);
        $this->assertSame($this->customer->id, (int) $order->user_id);
        $this->assertSame('77 Guest Lane', $order->getRawOriginal('delivery_address'));
    }

    public function test_checkout_uses_and_clears_only_the_callers_own_cart(): void
    {
        $cart = fn (int $isGuest) => $this->row('carts', ['user_id' => $this->guestId, 'is_guest' => $isGuest, 'module_id' => $this->moduleId, 'item_id' => 0,
            'item_type' => 'App\Models\Item', 'quantity' => 1, 'price' => 5, 'add_on_ids' => '[]', 'add_on_qtys' => '[]', 'variation' => '[]']);
        $customers = $cart(0);
        $guests = $cart(1);

        $this->guestRequest();

        $this->assertDatabaseHas('carts', ['id' => $customers]);
        $this->assertDatabaseMissing('carts', ['id' => $guests]);
    }

    public function test_the_request_goes_to_the_vendor_who_owns_the_store(): void
    {
        $request = $this->guestRequest();

        $this->assertSame($this->vendorId, (int) $request->vendor_id);
        $this->assertSame($this->storeId, (int) $request->business_id);
        $this->assertSame($this->storeId, (int) $this->convert($request)->store_id);
    }
}
