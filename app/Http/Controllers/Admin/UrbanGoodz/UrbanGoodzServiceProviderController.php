<?php

namespace App\Http\Controllers\Admin\UrbanGoodz;

use App\CentralLogics\Helpers;
use App\Http\Controllers\Controller;
use App\Models\UrbanGoodzServiceProvider;
use App\Services\ServiceBookings\ServiceProviderAccountService;
use Brian2694\Toastr\Facades\Toastr;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

class UrbanGoodzServiceProviderController extends Controller
{
    public function index(Request $request)
    {
        $query = UrbanGoodzServiceProvider::query();

        if ($request->filled('search')) {
            $query->where(function ($q) use ($request) {
                $q->where('business_name', 'like', '%' . $request->search . '%')
                    ->orWhere('contact_name', 'like', '%' . $request->search . '%')
                    ->orWhere('email', 'like', '%' . $request->search . '%');
            });
        }

        if ($request->filled('service_category')) {
            $query->where('service_category', $request->service_category);
        }

        $providers = $query->orderByDesc('created_at')->paginate(25)->appends($request->query());

        return view('admin-views.urban-goodz.service-providers.index', compact('providers'));
    }

    public function show($id, ServiceProviderAccountService $accounts)
    {
        $provider = UrbanGoodzServiceProvider::with('vendor')->findOrFail($id);
        $outstanding = $accounts->outstandingSetup($provider);
        $hasStore = (bool) $provider->vendor?->stores()->exists();

        return view('admin-views.urban-goodz.service-providers.show', compact('provider', 'outstanding', 'hasStore'));
    }

    public function create()
    {
        return view('admin-views.urban-goodz.service-providers.create');
    }

