<?php

namespace Tests\Feature;

use App\Http\Middleware\ActivationCheckMiddleware;
use App\Models\Admin;
use App\Models\AdminRole;
use App\Models\Store;
use App\Models\UrbanGoodzServiceProvider;
use App\Models\Vendor;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * A service provider with no store had no way to get a login: no sign-up page
 * and no admin button. These cover the admin screens that now do it.
 */
class AdminServiceProviderLoginTest extends TestCase
{
    use DatabaseTransactions;

    private const PASSWORD = 'Str0ng!pass';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ActivationCheckMiddleware::class);
    }

    private function asAdmin(int $roleId = 1): self
    {
        $admin = Admin::create([
            'f_name' => 'Provider', 'l_name' => 'Admin', 'role_id' => $roleId, 'is_logged_in' => 1,
            'email' => 'provider-admin-'.Str::random(8).'@example.test',
            'phone' => '1'.random_int(1000000000, 1999999999), 'password' => bcrypt('password'),
        ]);
        $admin->login_remember_token = 'token';
        $admin->save();

        return $this->actingAs($admin, 'admin')->withSession(['login_remember_token' => 'token']);
    }

    private function provider(array $overrides = []): UrbanGoodzServiceProvider
    {
        return UrbanGoodzServiceProvider::create($overrides + [
            'business_name' => 'Fades by Marcus', 'slug' => 'fades-'.Str::lower(Str::random(8)),
            'contact_name' => 'Marcus Lee', 'approval_status' => 'pending',
            'is_verified' => false, 'is_active' => true, 'service_areas' => ['Dallas', 'Plano'],
        ]);
    }

    private function credentials(array $overrides = []): array
    {
        return $overrides + [
            'login_email' => 'marcus-'.Str::lower(Str::random(8)).'@example.test',
            'login_phone' => '1'.random_int(1000000000, 1999999999),
            'password' => self::PASSWORD,
        ];
    }

    private function appLogin(string $email, string $password = self::PASSWORD)
    {
        return $this->postJson('/api/v1/auth/vendor/login', [
            'email' => $email, 'password' => $password, 'vendor_type' => 'owner',
        ]);
    }

    public function test_admin_creates_a_provider_who_can_sign_in_to_the_vendor_app(): void
    {
        $login = $this->credentials();
        $slug = 'new-provider-'.Str::lower(Str::random(8));

        $this->asAdmin()->post(route('admin.urban-goodz.service-providers.store'), $login + [
            'business_name' => 'New Provider', 'slug' => $slug, 'contact_name' => 'Dana Cole',
            'service_areas' => "Dallas\r\n\r\nPlano", 'is_active' => 1, 'create_login' => 1,
        ])->assertSessionHasNoErrors()->assertRedirect();

        $provider = UrbanGoodzServiceProvider::where('slug', $slug)->firstOrFail();
        $this->assertSame('approved', $provider->approval_status);
        $this->assertFalse($provider->is_verified, 'a login must not publish the provider to customers');
        $this->assertSame(['Dallas', 'Plano'], $provider->service_areas);
        $this->assertSame('Dana', $provider->vendor->f_name);

        $token = $this->appLogin($login['login_email'])->assertOk()->json('token');
        $this->withHeaders(['Authorization' => "Bearer {$token}", 'vendorType' => 'owner'])
            ->getJson('/api/v1/vendor/service-bookings/profile')->assertOk();
    }

    public function test_creating_a_provider_without_a_login_still_works(): void
    {
        $slug = 'no-login-'.Str::lower(Str::random(8));
        $this->asAdmin()->post(route('admin.urban-goodz.service-providers.store'), [
            'business_name' => 'No Login', 'slug' => $slug,
        ])->assertSessionHasNoErrors();

        $this->assertNull(UrbanGoodzServiceProvider::where('slug', $slug)->firstOrFail()->vendor_id);
    }

    public function test_bad_login_details_create_nothing_and_never_reach_the_session(): void
    {
        $vendors = Vendor::count();
        $slug = 'bad-login-'.Str::lower(Str::random(8));

        $this->asAdmin()->post(route('admin.urban-goodz.service-providers.store'), $this->credentials(['password' => 'weak']) + [
            'business_name' => 'Bad', 'slug' => $slug, 'create_login' => 1,
        ])->assertSessionHasErrors('password');

        $this->assertNull(session()->getOldInput('password'));
        $this->assertSame($vendors, Vendor::count());
        $this->assertFalse(UrbanGoodzServiceProvider::where('slug', $slug)->exists());
    }

    public function test_login_can_be_added_later_and_an_email_in_use_is_refused(): void
    {
        $first = $this->provider();
        $login = $this->credentials();
        $this->asAdmin()->post(route('admin.urban-goodz.service-providers.login', $first->id), $login)
            ->assertSessionHasNoErrors();
        $this->appLogin($login['login_email'])->assertOk();

        $second = $this->provider();
        $this->asAdmin()->post(
            route('admin.urban-goodz.service-providers.login', $second->id),
            $this->credentials(['login_email' => $login['login_email']])
        )->assertSessionHasErrors('login_email');
        $this->assertNull($second->fresh()->vendor_id);
    }

    public function test_a_suspended_provider_does_not_get_in_by_being_given_a_login(): void
    {
        $provider = $this->provider(['approval_status' => 'suspended']);
        $login = $this->credentials();
        $this->asAdmin()->post(route('admin.urban-goodz.service-providers.login', $provider->id), $login);

        $this->assertSame('suspended', $provider->fresh()->approval_status);
        $this->appLogin($login['login_email'])->assertStatus(403);
    }

    public function test_setting_a_new_password_replaces_the_old_one_and_signs_devices_out(): void
    {
        $provider = $this->provider();
        $login = $this->credentials();
        $this->asAdmin()->post(route('admin.urban-goodz.service-providers.login', $provider->id), $login);
        $this->appLogin($login['login_email'])->assertOk();

        $this->asAdmin()->post(route('admin.urban-goodz.service-providers.login', $provider->id), ['password' => 'N3w!passw'])
            ->assertSessionHasNoErrors();

        $this->assertNull($provider->fresh()->vendor->auth_token);
        $this->appLogin($login['login_email'])->assertStatus(401);
        $this->appLogin($login['login_email'], 'N3w!passw')->assertOk();
    }

    public function test_a_store_owners_password_cannot_be_changed_here(): void
    {
        $vendor = Vendor::create([
            'f_name' => 'Store', 'l_name' => 'Owner', 'status' => 1, 'password' => bcrypt(self::PASSWORD),
            'email' => 'owner-'.Str::random(8).'@example.test', 'phone' => '1'.random_int(1000000000, 1999999999),
        ]);
        $zone = DB::table('zones')->insertGetId([
            'name' => 'Owner Zone '.Str::random(6), 'status' => 1,
            'coordinates' => DB::raw("ST_GeomFromText('POLYGON((0 0, 0 1, 1 1, 1 0, 0 0))')"),
        ]);
        $module = DB::table('modules')->insertGetId(['module_name' => 'Owner Food', 'module_type' => 'food', 'status' => 1]);
        Store::create([
            'vendor_id' => $vendor->id, 'name' => 'Owner Store', 'phone' => '2'.random_int(100000000, 199999999),
            'logo' => 'x.png', 'address' => 'x', 'latitude' => 29.7, 'longitude' => -95.3,
            'zone_id' => $zone, 'module_id' => $module, 'status' => 1,
        ]);
        $hash = $vendor->password;

        $this->asAdmin()->post(
            route('admin.urban-goodz.service-providers.login', $this->provider(['vendor_id' => $vendor->id])->id),
            ['password' => 'N3w!passw']
        )->assertForbidden();
        $this->assertSame($hash, $vendor->fresh()->password);
    }

    public function test_approve_and_suspend_buttons_work(): void
    {
        $provider = $this->provider();
        $url = route('admin.urban-goodz.service-providers.approval', $provider->id);

        $this->asAdmin()->post($url, ['status' => 'approved']);
        $provider->refresh();
        $this->assertSame('approved', $provider->approval_status);
        $this->assertTrue($provider->is_verified);

        $this->asAdmin()->post($url, ['status' => 'suspended']);
        $provider->refresh();
        $this->assertFalse($provider->is_verified);
        $this->assertFalse($provider->is_active);
    }

    public function test_unticking_active_on_the_edit_form_deactivates(): void
    {
        $provider = $this->provider();
        $this->asAdmin()->put(route('admin.urban-goodz.service-providers.update', $provider->id), [
            'business_name' => $provider->business_name, 'slug' => $provider->slug, 'service_areas' => 'Dallas',
        ])->assertSessionHasNoErrors();

        $this->assertFalse($provider->fresh()->is_active);
    }

    public function test_admin_without_the_permission_changes_nothing(): void
    {
        $role = AdminRole::create(['name' => 'View only', 'modules' => json_encode(['urban_goodz_view']), 'status' => 1]);
        $provider = $this->provider();
        $login = $this->credentials();

        $this->asAdmin($role->id);
        $this->post(route('admin.urban-goodz.service-providers.login', $provider->id), $login);
        $this->post(route('admin.urban-goodz.service-providers.approval', $provider->id), ['status' => 'approved']);
        $this->get(route('admin.urban-goodz.service-providers.status', [$provider->id, 0]));

        $provider->refresh();
        $this->assertNull($provider->vendor_id);
        $this->assertSame('pending', $provider->approval_status);
        $this->assertTrue($provider->is_active);
    }

    public function test_screens_render(): void
    {
        $provider = $this->provider();
        $this->asAdmin();
        $this->get(route('admin.urban-goodz.vendors.index'))->assertOk()
            ->assertSee('href="'.route('admin.urban-goodz.service-providers.index').'"', false);
        $this->get(route('admin.urban-goodz.service-providers.index'))->assertOk()->assertSee('Approval');
        $this->get(route('admin.urban-goodz.service-providers.create'))->assertOk()->assertSee('create_login');
        $this->get(route('admin.urban-goodz.service-providers.edit', $provider->id))->assertOk();
        $this->get(route('admin.urban-goodz.service-providers.show', $provider->id))->assertOk()
            ->assertSee('Create login')->assertSee('Approve');
    }
}
