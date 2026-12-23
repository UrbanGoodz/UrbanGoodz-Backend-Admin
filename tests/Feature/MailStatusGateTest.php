<?php

namespace Tests\Feature;

use App\Http\Controllers\Admin\BusinessSettingsController;
use App\Http\Middleware\ActivationCheckMiddleware;
use App\Mail\PasswordResetMail;
use App\Models\BusinessSetting;
use App\Models\Vendor;
use App\Providers\ConfigServiceProvider;
use App\Services\MailRuntimeConfiguration;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * config('mail.status') gates every transactional email but was never set
 * from the saved mail configuration, so the admin switch did nothing and
 * vendors asking for a password reset were told a code was sent when none was.
 */
class MailStatusGateTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware([ActivationCheckMiddleware::class, ThrottleRequests::class]);
        Mail::fake();
    }

    private function saveMailConfig(int $status, array $extra = []): void
    {
        BusinessSetting::updateOrCreate(['key' => 'mail_config'], ['value' => json_encode($extra + [
            'status' => $status, 'driver' => 'smtp', 'host' => 'smtp.example.test', 'port' => 587,
            'username' => 'mailer', 'password' => app(MailRuntimeConfiguration::class)->encryptPassword('secret'),
            'encryption' => 'tls', 'email_id' => 'no-reply@example.test', 'name' => 'Urban Goodz',
        ])]);

        // What a fresh request does with the saved row.
        (new ConfigServiceProvider($this->app))->boot();
    }

    private function requestReset(): Vendor
    {
        $vendor = Vendor::create([
            'f_name' => 'Mail', 'l_name' => 'Gate', 'status' => 1,
            'phone' => '1'.random_int(1000000000, 1999999999),
            'email' => 'mail-gate-'.Str::lower(Str::random(10)).'@example.test',
            'password' => bcrypt('password123'),
        ]);
        $this->postJson('/api/v1/auth/vendor/forgot-password', ['email' => $vendor->email])->assertOk();

        return $vendor;
    }

    public function test_reset_code_is_emailed_when_admin_has_email_on(): void
    {
        $this->saveMailConfig(1);
        $vendor = $this->requestReset();

        Mail::assertSent(PasswordResetMail::class, fn ($mail) => $mail->hasTo($vendor->email));
    }

    public function test_no_email_is_sent_when_admin_has_email_off(): void
    {
        $this->saveMailConfig(0);
        $this->requestReset();

        Mail::assertNothingSent();
    }

    public function test_flipping_the_switch_keeps_the_other_smtp_settings(): void
    {
        $this->saveMailConfig(0, ['timeout' => 12, 'local_domain' => 'example.test']);

        app(BusinessSettingsController::class)->mail_config_status(Request::create('/', 'POST', ['status' => 1]));

        $saved = json_decode(BusinessSetting::where('key', 'mail_config')->value('value'), true);
        $this->assertEquals(1, $saved['status']);
        $this->assertSame(12, $saved['timeout']);
        $this->assertSame('example.test', $saved['local_domain']);
    }
}
