<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/**
 * Covers the 2026-12-09 duplicate-rental-stack gating decision: the legacy
 * Modules\Rental customer-facing API is disabled by default now that
 * UrbanGoodzRental* is authoritative, with a config-only rollback.
 */
class LegacyRentalCustomerApiGateTest extends TestCase
{
    use DatabaseTransactions;

    public function test_legacy_rental_customer_route_is_gated_by_default(): void
    {
        config(['urban_goodz_rental.legacy_customer_api_enabled' => false]);

        $response = $this->getJson('/api/v1/rental/vehicle/search');

        $response->assertStatus(410);
        $response->assertJson([
            'success' => false,
            'code' => 'legacy_rental_customer_api_disabled',
        ]);
    }

    public function test_legacy_rental_cart_route_is_gated_by_default(): void
    {
        config(['urban_goodz_rental.legacy_customer_api_enabled' => false]);

        $response = $this->postJson('/api/v1/rental/user/cart/add-to-cart', []);

        $response->assertStatus(410);
    }

    public function test_legacy_rental_route_responds_normally_when_flag_is_enabled(): void
    {
        config(['urban_goodz_rental.legacy_customer_api_enabled' => true]);

        $response = $this->getJson('/api/v1/rental/vehicle/search');

        $this->assertNotEquals(410, $response->getStatusCode());
    }

    public function test_authoritative_urban_goodz_rental_ai_route_is_unaffected_by_the_gate(): void
    {
        config(['urban_goodz_rental.legacy_customer_api_enabled' => false]);

        $response = $this->postJson('/api/v1/urban-goodz/rentals/ai/search', []);

        // Unauthenticated (auth:api) request should hit auth, never the 410 gate —
        // proves the gate is scoped to the legacy stack only.
        $this->assertNotEquals(410, $response->getStatusCode());
    }

    public function test_legacy_rental_admin_and_vendor_routes_are_not_gated(): void
    {
        // The gate only covers the customer-facing public API group; vendor/provider
        // and admin routes (existing historical data management) must stay reachable
        // regardless of the flag.
        config(['urban_goodz_rental.legacy_customer_api_enabled' => false]);

        $adminRoute = \Illuminate\Support\Facades\Route::getRoutes()->getByName('admin.rental.dashboard');
        $this->assertNotNull($adminRoute, 'Legacy admin rental dashboard route should still be registered.');

        $middleware = $adminRoute->gatherMiddleware();
        $this->assertNotContains('legacy-rental-customer-gate', $middleware);
    }
}
