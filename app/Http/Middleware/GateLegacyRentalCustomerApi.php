<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

/**
 * Gates the legacy Modules\Rental customer-facing public API behind a config flag.
 *
 * Context: a 2026-12-09 production-readiness audit found the legacy rental module
 * (Vehicle/Trip/RentalCart) and the newer UrbanGoodzRental* stack both live and
 * customer-reachable simultaneously, writing to two independent data models.
 * The founder designated UrbanGoodzRental* as authoritative; this middleware is
 * the rollback-safe gate for the legacy customer path. Flip
 * LEGACY_RENTAL_CUSTOMER_API_ENABLED=true to restore it with no code change.
 */
class GateLegacyRentalCustomerApi
{
    public function handle(Request $request, Closure $next)
    {
        if (config('urban_goodz_rental.legacy_customer_api_enabled', false)) {
            return $next($request);
        }

        return response()->json([
            'success' => false,
            'message' => 'This rental feature has moved. Please use the current Urban Goodz rental experience.',
            'code' => 'legacy_rental_customer_api_disabled',
        ], 410);
    }
}
