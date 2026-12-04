<?php

namespace Tests\Feature;

use App\Contracts\Repositories\DeliveryManRepositoryInterface;
use App\Models\DeliveryMan;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/** The admin "New" tab must list every pending driver application, whatever the driver's type or zone. */
class PendingDriverApplicationsListTest extends TestCase
{
    use DatabaseTransactions;

    public function test_a_pending_application_without_zone_wise_type_is_listed(): void
    {
        $d = DeliveryMan::create([
            'f_name' => 'Pending', 'l_name' => 'Applicant', 'phone' => '+1555'.random_int(1000000, 9999999),
            'email' => 'pending-'.uniqid().'@urbangoodz.test', 'password' => bcrypt('x'),
            'auth_token' => 'tok-'.bin2hex(random_bytes(8)), 'application_status' => 'pending', 'type' => 'freelancer',
        ]);

        $ids = app(DeliveryManRepositoryInterface::class)
            ->getZoneWiseListWhere('all', null, ['application_status' => 'pending'], [], 'all')
            ->pluck('id')->all();

        $this->assertContains($d->id, $ids);
    }
}
