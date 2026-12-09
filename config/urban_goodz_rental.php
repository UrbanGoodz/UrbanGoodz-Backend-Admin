<?php

return [
    /*
     * Rollback switch for the legacy Modules\Rental customer-facing API
     * (coupon/banners/vehicle browse/provider details/cart/trip/wish-list/review).
     * Default OFF per the 2026-12-09 production-readiness decision: the newer
     * UrbanGoodzRental* stack is authoritative. Set true to restore the legacy
     * customer path with no code change if the decision is reversed.
     */
    'legacy_customer_api_enabled' => env('LEGACY_RENTAL_CUSTOMER_API_ENABLED', false),
];