    public function store(Request $request, ServiceProviderAccountService $accounts)
    {
        if (!Helpers::module_permission_check('urban_goodz_service_provider_manage')) {
            Toastr::error(translate('messages.access_denied'));
            return back();
        }

        $data = $request->validate([
            'business_name' => ['required', 'string', 'max:255'],
            'slug' => ['required', 'string', 'max:255', 'alpha_dash', Rule::unique('urban_goodz_service_providers', 'slug')],
            'contact_name' => ['nullable', 'string', 'max:255'],
            'email' => ['nullable', 'email', 'max:255'],
            'phone' => ['nullable', 'string', 'max:50'],
            'service_category' => ['nullable', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
            'service_areas' => ['nullable', 'string'],
        ]);

        $data['is_verified'] = $request->boolean('is_verified');
        $data['is_active'] = $request->boolean('is_active');
        $data['service_areas'] = $this->parseServiceAreas($data['service_areas'] ?? null);

        $login = $request->boolean('create_login') ? $this->validateLogin($request) : null;

        // One transaction: a login that cannot be saved must not leave a half-made provider.
        DB::transaction(function () use ($data, $login, $accounts) {
            $provider = UrbanGoodzServiceProvider::create($data);
            if ($login) {
                $accounts->createLogin($provider, $login['login_email'], $login['login_phone'], $login['password']);
            }
        });

        return redirect()->route('admin.urban-goodz.service-providers.index')
            ->with('success', translate('Service provider created successfully.'));
    }

    public function edit($id)
    {
        $provider = UrbanGoodzServiceProvider::findOrFail($id);

        return view('admin-views.urban-goodz.service-providers.edit', compact('provider'));
    }

    public function update(Request $request, $id)
    {
        if (!Helpers::module_permission_check('urban_goodz_service_provider_manage')) {
            Toastr::error(translate('messages.access_denied'));
            return back();
        }

        $provider = UrbanGoodzServiceProvider::findOrFail($id);

        $data = $request->validate([
            'business_name' => ['required', 'string', 'max:255'],
            'slug' => ['required', 'string', 'max:255', 'alpha_dash', Rule::unique('urban_goodz_service_providers', 'slug')->ignore($provider->id)],
            'contact_name' => ['nullable', 'string', 'max:255'],
            'email' => ['nullable', 'email', 'max:255'],
            'phone' => ['nullable', 'string', 'max:50'],
            'service_category' => ['nullable', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
            'service_areas' => ['nullable', 'string'],
        ]);

        $data['is_verified'] = $request->boolean('is_verified');
        $data['is_active'] = $request->boolean('is_active');
        $data['service_areas'] = $this->parseServiceAreas($data['service_areas'] ?? null);

        $provider->update($data);

        return redirect()->route('admin.urban-goodz.service-providers.index')
            ->with('success', translate('Service provider updated successfully.'));
    }

    public function destroy($id)
    {
        if (!Helpers::module_permission_check('urban_goodz_service_provider_manage')) {
            Toastr::error(translate('messages.access_denied'));
            return back();
        }

        $provider = UrbanGoodzServiceProvider::findOrFail($id);
        $provider->delete();

        return back()->with('success', translate('Service provider deleted successfully.'));
    }

    public function status($id, $status)
    {
        if (!Helpers::module_permission_check('urban_goodz_service_provider_manage')) {
            Toastr::error(translate('messages.access_denied'));
            return back();
        }

        $provider = UrbanGoodzServiceProvider::findOrFail($id);
        $provider->is_active = $status === '1';
        $provider->save();

        return back()->with('success', translate('Service provider status updated successfully.'));
    }

    public function approval(Request $request, $id, ServiceProviderAccountService $accounts)
    {
        if (!Helpers::module_permission_check('urban_goodz_service_provider_manage')) {
            Toastr::error(translate('messages.access_denied'));
            return back();
        }

        $data = $request->validate(['status' => ['required', Rule::in(ServiceProviderAccountService::STATUSES)]]);
        $accounts->setApprovalStatus(UrbanGoodzServiceProvider::findOrFail($id), $data['status']);
        Toastr::success(translate('Service provider status updated successfully.'));

        return back();
    }

    /**
     * Create the provider's vendor-app login, or set a new password on it.
     */
    public function login(Request $request, $id, ServiceProviderAccountService $accounts)
    {
        if (!Helpers::module_permission_check('urban_goodz_service_provider_manage')) {
            Toastr::error(translate('messages.access_denied'));
            return back();
        }

        $provider = UrbanGoodzServiceProvider::with('vendor')->findOrFail($id);

        if ($provider->vendor) {
            // Store owners' passwords belong to the store screens and their own permission.
            abort_if($provider->vendor->stores()->exists(), 403, 'This login belongs to a store owner.');

            $data = $request->validate(['password' => $this->passwordRules()]);
            $provider->vendor->password = bcrypt($data['password']);
            $provider->vendor->auth_token = null; // sign out devices using the old password
            $provider->vendor->save();
            Toastr::success(translate('Password updated successfully.'));

            return back();
        }

        $login = $this->validateLogin($request);
        $accounts->createLogin($provider, $login['login_email'], $login['login_phone'], $login['password']);
        Toastr::success(translate('App login created successfully.'));

        return back();
    }

    private function validateLogin(Request $request): array
    {
        return $request->validate([
            'login_email' => ['required', 'email', 'max:100', Rule::unique('vendors', 'email')],
            'login_phone' => ['required', 'regex:/^([0-9\s\-\+\(\)]*)$/', 'min:10', 'max:20', Rule::unique('vendors', 'phone')],
            'password' => $this->passwordRules(),
        ]);
    }

    /** Same strength rules as a store owner's password. */
    private function passwordRules(): array
    {
        return ['required', 'regex:/^\S+$/', Password::min(8)->mixedCase()->letters()->numbers()->symbols()];
    }

    private function parseServiceAreas(?string $areas): array
    {
        return array_values(array_filter(array_map('trim', explode("\n", (string) $areas)), fn ($area) => $area !== ''));
    }
}
