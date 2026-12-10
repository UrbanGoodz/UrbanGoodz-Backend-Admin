<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Config;
use App\Models\Vendor;
use App\Models\VendorEmployee;
use App\Models\UrbanGoodzServiceProvider;

/**
 * Identical to VendorTokenIsValid except the owner branch does not require
 * an active Store -- an approved UrbanGoodzServiceProvider profile is
 * accepted instead. Scoped to vendor/service-bookings/* only; every other
 * vendor route still uses VendorTokenIsValid unchanged. If VendorTokenIsValid
 * is ever modified, check whether this class needs the same change -- they
 * are intentionally near-duplicates, not sharing an implementation, so they
 * can drift if one is changed without the other being reviewed.
 */
class VendorTokenIsValidServiceBookingOnly
{
    public function handle(Request $request, Closure $next)
    {
        $token = $request->bearerToken();
        if (strlen($token) < 1) {
            return response()->json([
                'errors' => [
                    ['code' => 'auth-001', 'message' => 'Unauthorized.']
                ]
            ], 401);
        }
        if (! $request->hasHeader('vendorType')) {
            return response()->json([
                'errors' => [['code' => 'vendor_type', 'message' => translate('messages.vendor_type_required')]]
            ], 403);
        }
        $vendor_type = $request->header('vendorType');
        if ($vendor_type == 'owner') {
            $vendor = Vendor::where('auth_token', $token)->first();
            if (! isset($vendor)) {
                return response()->json([
                    'errors' => [
                        ['code' => 'auth-001', 'message' => 'Unauthorized.']
                    ]
                ], 401);
            }
            if ((int) $vendor->status !== 1) {
                return $this->accountUnavailable('vendor_account_inactive', 'Vendor account is not active.');
            }

            $store = $vendor->stores()->with('module')->first();
            $hasApprovedProvider = UrbanGoodzServiceProvider::where('vendor_id', $vendor->id)
                ->where('approval_status', 'approved')
                ->exists();

            if (! $store && ! $hasApprovedProvider) {
                return $this->accountUnavailable('store_inactive', 'Store is not active.');
            }
            if ($store && (int) $store->status !== 1) {
                return $this->accountUnavailable('store_inactive', 'Store is not active.');
            }

            $request['vendor'] = $vendor;
            if ($store) {
                Config::set('module.current_module_data', $store->module);
            }
        } elseif ($vendor_type == 'employee') {
            // Unchanged from VendorTokenIsValid -- employees always need a
            // store; Services Booking has no employee-login concept today.
            $vendor = VendorEmployee::where('auth_token', $token)->first();
            if (! isset($vendor)) {
                return response()->json([
                    'errors' => [
                        ['code' => 'auth-001', 'message' => 'Unauthorized.']
                    ]
                ], 401);
            }
            if (! $vendor->vendor || (int) $vendor->vendor->status !== 1 || ! $vendor->store || (int) $vendor->store->status !== 1) {
                return $this->accountUnavailable('store_inactive', 'Vendor or store is not active.');
            }
            $request['vendor'] = $vendor->vendor;
            $request['vendor_employee'] = $vendor;
            Config::set('module.current_module_data', $vendor->store->module);
        } else {
            return response()->json([
                'errors' => [['code' => 'vendor_type', 'message' => 'Invalid vendor type.']],
            ], 403);
        }
        return $next($request);
    }

    private function accountUnavailable(string $code, string $message)
    {
        return response()->json([
            'errors' => [['code' => $code, 'message' => $message]],
        ], 403);
    }
}
