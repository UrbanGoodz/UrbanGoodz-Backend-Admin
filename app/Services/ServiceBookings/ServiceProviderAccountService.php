<?php

namespace App\Services\ServiceBookings;

use App\Models\UrbanGoodzServiceProvider;
use App\Models\Vendor;
use App\Services\UrbanGoodzNotificationService;
use Illuminate\Support\Facades\DB;

/**
 * Approval and app-login handling for service providers, shared by the admin
 * API and the admin web panel.
 */
class ServiceProviderAccountService
{
    public const STATUSES = ['approved', 'pending', 'suspended', 'rejected'];

    /**
     * @return string[] setup steps the provider still has to finish
     */
    public function setApprovalStatus(UrbanGoodzServiceProvider $provider, string $status, ?string $notes = null): array
    {
        $approved = $status === 'approved';
        $missing = $this->outstandingSetup($provider);

        $provider->update([
            'approval_status' => $status,
            'is_verified' => $approved,
            'is_active' => ! in_array($status, ['suspended', 'rejected'], true),
            'approved_at' => $approved ? now() : null,
        ]);

        if ($provider->vendor_id) {
            app(UrbanGoodzNotificationService::class)->notifyVendor(
                (int) $provider->vendor_id,
                'Service provider status updated',
                'Your service-provider status is '.$status.'.',
                [
                    'type' => 'service_provider_status',
                    'status' => $status,
                    'notes' => $notes,
                    'outstanding_setup' => $missing,
                ]
            );
        }

        return $missing;
    }

    /**
     * @return string[]
     */
    public function outstandingSetup(UrbanGoodzServiceProvider $provider): array
    {
        $missing = [];
        if (! $provider->submitted_at) {
            $missing[] = 'onboarding_not_submitted';
        }
        if (! $provider->services()->where('is_active', true)->exists()) {
            $missing[] = 'no_active_services';
        }
        if (! $provider->availability()->where('is_active', true)->exists()) {
            $missing[] = 'no_active_availability';
        }
        if (in_array('mobile', $provider->location_modes ?? [], true)
            && ! $provider->areas()->where('is_active', true)->exists()) {
            $missing[] = 'no_active_service_area';
        }

        return $missing;
    }

    /**
     * Give a provider with no store a vendor-app login.
     *
     * A waiting provider is approved for sign-in only. is_verified is left
     * alone, so customers do not see the provider until an admin approves the
     * listing itself. A suspended or rejected provider stays that way.
     */
    public function createLogin(UrbanGoodzServiceProvider $provider, string $email, string $phone, string $password): Vendor
    {
        return DB::transaction(function () use ($provider, $email, $phone, $password) {
            [$first, $last] = array_pad(explode(' ', trim($provider->contact_name ?: $provider->business_name), 2), 2, null);

            $vendor = new Vendor();
            $vendor->f_name = mb_substr($first, 0, 100);
            $vendor->l_name = $last ? mb_substr($last, 0, 100) : null;
            $vendor->email = $email;
            $vendor->phone = $phone;
            $vendor->password = bcrypt($password);
            $vendor->status = 1;
            $vendor->save();

            $provider->vendor_id = $vendor->id;
            if (($provider->approval_status ?? 'pending') === 'pending') {
                $provider->approval_status = 'approved';
                $provider->approved_at = now();
            }
            $provider->save();

            return $vendor;
        });
    }
}
