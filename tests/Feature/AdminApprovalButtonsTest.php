<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * Approve / Deny on the driver pages did nothing: the page's own POST version of request_alert() collided with the
 * layout's global request_alert(), which navigates with a GET to POST-only routes. The page versions are now named
 * postRequestAlert() and submit the form natively.
 */
class AdminApprovalButtonsTest extends TestCase
{
    public function test_driver_pages_use_their_own_post_alert_and_do_not_redefine_the_global_one(): void
    {
        foreach (['new', 'deny', 'view/info'] as $page) {
            $src = file_get_contents(resource_path("views/admin-views/delivery-man/{$page}.blade.php"));
            $this->assertStringNotContainsString('function request_alert(', $src, "{$page} must not redefine request_alert");
            $this->assertStringContainsString('function postRequestAlert(', $src);
            $this->assertStringContainsString(".get(0).submit()", $src, 'native submit, not a jQuery trigger');
        }

        $js = file_get_contents(public_path('assets/admin/js/view-pages/deliveryman-new-denied-list.js'));
        $this->assertStringContainsString('postRequestAlert(url, message)', $js);
        $this->assertStringNotContainsString('    request_alert(url, message)', $js);
    }

    public function test_the_vendor_header_posts_its_approval_form_natively(): void
    {
        $src = file_get_contents(resource_path('views/admin-views/vendor/view/partials/_header.blade.php'));
        $this->assertStringNotContainsString(".trigger('submit')", $src);
        $this->assertStringContainsString('.get(0).submit()', $src);
    }
}
