<?php

namespace Tests\Feature;

use App\Console\Commands\ReplaceLegacyBranding;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Finder\Finder;
use Tests\TestCase;

class LegacyBrandingTest extends TestCase
{
    use DatabaseTransactions;

    public function test_saved_wording_and_demo_links_become_urban_goodz(): void
    {
        config(['app.url' => 'https://shop.example.test/']);

        $this->assertSame('© 2023 Urban Goodz. All rights reserved.', ReplaceLegacyBranding::rebrand('© 2023 6amMart. All rights reserved.'));
        $this->assertSame('$Urban Goodz$ and Urban Goodz', ReplaceLegacyBranding::rebrand('$6amMart$ and 6am Mart'));
        $this->assertSame('https://shop.example.test/vendor/apply', ReplaceLegacyBranding::rebrand('https://6ammart-admin.6amtech.com/store/apply'));
        $this->assertSame('https://shop.example.test/', ReplaceLegacyBranding::rebrand('https://6ammart-react.6amtech.com/'));

        $json = ReplaceLegacyBranding::rebrand('{"web_app_url":"https:\/\/urban-goodz-web.6amtech.com\/"}');
        $this->assertSame('https://shop.example.test/', json_decode($json, true)['web_app_url']);
    }

    public function test_app_ids_and_addresses_are_not_rewritten(): void
    {
        foreach (['com.sixamtech.sixam_mart_user', 'help@6ammart.com', 'https://6ammart.example.com/x', 'topic_6ammart_all'] as $value) {
            $this->assertSame($value, ReplaceLegacyBranding::rebrand($value));
        }
    }

    public function test_command_only_lists_until_told_to_apply_and_never_writes_credentials(): void
    {
        $setting = DB::table('data_settings')->insertGetId(['key' => 'fixed_header_title', 'value' => '6amMart', 'type' => 'flutter_landing_page']);
        $secret = DB::table('business_settings')->insertGetId(['key' => 'legacy_brand_test_config', 'value' => '{"password":"6amMart"}']);
        $value = fn (string $table, int $id) => DB::table($table)->where('id', $id)->value('value');

        $this->artisan('urban-goodz:replace-legacy-branding')->assertSuccessful();
        $this->assertSame('6amMart', $value('data_settings', $setting));

        $this->artisan('urban-goodz:replace-legacy-branding', ['--apply' => true])
            ->expectsOutputToContain("business_settings #{$secret} value (legacy_brand_test_config)")
            ->doesntExpectOutputToContain('password')
            ->assertSuccessful();
        $this->assertSame('Urban Goodz', $value('data_settings', $setting));
        $this->assertSame('{"password":"6amMart"}', $value('business_settings', $secret));
    }

    public function test_no_screen_email_or_translation_shows_the_old_name(): void
    {
        $files = Finder::create()->files()->name('*.php')
            ->in([resource_path('views'), resource_path('lang'), base_path('Modules/Rental/Resources')]);
        $found = [];

        foreach ($files as $file) {
            $visible = preg_replace('/\{\{--.*?--\}\}/s', '', $file->getContents());
            if (preg_match('/6 ?am ?mart|6amtech|sixam|sixvalley|stackfood/i', $visible)) {
                $found[] = $file->getPathname();
            }
        }

        $this->assertSame([], $found);
    }
}
