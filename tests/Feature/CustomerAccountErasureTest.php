<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\User;
use App\Services\CustomerAccountErasure;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Passport\Passport;
use Tests\TestCase;

/**
 * Two made-up customers get the same data. One deletes their account; the other must not lose a thing.
 */
class CustomerAccountErasureTest extends TestCase
{
    use DatabaseTransactions;

    private const URL = '/api/v1/customer/remove-account';

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Storage::fake('public');
    }

    // ---------------------------------------------------------------- helpers

    private function customer(string $tag, array $extra = []): User
    {
        $id = DB::table('users')->insertGetId(array_merge([
            'f_name' => "{$tag}first", 'l_name' => "{$tag}last", 'phone' => '+1999' . random_int(1000000, 9999999),
            'email' => strtolower($tag) . Str::lower(Str::random(6)) . '@example.test', 'password' => bcrypt('x'), 'image' => "{$tag}-face.webp",
            'is_phone_verified' => 1, 'is_email_verified' => 1, 'created_at' => now(), 'updated_at' => now(),
        ], $extra));

        return User::findOrFail($id);
    }

    /** Inserts only the columns this database has: the test copy and the live one differ slightly. */
    public function row(string $table, array $values): int
    {
        $columns = array_flip(Schema::getColumnListing($table));
        $values += ['created_at' => now(), 'updated_at' => now()];

        // Shops, zones and vehicles are irrelevant here; the checks are on again before anything is deleted.
        DB::statement('SET FOREIGN_KEY_CHECKS=0');
        try {
            return (int) DB::table($table)->insertGetId(array_intersect_key($values, $columns));
        } finally {
            DB::statement('SET FOREIGN_KEY_CHECKS=1');
        }
    }

    private function photo(string $disk, string $path): string
    {
        Storage::disk($disk)->put($path, 'photo');

        return $path;
    }

    public function order(User|int $user, array $extra = []): int
    {
        return $this->row('orders', array_merge([
            'user_id' => is_int($user) ? $user : $user->id, 'is_guest' => 0, 'order_amount' => 25, 'order_status' => 'delivered', 'payment_status' => 'paid',
            'order_type' => 'delivery', 'store_id' => 1, 'module_id' => 1, 'zone_id' => 1, 'callback' => '', 'processing_time' => '', 'tax_percentage' => 0,
        ], $extra));
    }

    public function rescue(array $extra): int
    {
        return $this->row('urban_goodz_stranded_requests', array_merge([
            'uuid' => (string) Str::uuid(), 'request_number' => 'ST-ER-' . Str::upper(Str::random(8)), 'service_id' => 1, 'service_slug' => 'dead-battery',
            'status' => 'completed', 'escrow_status' => 'none', 'help_request_fee_status' => 'paid', 'currency' => 'USD', 'latitude' => 29.76041, 'longitude' => -95.36981,
        ], $extra));
    }

    private function offer(int $request, User $helper, array $extra = []): int
    {
        return $this->row('urban_goodz_stranded_offers', array_merge(['request_id' => $request, 'responder_id' => $helper->id, 'responder_type' => 'samaritan',
            'broadcast_round' => 1, 'status' => 'selected', 'selected_at' => now()], $extra));
    }

    private function licence(User $user, string $role, string $tag): array
    {
        $front = $this->photo('local', "stranded/verifications/{$user->id}/{$role}/front_{$tag}.jpg");
        $old = $this->photo('local', "stranded/verifications/{$user->id}/{$role}/front_{$tag}_older.jpg");
        $this->row('urban_goodz_stranded_verifications', ['user_id' => $user->id, 'role' => $role, 'license_front_path' => $front,
            'full_name' => "{$tag}first {$tag}last", 'date_of_birth' => '1990-01-01', 'license_last_four' => '1234', 'status' => 'approved']);

        return [$front, $old];
    }

    /** Fills every area the erasure covers. $tag appears in every private value. */
    private function fill(User $u, string $tag): array
    {
        $files = [['public', $this->photo('public', "profile/{$u->image}")]];
        $private = "{$tag}private";
        $address = json_encode(['contact_person_name' => "{$tag}first", 'contact_person_number' => $u->phone, 'contact_person_email' => $u->email,
            'address' => "{$private} street", 'road' => $private, 'house' => $private, 'floor' => $private, 'latitude' => '29.76041', 'longitude' => '-95.36981']);

        $this->row('storages', ['data_type' => User::class, 'data_id' => (string) $u->id, 'key' => 'image', 'value' => 'public']);
        $this->row('customer_addresses', ['user_id' => $u->id, 'contact_person_name' => "{$tag}first", 'contact_person_number' => $u->phone, 'address_type' => 'home', 'address' => $private, 'zone_id' => 1]);
        $this->row('carts', ['user_id' => $u->id, 'is_guest' => 0, 'module_id' => 1, 'item_id' => 1, 'item_type' => 'x', 'price' => 1, 'quantity' => 1]);
        $this->row('user_notifications', ['user_id' => $u->id, 'title' => $private, 'data' => json_encode(['title' => $private]), 'status' => 1]);
        $this->row('phone_verifications', ['phone' => $u->phone, 'token' => '1', 'code' => '1']);
        $this->row('newsletters', ['email' => $u->email]);

        $files[] = ['public', $this->photo('public', "order/saved_files/{$tag}-rx.webp")];
        $this->row('user_files', ['user_id' => $u->id, 'file_name' => "{$tag}-rx.webp", 'storage' => 'public', 'type' => 'prescription']);

        $files[] = ['public', $this->photo('public', "order/{$tag}-rx-copy.webp")];
        $orderId = $this->order($u, ['delivery_address' => $address, 'receiver_details' => $address, 'order_note' => $private, 'delivery_instruction' => $private,
            'order_attachment' => json_encode([['img' => "{$tag}-rx-copy.webp", 'storage' => 'public']])]);
        $files[] = ['public', $this->photo('public', "refund/{$tag}-refund.webp")];
        $this->row('refunds', ['order_id' => $orderId, 'user_id' => $u->id, 'order_status' => 'delivered', 'refund_status' => 'approved', 'refund_method' => 'x', 'refund_amount' => 5,
            'customer_note' => $private, 'customer_reason' => $private, 'image' => json_encode([['img' => "{$tag}-refund.webp", 'storage' => 'public']])]);
        DB::table('payment_requests')->insert(['id' => (string) Str::uuid(), 'payer_id' => (string) $u->id, 'attribute' => 'order', 'attribute_id' => $orderId, 'is_paid' => 1, 'payment_amount' => 25,
            'payer_information' => json_encode(['name' => "{$tag}first", 'email' => $u->email, 'phone' => $u->phone]), 'created_at' => now(), 'updated_at' => now()]);
        $files[] = ['public', $this->photo('public', "review/{$tag}-review.webp")];
        $reviewId = $this->row('reviews', ['user_id' => $u->id, 'item_id' => 1, 'order_id' => $orderId, 'module_id' => 1, 'rating' => 5, 'comment' => 'Great food', 'attachment' => json_encode(["review/{$tag}-review.webp"])]);

        $infoId = $this->row('user_infos', ['user_id' => $u->id, 'f_name' => "{$tag}first", 'l_name' => "{$tag}last", 'phone' => $u->phone, 'email' => $u->email]);
        $driverInfo = $this->row('user_infos', ['deliveryman_id' => 987654, 'f_name' => 'Some', 'l_name' => 'Driver', 'phone' => '+1888' . random_int(1000000, 9999999)]);
        $chat = $this->row('conversations', ['sender_id' => $infoId, 'sender_type' => 'customer', 'receiver_id' => $driverInfo, 'receiver_type' => 'delivery_man']);
        $files[] = ['public', $this->photo('public', "conversation/{$tag}-chat.webp")];
        $this->row('messages', ['conversation_id' => $chat, 'sender_id' => $infoId, 'message' => $private, 'file' => json_encode([['img' => "{$tag}-chat.webp", 'storage' => 'public']])]);
        $this->row('messages', ['conversation_id' => $chat, 'sender_id' => $driverInfo, 'message' => "Hi {$tag}first, I am at {$private}"]);

        $this->row('urban_goodz_ai_conversations', ['customer_id' => $u->id, 'query_text' => $private, 'source' => 'app', 'status' => 'new']);
        $this->row('ai_companion_contexts', ['user_id' => $u->id, 'session_id' => $private, 'conversation_context' => json_encode([$private])]);

        $profile = $this->row('fashion_fit_profiles', ['uuid' => (string) Str::uuid(), 'customer_id' => $u->id, 'name' => $private, 'units' => 'in', 'calibration_height' => 70]);
        $this->row('fashion_fit_measurements', ['profile_id' => $profile, 'name' => 'waist', 'value' => 33, 'unit' => 'in', 'source' => 'ai']);
        foreach (['linked', 'loose'] as $kind) {
            $path = $this->photo('local', "urban_goodz/fashion_fit/measurement_profiles/{$u->id}/front/{$tag}-{$kind}.jpg");
            $files[] = ['local', $path];
            $fileId = $this->row('urban_goodz_files', ['file_category' => 'fashion_fit_photo_front', 'original_name' => "{$private}.jpg", 'stored_path' => $path, 'disk' => 'local', 'uploaded_by' => $u->id,
                'deleted_at' => $kind === 'loose' ? now() : null]);
            if ($kind === 'linked') {
                $this->row('fashion_fit_photos', ['uuid' => (string) Str::uuid(), 'profile_id' => $profile, 'customer_id' => $u->id, 'file_id' => $fileId, 'view' => 'front', 'deleted_at' => now()]);
            }
        }
        $fit = $this->row('fashion_fit_requests', ['uuid' => (string) Str::uuid(), 'profile_id' => $profile, 'customer_id' => $u->id, 'vendor_id' => 1, 'service_type' => 'x', 'garment_type' => 'x', 'notes' => $private, 'status' => 'submitted']);
        $measure = $this->row('urban_goodz_measurement_requests', ['customer_id' => $u->id, 'waist' => 33, 'item_wanted' => $private, 'source' => 'x', 'front_photo_path' => '/storage/measurements/1/other.jpg']);
        $files[] = ['public', $this->photo('public', "measurements/{$measure}/front_photo_1.jpg")];

        $rescue = $this->rescue(['user_id' => $u->id, 'address' => $private, 'vehicle_plate' => $private, 'notes' => $private, 'photos' => json_encode(['profile/someone-else.webp'])]);
        $files[] = ['local', $this->photo('local', "stranded/messages/{$rescue}/{$tag}.jpg")];
        $this->row('urban_goodz_stranded_messages', ['request_id' => $rescue, 'sender_role' => 'customer', 'sender_id' => $u->id, 'type' => 'photo', 'body' => $private, 'photo_path' => "stranded/messages/{$rescue}/{$tag}.jpg"]);
        foreach ($this->licence($u, 'customer', $tag) as $path) {
            $files[] = ['local', $path];
        }
        $this->row('urban_goodz_stranded_responders', ['user_id' => $u->id, 'responder_type' => 'samaritan', 'vehicle_plate' => $private, 'last_latitude' => 29.76, 'last_longitude' => -95.36]);
        $files[] = ['public', $this->photo('public', "stranded/responders/{$u->id}/{$tag}-older.webp")];

        $oa = $this->row('order_anywhere_requests', ['request_number' => 'OA-' . Str::upper(Str::random(8)), 'customer_id' => $u->id, 'customer_name' => "{$tag}first", 'customer_phone' => $u->phone, 'customer_email' => $u->email,
            'dropoff_address' => $private, 'status' => 'completed', 'payment_status' => 'captured', 'captured_amount' => 10,
            'metadata' => json_encode(['auto_routed' => true, 'contact_person_name' => "{$tag}first", 'delivery_address' => $private, 'contact_phone' => $u->phone, 'customer_notes' => $private, 'product_image' => 'keep-me'])]);
        $this->row('ai_copilot_recommendations', ['recommendation_type' => 'order_anywhere_triage', 'relatable_type' => 'App\Models\OrderAnywhereRequest', 'relatable_id' => $oa, 'suggested_action' => 'x', 'reason' => 'x',
            'metadata' => json_encode(['request_id' => $oa, 'customer_name' => "{$tag}first {$tag}last"])]);
        $this->row('ai_dispatches', ['uuid' => (string) Str::uuid(), 'order_id' => $orderId, 'customer_id' => $u->id, 'status' => 'completed', 'metadata' => json_encode(['order_amount' => 25, 'dropoff_address' => $address])]);
        $this->row('urban_goodz_activity_logs', ['loggable_type' => 'App\Models\OrderAnywhereRequest', 'loggable_id' => $oa, 'event' => 'created', 'metadata' => json_encode(['ip' => "{$private}-ip"]), 'causer_type' => User::class, 'causer_id' => $u->id]);

        $post = $this->row('urban_goodz_community_posts', ['user_id' => $u->id, 'title' => 'Hello', 'author_name' => "{$tag}first", 'author_email' => $u->email]);
        $this->row('urban_goodz_community_marketplace_items', ['user_id' => $u->id, 'title' => 'Bike', 'price' => 5, 'seller_name' => "{$tag}first", 'seller_contact' => $u->email]);
        $service = $this->row('urban_goodz_service_requests', ['user_id' => $u->id, 'cancellation_reason' => $private, 'customer_name' => "{$tag}first", 'customer_email' => $u->email, 'customer_phone' => $u->phone, 'description' => $private, 'status' => 'completed', 'service_type' => 'x']);
        $this->row('urban_goodz_service_booking_events', ['service_request_id' => $service, 'actor_type' => 'customer', 'actor_id' => $u->id, 'to_status' => 'canceled', 'metadata' => json_encode(['reason' => $private])]);
        $this->row('urban_goodz_book_anywhere_requests', ['request_number' => 'BA-' . Str::random(8), 'customer_id' => $u->id, 'service_name' => 'x', 'description' => $private, 'status' => 'pending', 'deleted_at' => now()]);

        $files[] = ['public', $this->photo('public', "creator-avatars/{$tag}.webp")];
        $creator = $this->row('urban_goodz_creator_profiles', ['user_id' => $u->id, 'handle' => "{$tag}handle", 'display_name' => "{$tag}first", 'bio' => $private, 'avatar_url' => "creator-avatars/{$tag}.webp"]);
        $this->row('urban_goodz_creator_earnings', ['creator_profile_id' => $creator, 'amount' => 9, 'status' => 'paid', 'type' => 'x', 'currency' => 'USD']);
        $files[] = ['public', $this->photo('public', "reels/videos/{$tag}.mp4")];
        $reel = $this->row('reels', ['creator_profile_id' => $creator, 'module_id' => 1, 'module_type' => 'food', 'description' => $private, 'video' => "reels/videos/{$tag}.mp4"]);

        // Approved from an application: nothing but the form's email leads back to the customer.
        $form = $this->row('urban_goodz_creator_applications', ['creator_name' => "{$tag}first", 'email' => $u->email, 'phone' => $u->phone, 'status' => 'approved', 'bio' => $private]);
        $this->row('urban_goodz_creator_profiles', ['creator_application_id' => $form, 'handle' => "{$tag}applied", 'display_name' => "{$tag}first", 'bio' => $private, 'is_approved' => 1, 'status' => 'approved']);

        $token = Str::random(80);
        DB::table('oauth_access_tokens')->insert(['id' => $token, 'user_id' => $u->id, 'client_id' => 1, 'revoked' => 0]);
        DB::table('oauth_refresh_tokens')->insert(['id' => Str::random(80), 'access_token_id' => $token, 'revoked' => 0]);

        return compact('files', 'orderId', 'reviewId', 'fit', 'rescue', 'oa', 'post', 'creator', 'reel', 'chat', 'infoId');
    }

    /** @return string[] table.column of every text value in the database that contains the needle */
    private function findEverywhere(string $needle): array
    {
        $hits = [];
        $columns = DB::select("select c.table_name t, c.column_name c from information_schema.columns c join information_schema.tables t on t.table_schema=c.table_schema and t.table_name=c.table_name and t.table_type='BASE TABLE'
            where c.table_schema=database() and c.data_type in ('char','varchar','text','mediumtext','longtext','json')");
        foreach (collect($columns)->groupBy('t') as $table => $cols) {
            foreach ($cols as $col) {
                if (DB::table($table)->whereRaw("cast(`{$col->c}` as char) like ?", ['%' . $needle . '%'])->exists()) {
                    $hits[] = "{$table}.{$col->c}";
                }
            }
        }

        return $hits;
    }

    private function deleteAs(User $user): \Illuminate\Testing\TestResponse
    {
        Passport::actingAs($user);

        return $this->postJson(self::URL, ['_method' => 'delete']);
    }

    private function assertBlocked(User $user, string $code): void
    {
        $this->deleteAs($user)->assertStatus(203)->assertJsonPath('errors.0.code', $code);
        $this->assertDatabaseHas('users', ['id' => $user->id]);
    }

    // ---------------------------------------------------------------- the main promise

    public function test_everything_personal_goes_and_the_other_customer_keeps_everything(): void
    {
        $gone = $this->customer('Zqgone');
        $stays = $this->customer('Zqstay', ['ref_by' => $gone->id]);
        $a = $this->fill($gone, 'Zqgone');
        $b = $this->fill($stays, 'Zqstay');
        $before = [];
        foreach (['Zqstay', $stays->phone, $stays->email] as $needle) {
            $before[$needle] = $this->findEverywhere($needle);
        }
        $this->assertGreaterThan(25, count($before['Zqstay']), 'the search must really see the seeded data');

        $this->deleteAs($gone)->assertStatus(200)->assertExactJson([]);

        // Nothing anywhere in the database still names the deleted customer.
        foreach (['Zqgone', $gone->phone, $gone->email] as $needle) {
            $this->assertSame([], $this->findEverywhere($needle), "still found: {$needle}");
        }
        foreach ($a['files'] as [$disk, $path]) {
            Storage::disk($disk)->assertMissing($path);
        }

        // The other customer lost nothing.
        foreach ($before as $needle => $places) {
            $this->assertSame($places, $this->findEverywhere($needle));
        }
        foreach ($b['files'] as [$disk, $path]) {
            Storage::disk($disk)->assertExists($path);
        }
        $this->assertNull(DB::table('users')->where('id', $stays->id)->value('ref_by'));

        // Business records stay, still usable.
        $order = DB::table('orders')->where('id', $a['orderId'])->first();
        $this->assertEquals(25, $order->order_amount);
        $address = json_decode($order->delivery_address, true);
        $this->assertSame('Deleted customer', $address['contact_person_name']);
        $this->assertSame('', $address['contact_person_number'], 'invoices read this key directly');
        $this->assertSame('29.8', $address['latitude']);
        $this->assertDatabaseHas('refunds', ['order_id' => $a['orderId'], 'refund_amount' => 5]);
        $this->assertDatabaseHas('reviews', ['id' => $a['reviewId'], 'comment' => 'Great food']);
        $this->assertDatabaseHas('urban_goodz_creator_earnings', ['creator_profile_id' => $a['creator'], 'amount' => 9]);
        $this->assertDatabaseHas('order_anywhere_requests', ['id' => $a['oa'], 'captured_amount' => 10]);
        $this->assertStringContainsString('keep-me', DB::table('order_anywhere_requests')->where('id', $a['oa'])->value('metadata'));
        $this->assertDatabaseHas('fashion_fit_requests', ['id' => $a['fit'], 'status' => 'canceled']);
        $this->assertDatabaseHas('urban_goodz_community_posts', ['id' => $a['post'], 'author_name' => 'Deleted user']);

        $this->assertDatabaseMissing('oauth_access_tokens', ['user_id' => $gone->id]);
        $this->assertDatabaseHas('oauth_access_tokens', ['user_id' => $stays->id]);
    }

    public function test_guests_drivers_and_admins_with_the_same_number_are_not_touched(): void
    {
        $user = $this->customer('Zqsame');
        $id = $user->id;

        $guestCart = $this->row('carts', ['user_id' => $id, 'is_guest' => 1, 'module_id' => 1, 'item_id' => 1, 'item_type' => 'x', 'price' => 1, 'quantity' => 1]);
        $guestOrder = $this->order($id, ['is_guest' => 1, 'order_status' => 'pending', 'delivery_address' => json_encode(['contact_person_name' => 'Guest Person'])]);
        $guestOa = $this->row('order_anywhere_requests', ['request_number' => 'OA-G' . Str::random(6), 'customer_id' => $id, 'customer_name' => 'Guest Person', 'customer_phone' => '+15551112222', 'status' => 'pending_review',
            'metadata' => json_encode(['auto_routed' => true, 'guest_id' => (string) $id])]);
        DB::table('delivery_men')->insert(['id' => $id, 'f_name' => 'Real', 'l_name' => 'Driver', 'phone' => '+17770001111', 'email' => 'driver@example.test', 'password' => 'x', 'identity_image' => '[]']);
        $driverInfo = $this->row('user_infos', ['user_id' => $id, 'f_name' => 'Real', 'l_name' => 'Driver', 'phone' => '+17770001111', 'email' => 'driver@example.test']);
        $driverChat = $this->row('conversations', ['sender_id' => $driverInfo, 'sender_type' => 'delivery_man', 'receiver_id' => 0, 'receiver_type' => 'admin']);
        $ownerChat = $this->row('urban_goodz_ai_conversations', ['customer_id' => $id, 'query_text' => 'owner question', 'source' => 'chief_of_staff_chat', 'status' => 'new']);
        $search = $this->row('recent_searches', ['user_id' => $id, 'user_type' => 'admin', 'title' => 'x', 'route_name' => 'x', 'route_uri' => 'x', 'route_full_url' => 'x', 'keyword' => 'x']);
        $driverAlert = $this->row('urban_goodz_notifications', ['recipient_type' => 'driver', 'recipient_id' => $id, 'event_type' => 'x', 'channel' => 'push', 'body' => 'x', 'priority' => 'normal', 'status' => 'sent']);
        $storage = $this->row('storages', ['data_type' => 'App\Models\Item', 'data_id' => (string) $id, 'key' => 'image', 'value' => 'public']);

        $this->deleteAs($user)->assertStatus(200);

        $this->assertDatabaseMissing('users', ['id' => $id]);
        foreach (['carts' => $guestCart, 'orders' => $guestOrder, 'user_infos' => $driverInfo, 'conversations' => $driverChat, 'urban_goodz_ai_conversations' => $ownerChat,
            'recent_searches' => $search, 'urban_goodz_notifications' => $driverAlert, 'storages' => $storage] as $table => $rowId) {
            $this->assertDatabaseHas($table, ['id' => $rowId]);
        }
        $this->assertStringContainsString('Guest Person', DB::table('orders')->where('id', $guestOrder)->value('delivery_address'));
        $this->assertDatabaseHas('order_anywhere_requests', ['id' => $guestOa, 'customer_name' => 'Guest Person', 'customer_phone' => '+15551112222']);
    }

    public function test_an_order_made_from_a_guests_request_is_not_the_customers(): void
    {
        $user = $this->customer('Zqnotguest');
        $order = $this->order($user, ['order_status' => 'pending', 'delivery_address' => 'Guest street 1', 'order_note' => 'guest note']);
        $this->row('order_anywhere_requests', ['request_number' => 'OA-G' . Str::random(6), 'customer_id' => $user->id, 'order_id' => $order, 'customer_name' => 'Guest Person', 'customer_phone' => '+15551112222', 'status' => 'approved',
            'metadata' => json_encode(['auto_routed' => true, 'guest_id' => (string) $user->id])]);
        DB::table('payment_requests')->insert(['id' => $payment = (string) Str::uuid(), 'payer_id' => (string) $user->id, 'attribute' => 'order', 'attribute_id' => $order, 'is_paid' => 0,
            'payer_information' => json_encode(['name' => 'Guest Person']), 'created_at' => now(), 'updated_at' => now()]);

        $this->deleteAs($user)->assertStatus(200);

        $this->assertDatabaseHas('orders', ['id' => $order, 'delivery_address' => 'Guest street 1', 'order_note' => 'guest note']);
        $this->assertStringContainsString('Guest Person', DB::table('payment_requests')->where('id', $payment)->value('payer_information'));
    }

    public function test_a_drivers_chat_row_the_customers_app_wrote_over_goes_back_to_the_driver(): void
    {
        $user = $this->customer('Zqshared');
        DB::table('delivery_men')->insert(['id' => $user->id, 'f_name' => 'Real', 'l_name' => 'Driver', 'phone' => '+17770002222', 'email' => 'driver2@example.test', 'password' => 'x', 'identity_image' => '[]']);
        $info = $this->row('user_infos', ['user_id' => $user->id, 'f_name' => $user->f_name, 'l_name' => $user->l_name, 'phone' => '+17770002222', 'email' => $user->email]);
        $adminChat = $this->row('conversations', ['sender_id' => 0, 'sender_type' => 'admin', 'receiver_id' => $info, 'receiver_type' => 'delivery_man']);
        $adminMessage = $this->row('messages', ['conversation_id' => $adminChat, 'sender_id' => 0, 'message' => 'for the driver']);
        $face = $this->photo('public', 'conversation/zq-support.webp');
        $mine = $this->row('messages', ['conversation_id' => $adminChat, 'sender_id' => $info, 'message' => 'my address', 'file' => json_encode([['img' => 'zq-support.webp', 'storage' => 'public']])]);
        DB::table('conversations')->where('id', $adminChat)->update(['last_message_id' => $mine, 'unread_message_count' => 1]);
        $storeChat = $this->row('conversations', ['sender_id' => $info, 'sender_type' => 'customer', 'receiver_id' => 987654, 'receiver_type' => 'vendor']);

        $this->deleteAs($user)->assertStatus(200);

        $this->assertDatabaseHas('user_infos', ['id' => $info, 'f_name' => 'Real', 'email' => 'driver2@example.test']);
        $this->assertDatabaseHas('messages', ['id' => $adminMessage]);
        $this->assertDatabaseMissing('messages', ['id' => $mine]);
        Storage::disk('public')->assertMissing($face);
        $this->assertDatabaseHas('conversations', ['id' => $adminChat, 'last_message_id' => $adminMessage]);
        $this->assertDatabaseMissing('conversations', ['id' => $storeChat]);
    }

    public function test_copies_kept_by_other_people_go_too(): void
    {
        $inviter = $this->customer('Zqinviter');
        $user = $this->customer('Zqinvited', ['ref_by' => $inviter->id]);
        $bonus = $this->row('wallet_transactions', ['user_id' => $inviter->id, 'transaction_id' => (string) Str::uuid(), 'transaction_type' => 'referrer', 'reference' => $user->phone, 'credit' => 5]);
        $notice = fn (array $data) => $this->row('user_notifications', ['user_id' => $inviter->id, 'status' => 1, 'data' => json_encode($data)]);
        $named = $notice(['type' => 'referral_code', 'title' => 'Your referral code is used by Zqinvitedfirst Zqinvitedlast']);
        $bonusNotice = $notice(['type' => 'referral_code', 'title' => 'Congratulation', 'description' => 'You have received $5 in your wallet as Zqinvitedfirst Zqinvitedlast you referred completed thier first order']);
        $someoneElse = $notice(['type' => 'referral_code', 'title' => 'Your referral code is used by Zqinvitedfirst Zqinvitedlastly']);
        $rescue = $this->rescue(['user_id' => $user->id]);
        $uuid = DB::table('urban_goodz_stranded_requests')->where('id', $rescue)->value('uuid');
        $this->row('urban_goodz_stranded_messages', ['request_id' => $rescue, 'sender_role' => 'customer', 'sender_id' => $user->id, 'type' => 'text', 'body' => 'by the blue door']);
        $preview = $notice(['type' => 'stranded_request', 'event' => 'message_received', 'request_uuid' => $uuid, 'preview' => 'by the blue door']);
        $status = $notice(['type' => 'stranded_request', 'event' => 'completed', 'request_uuid' => $uuid]);
        $otherChat = $notice(['type' => 'stranded_request', 'event' => 'message_received', 'request_uuid' => (string) Str::uuid(), 'preview' => 'hello']);

        $this->deleteAs($user)->assertStatus(200);

        $this->assertDatabaseHas('wallet_transactions', ['id' => $bonus, 'credit' => 5, 'reference' => \App\CentralLogics\CustomerLogic::deletedPhoneMark($user->phone)]);
        $this->assertTrue(\App\CentralLogics\CustomerLogic::referralPhoneUsed($user->phone), 'the same number cannot earn a second bonus');
        $this->assertFalse(\App\CentralLogics\CustomerLogic::referralPhoneUsed($inviter->phone));
        $this->assertFalse(\App\CentralLogics\CustomerLogic::referralPhoneUsed(null));
        foreach ([$named, $bonusNotice, $preview] as $id) {
            $this->assertDatabaseMissing('user_notifications', ['id' => $id]);
        }
        foreach ([$someoneElse, $status, $otherChat] as $id) {
            $this->assertDatabaseHas('user_notifications', ['id' => $id]);
        }
    }

    public function test_kept_records_still_work_for_reports_and_trip_pages(): void
    {
        $user = $this->customer('Zqkeep');
        $rescue = $this->rescue(['user_id' => $user->id, 'latitude' => 29.78, 'longitude' => -95.33]);
        $trip = $this->row('trips', ['user_id' => $user->id, 'is_guest' => 0, 'provider_id' => 1, 'zone_id' => 1, 'module_id' => 1, 'trip_status' => 'completed', 'payment_status' => 'paid', 'destination_location' => 'null',
            'pickup_location' => json_encode(['lat' => 29.76041, 'lng' => -95.36981, 'location_name' => 'home street'])]);

        $this->deleteAs($user)->assertStatus(200);

        $where = DB::table('urban_goodz_stranded_requests')->where('id', $rescue)->first();
        $this->assertSame([297.0, -954.0], [floor((float) $where->latitude / 0.1), floor((float) $where->longitude / 0.1)], 'same square on the coverage report');
        $this->assertNotEquals(29.78, (float) $where->latitude);
        $this->assertSame('null', DB::table('trips')->where('id', $trip)->value('destination_location'));
        $pickup = json_decode(DB::table('trips')->where('id', $trip)->value('pickup_location'), true);
        $this->assertSame(['29.8', '-95.4', ''], [$pickup['lat'], $pickup['lng'], $pickup['location_name']]);
    }

    public function test_only_typed_cancellation_reasons_are_removed(): void
    {
        $user = $this->customer('Zqreason');
        $this->row('order_cancel_reasons', ['reason' => 'Zq changed my mind', 'user_type' => 'customer', 'status' => 1]);
        $listed = $this->order($user, ['order_status' => 'canceled', 'canceled_by' => 'customer', 'cancellation_reason' => 'Zq changed my mind']);
        $typed = $this->order($user, ['order_status' => 'canceled', 'canceled_by' => 'customer', 'cancellation_reason' => 'I am in hospital']);
        $store = $this->order($user, ['order_status' => 'canceled', 'canceled_by' => 'store', 'cancellation_reason' => 'Out of stock']);

        $this->deleteAs($user)->assertStatus(200);

        $this->assertSame(['Zq changed my mind', null, 'Out of stock'], array_map(fn ($id) => DB::table('orders')->where('id', $id)->value('cancellation_reason'), [$listed, $typed, $store]));
    }

    public function test_an_unchecked_new_phone_number_does_not_count_as_confirmed(): void
    {
        DB::table('business_settings')->updateOrInsert(['key' => 'phone_verification_status'], ['value' => '0']);
        DB::table('business_settings')->updateOrInsert(['key' => 'email_verification_status'], ['value' => '0']);
        $user = $this->customer('Zqphone');
        $theirs = $this->row('urban_goodz_creator_applications', ['creator_name' => 'Somebody Else', 'phone' => '+12223334444', 'status' => 'pending']);

        Passport::actingAs($user);
        $this->postJson('/api/v1/customer/update-profile', ['name' => 'Zq Phone', 'email' => $user->email, 'phone' => '+12223334444'])->assertStatus(200);
        $this->assertDatabaseHas('users', ['id' => $user->id, 'phone' => '+12223334444', 'is_phone_verified' => 0]);

        $this->deleteAs($user->fresh())->assertStatus(200);
        $this->assertDatabaseHas('urban_goodz_creator_applications', ['id' => $theirs, 'creator_name' => 'Somebody Else']);
    }

    public function test_a_wrong_code_leaves_the_current_number_confirmed(): void
    {
        DB::table('business_settings')->updateOrInsert(['key' => 'phone_verification_status'], ['value' => '1']);
        DB::table('business_settings')->updateOrInsert(['key' => 'firebase_otp_verification'], ['value' => '0']);
        $user = $this->customer('Zqcode');

        Passport::actingAs($user);
        $this->postJson('/api/v1/customer/update-profile', ['name' => 'Zq Code', 'email' => $user->email, 'phone' => '+12223335555',
            'verification_on' => 'phone', 'verification_medium' => 'SMS', 'otp' => '000000']);

        $this->assertDatabaseHas('users', ['id' => $user->id, 'phone' => $user->phone, 'is_phone_verified' => 1]);
    }

    public function test_the_earning_report_opens_when_a_bonus_belongs_to_a_deleted_customer(): void
    {
        $this->row('expenses', ['type' => 'add_fund_bonus', 'amount' => 3, 'created_by' => 'admin', 'user_id' => 999999999]);

        $rows = (new class { use \App\Traits\ReportGeneratorTrait; })->get_expense_transactions(request: request(), filter: 'all_time', from: null, to: null, nopaginate: true, order_types: ['delivery', 'take_away']);

        $this->assertContains('Deleted customer', $rows->pluck('source')->all());
    }

    public function test_refunding_a_deleted_or_guest_customer_never_claims_a_wallet_was_credited(): void
    {
        foreach (['refund_active_status', 'wallet_status', 'wallet_add_refund'] as $key) {
            DB::table('business_settings')->updateOrInsert(['key' => $key], ['value' => '1']);
        }
        $user = $this->customer('Zqrefund');
        $other = $this->customer('Zqbystander');
        $rejected = ['order_status' => 'refund_request_canceled', 'store_id' => $this->row('stores', ['name' => 'Zq shop', 'phone' => '+1555' . random_int(1000000, 9999999), 'vendor_id' => 1, 'zone_id' => 1, 'module_id' => 1, 'status' => 1])];
        $orders = [$this->order($user, $rejected), $this->order($other->id, ['is_guest' => 1] + $rejected), $this->order($other, $rejected)];
        foreach ($orders as $order) {
            $this->row('refunds', ['order_id' => $order, 'user_id' => 1, 'order_status' => 'x', 'refund_status' => 'rejected', 'refund_method' => 'x', 'refund_amount' => 25]);
        }
        $this->deleteAs($user)->assertStatus(200);
        // The live orders table has this date column; the local test copy may not.
        if (! Schema::hasColumn('orders', 'refunded')) {
            \App\Models\Order::saving(fn ($order) => $order->offsetUnset('refunded'));
        }

        $admin = $this->admin();
        $method = [];
        foreach ($orders as $order) {
            $this->actingAs($admin, 'admin')->withSession(['login_remember_token' => 'erasure-test'])->get(route('admin.order.status', ['id' => $order, 'order_status' => 'refunded']))->assertRedirect();
            $method[] = DB::table('refunds')->where('order_id', $order)->value('refund_method');
        }
        $this->assertSame(['manual', 'manual', 'wallet'], $method);
        $this->assertEquals(25, DB::table('users')->where('id', $other->id)->value('wallet_balance'), 'only their own order was credited');
    }

    public function test_file_paths_a_client_made_up_never_delete_someone_elses_file(): void
    {
        $user = $this->customer('Zqpath');
        $victims = [['public', $this->photo('public', 'profile/victim.webp')], ['public', $this->photo('public', 'measurements/999999/front.jpg')], ['local', $this->photo('local', 'stranded/verifications/999999/customer/front.jpg')]];
        $this->row('urban_goodz_measurement_requests', ['customer_id' => $user->id, 'source' => 'x', 'front_photo_path' => '/storage/measurements/999999/front.jpg']);
        $this->rescue(['user_id' => $user->id, 'photos' => json_encode(['profile/victim.webp'])]);
        $this->order($user, ['order_attachment' => json_encode([['img' => '../profile/victim.webp', 'storage' => 'public']])]);
        $this->row('reviews', ['user_id' => $user->id, 'item_id' => 1, 'module_id' => 1, 'rating' => 1, 'attachment' => json_encode(['review/../profile/victim.webp'])]);
        $this->row('user_files', ['user_id' => $user->id, 'file_name' => '../../profile/victim.webp', 'storage' => 'public', 'type' => 'prescription']);

        $this->deleteAs($user)->assertStatus(200);

        foreach ($victims as [$disk, $path]) {
            Storage::disk($disk)->assertExists($path);
        }
    }

    public function test_other_peoples_replies_survive(): void
    {
        $user = $this->customer('Zqcomment');
        $other = $this->customer('Zqreply');
        $reel = $this->row('reels', ['module_id' => 1, 'module_type' => 'food', 'description' => 'x', 'store_id' => 1, 'total_comments' => 3]);
        $mine = $this->row('creator_reel_comments', ['reel_id' => $reel, 'user_id' => $user->id, 'body' => 'mine', 'status' => 'published']);
        $this->row('creator_reel_comments', ['reel_id' => $reel, 'user_id' => $user->id, 'parent_id' => $mine, 'body' => 'mine too', 'status' => 'published']);
        $reply = $this->row('creator_reel_comments', ['reel_id' => $reel, 'user_id' => $other->id, 'parent_id' => $mine, 'body' => 'reply', 'status' => 'published']);

        $this->deleteAs($user)->assertStatus(200);

        $this->assertDatabaseHas('creator_reel_comments', ['id' => $reply, 'parent_id' => null]);
        $this->assertDatabaseMissing('creator_reel_comments', ['user_id' => $user->id]);
        $this->assertEquals(1, DB::table('reels')->where('id', $reel)->value('total_comments'));
    }

    // ---------------------------------------------------------------- blocking

    /** @return array<string, array{string, callable}> */
    public static function blockingCases(): array
    {
        $rental = ['rental_asset_id' => 1, 'start_at' => '2026-01-01', 'end_at' => '2026-01-02', 'total_amount' => 1];

        return [
            'open order' => ['on-going', fn ($t, $u) => $t->order($u, ['order_status' => 'pending'])],
            'order waiting for refund' => ['on-going', fn ($t, $u) => $t->order($u, ['order_status' => 'refund_requested'])],
            'order status nobody planned for' => ['on-going', fn ($t, $u) => $t->order($u, ['order_status' => 'something_new'])],
            'wallet money' => ['wallet-balance', fn ($t, $u) => DB::table('users')->where('id', $u->id)->update(['wallet_balance' => 0.5])],
            'open Order Anywhere' => ['order-anywhere', fn ($t, $u) => $t->row('order_anywhere_requests', ['request_number' => 'OA-B' . Str::random(6), 'customer_id' => $u->id, 'status' => 'shopping'])],
            'cancelled Order Anywhere still charged' => ['order-anywhere', fn ($t, $u) => $t->row('order_anywhere_requests', ['request_number' => 'OA-B' . Str::random(6), 'customer_id' => $u->id, 'status' => 'cancelled', 'payment_status' => 'captured', 'captured_amount' => 10, 'refunded_amount' => 0])],
            'rental trip' => ['trip', fn ($t, $u) => $t->row('trips', ['user_id' => $u->id, 'is_guest' => 0, 'provider_id' => 1, 'zone_id' => 1, 'module_id' => 1, 'trip_status' => 'ongoing'])],
            'rental deposit held' => ['rental', fn ($t, $u) => $t->row('urban_goodz_rental_bookings', $rental + ['customer_id' => $u->id, 'status' => 'completed', 'deposit_status' => 'held'])],
            'service booking' => ['service', fn ($t, $u) => $t->row('urban_goodz_service_requests', ['user_id' => $u->id, 'status' => 'confirmed', 'service_type' => 'x'])],
            'roadside request' => ['stranded', fn ($t, $u) => $t->rescue(['user_id' => $u->id, 'status' => 'broadcasting'])],
            'helping someone now' => ['stranded-helper', fn ($t, $u) => $t->rescue(['user_id' => 1, 'assigned_responder_id' => $u->id, 'status' => 'en_route'])],
            'helper not paid yet' => ['stranded-payout', fn ($t, $u) => $t->rescue(['user_id' => 1, 'assigned_responder_id' => $u->id, 'escrow_status' => 'payout_held'])],
            'rental called off but still paid' => ['rental', fn ($t, $u) => $t->row('urban_goodz_rental_bookings', $rental + ['customer_id' => $u->id, 'status' => 'cancelled', 'payment_status' => 'paid'])],
            'unfinished checkout holding wallet money' => ['unfinished-payment', fn ($t, $u) => $t->order($u, ['order_status' => 'failed', 'payment_status' => 'partially_paid'])],
            'card page still open' => ['payment', fn ($t, $u) => $t->checkout($u, 5)],
            'recent wallet top-up' => ['payment', fn ($t, $u) => DB::table('payment_requests')->insert(['id' => (string) Str::uuid(), 'payer_id' => (string) $u->id, 'attribute' => 'wallet_payments', 'is_paid' => 0, 'created_at' => now(), 'updated_at' => now()])],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('blockingCases')]
    public function test_unfinished_business_blocks_and_changes_nothing(string $code, callable $setup): void
    {
        $user = $this->customer('Zqblock');
        $this->photo('public', "profile/{$user->image}");
        $setup($this, $user);

        $this->assertBlocked($user, $code);
        Storage::disk('public')->assertExists("profile/{$user->image}");
    }

    public function checkout(User $user, int $hoursAgo): void
    {
        DB::table('payment_requests')->insert(['id' => (string) Str::uuid(), 'payer_id' => (string) $user->id, 'attribute' => 'wallet_payments', 'is_paid' => 0,
            'additional_data' => json_encode(['stripe_session_id' => 'cs_test_x']), 'created_at' => now()->subHours($hoursAgo), 'updated_at' => now()]);
    }

    public function test_unpaid_earnings_of_a_profile_made_from_an_application_block(): void
    {
        $user = $this->customer('Zqapplied');
        $form = $this->row('urban_goodz_creator_applications', ['creator_name' => 'x', 'email' => $user->email, 'status' => 'approved']);
        $profile = $this->row('urban_goodz_creator_profiles', ['creator_application_id' => $form, 'handle' => 'zqapplied', 'display_name' => 'x']);
        $this->row('urban_goodz_creator_earnings', ['creator_profile_id' => $profile, 'amount' => 9, 'status' => 'pending', 'type' => 'x', 'currency' => 'USD']);

        $this->assertBlocked($user, 'creator-earnings');
    }

    public function test_unpaid_creator_earnings_block(): void
    {
        $user = $this->customer('Zqearn');
        $profile = $this->row('urban_goodz_creator_profiles', ['user_id' => $user->id, 'handle' => 'zqearn', 'display_name' => 'x']);
        $this->row('urban_goodz_creator_earnings', ['creator_profile_id' => $profile, 'amount' => 9, 'status' => 'approved', 'type' => 'x', 'currency' => 'USD']);

        $this->assertBlocked($user, 'creator-earnings');
    }

    public function test_an_abandoned_draft_or_failed_order_does_not_trap_the_customer(): void
    {
        $user = $this->customer('Zqdraft');
        $draft = $this->rescue(['user_id' => $user->id, 'status' => 'draft', 'help_request_fee_status' => 'unpaid']);
        $this->order($user, ['order_status' => 'failed', 'payment_status' => 'unpaid']);
        $this->checkout($user, 30);

        $this->deleteAs($user)->assertStatus(200);
        $this->assertDatabaseHas('urban_goodz_stranded_requests', ['id' => $draft, 'status' => 'cancelled']);
    }

    // ---------------------------------------------------------------- safety reports

    public function test_id_is_kept_while_a_safety_report_is_open_and_goes_after_it_is_closed(): void
    {
        // The accused helper backed out, so only the selected offer still links them to the request.
        $helper = $this->customer('Zqhelper');
        $asker = $this->customer('Zqasker');
        $rescue = $this->rescue(['user_id' => $asker->id, 'status' => 'cancelled', 'address' => 'asker street']);
        $this->offer($rescue, $helper, ['vehicle_plate' => 'ZQPLATE']);
        $other = $this->rescue(['user_id' => $asker->id]);
        $this->offer($other, $helper, ['vehicle_plate' => 'ZQOTHER']);
        $licence = $this->licence($helper, 'samaritan', 'Zqhelper');
        $photo = $this->photo('local', "stranded/messages/{$rescue}/evidence.jpg");
        $this->row('urban_goodz_stranded_messages', ['request_id' => $rescue, 'sender_role' => 'responder', 'sender_id' => $helper->id, 'type' => 'photo', 'photo_path' => $photo]);
        $report = $this->row('urban_goodz_stranded_safety_reports', ['request_id' => $rescue, 'reporter_user_id' => $asker->id, 'reporter_role' => 'customer', 'reason_code' => 'harassment']);

        $this->deleteAs($helper)->assertStatus(200);

        $this->assertDatabaseMissing('users', ['id' => $helper->id]);
        $this->assertDatabaseHas('urban_goodz_stranded_verifications', ['user_id' => $helper->id]);
        Storage::disk('local')->assertExists($licence[0])->assertExists($photo);
        $this->assertDatabaseHas('urban_goodz_stranded_offers', ['request_id' => $rescue, 'vehicle_plate' => 'ZQPLATE']);
        $this->assertDatabaseMissing('urban_goodz_stranded_offers', ['vehicle_plate' => 'ZQOTHER']);

        // Even much later, an open report keeps it.
        $this->travel(40)->days();
        $this->artisan('accounts:finish-erasures')->assertSuccessful();
        Storage::disk('local')->assertExists($licence[0]);

        $this->actingAs($this->admin(), 'admin')->withSession(['_token' => 't', 'login_remember_token' => 'erasure-test'])
            ->post(route('admin.urban-goodz.stranded.safety-reports.close', $report), ['_token' => 't', 'resolution_notes' => 'Spoke to both people.'])->assertRedirect();
        $this->assertNotNull(DB::table('urban_goodz_stranded_safety_reports')->where('id', $report)->value('resolved_at'));
        $this->artisan('accounts:finish-erasures')->assertSuccessful();

        $this->assertDatabaseMissing('urban_goodz_stranded_verifications', ['user_id' => $helper->id]);
        Storage::disk('local')->assertMissing($licence[0])->assertMissing($licence[1])->assertMissing($photo);
        $this->assertDatabaseMissing('urban_goodz_stranded_offers', ['vehicle_plate' => 'ZQPLATE']);
        $this->assertDatabaseHas('urban_goodz_stranded_requests', ['id' => $rescue, 'address' => 'asker street']);
        $this->assertDatabaseHas('urban_goodz_activity_logs', ['loggable_id' => $helper->id, 'event' => CustomerAccountErasure::EVENT_DONE]);
    }

    public function test_the_safety_report_page_lists_reports_and_needs_a_note_to_close(): void
    {
        $user = $this->customer('Zqpage');
        $rescue = $this->rescue(['user_id' => $user->id]);
        $report = $this->row('urban_goodz_stranded_safety_reports', ['request_id' => $rescue, 'reporter_user_id' => $user->id, 'reporter_role' => 'customer', 'reason_code' => 'not_safe', 'details' => '<b>felt unsafe</b>']);
        $admin = $this->admin();

        $this->actingAs($admin, 'admin')->withSession(['login_remember_token' => 'erasure-test'])->get(route('admin.urban-goodz.stranded.safety-reports'))
            ->assertOk()->assertSee('Not safe')->assertSee('&lt;b&gt;felt unsafe', false)->assertSee('Close report');
        $this->actingAs($admin, 'admin')->withSession(['_token' => 't', 'login_remember_token' => 'erasure-test'])
            ->post(route('admin.urban-goodz.stranded.safety-reports.close', $report), ['_token' => 't'])->assertSessionHasErrors('resolution_notes');
        $this->assertNull(DB::table('urban_goodz_stranded_safety_reports')->where('id', $report)->value('resolved_at'));

        // Closing can delete evidence for good, so staff who can open the page still cannot do it.
        $role = $this->row('admin_roles', ['name' => 'Viewer', 'modules' => json_encode(['urban_goodz_view']), 'status' => 1]);
        $staff = $this->admin($role);
        $this->actingAs($staff, 'admin')->withSession(['login_remember_token' => 'erasure-test'])->get(route('admin.urban-goodz.stranded.safety-reports'))
            ->assertOk()->assertDontSee('Close report</button>', false)->assertSee('Only the main administrator');
        $close = fn ($who) => $this->actingAs($who, 'admin')->withSession(['_token' => 't', 'login_remember_token' => 'erasure-test'])
            ->post(route('admin.urban-goodz.stranded.safety-reports.close', $report), ['_token' => 't', 'resolution_notes' => 'done']);
        $close($staff)->assertForbidden();
        $this->assertNull(DB::table('urban_goodz_stranded_safety_reports')->where('id', $report)->value('resolved_at'));
        $close($admin)->assertRedirect();
        $this->assertDatabaseHas('urban_goodz_activity_logs', ['event' => 'safety_report_closed', 'loggable_id' => $report, 'causer_id' => $admin->id]);
    }

    private function admin(int $role = 1): Admin
    {
        $id = $this->row('admins', ['f_name' => 'T', 'l_name' => 'A', 'phone' => '+1666' . random_int(1000000, 9999999), 'email' => Str::random(8) . '@example.test',
            'password' => bcrypt('x'), 'role_id' => $role, 'is_logged_in' => 1, 'login_remember_token' => 'erasure-test']);

        return Admin::findOrFail($id);
    }

    // ---------------------------------------------------------------- failure and follow-up

    public function test_a_failure_part_way_leaves_the_account_and_files_untouched(): void
    {
        $user = $this->customer('Zqfail');
        $face = $this->photo('public', "profile/{$user->image}");
        $this->row('customer_addresses', ['user_id' => $user->id, 'contact_person_name' => 'x', 'contact_person_number' => 'x', 'address_type' => 'home', 'address' => 'x', 'zone_id' => 1]);
        $broken = new class extends CustomerAccountErasure {
            public function blockers(object $user): array
            {
                DB::listen(function ($query) {
                    if (str_starts_with($query->sql, 'delete from `users`')) {
                        throw new \RuntimeException('database went away');
                    }
                });

                return parent::blockers($user);
            }
        };

        try {
            $broken->erase($user);
            $this->fail('the error must reach the caller');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('went away', $e->getMessage());
        }
        $this->assertDatabaseHas('users', ['id' => $user->id]);
        $this->assertDatabaseHas('customer_addresses', ['user_id' => $user->id]);
        Storage::disk('public')->assertExists($face);
    }

    public function test_the_follow_up_removes_late_rows_then_finishes_and_never_touches_a_reused_id(): void
    {
        $user = $this->customer('Zqlate');
        $id = $user->id;
        $this->deleteAs($user)->assertStatus(200);

        // A Skylar reply that was still being written.
        $late = fn () => $this->row('urban_goodz_ai_conversations', ['customer_id' => $id, 'query_text' => 'late', 'source' => 'app', 'status' => 'new']);
        $late();
        $this->artisan('accounts:finish-erasures')->assertSuccessful();
        $this->assertDatabaseMissing('urban_goodz_ai_conversations', ['customer_id' => $id]);
        $this->assertDatabaseHas('urban_goodz_activity_logs', ['loggable_id' => $id, 'event' => CustomerAccountErasure::EVENT_PENDING]);

        DB::table('users')->insert(['id' => $id, 'f_name' => 'New', 'phone' => '+1444' . random_int(1000000, 9999999), 'password' => 'x']);
        $keep = $late();
        $this->artisan('accounts:finish-erasures')->assertSuccessful();
        $this->assertDatabaseHas('urban_goodz_ai_conversations', ['id' => $keep]);

        DB::table('users')->where('id', $id)->delete();
        $this->travel(25)->hours();
        $this->artisan('accounts:finish-erasures')->assertSuccessful();
        $this->assertDatabaseHas('urban_goodz_activity_logs', ['loggable_id' => $id, 'event' => CustomerAccountErasure::EVENT_DONE]);
    }

    public function test_wallet_and_points_code_survives_a_missing_customer(): void
    {
        DB::table('business_settings')->updateOrInsert(['key' => 'wallet_status'], ['value' => '1']);
        $this->assertFalse(\App\CentralLogics\CustomerLogic::create_wallet_transaction(999999999, 5, 'add_fund', 'x'));
        foreach (['loyalty_point_status', 'loyalty_point_exchange_rate', 'loyalty_point_item_purchase_point'] as $key) {
            DB::table('business_settings')->updateOrInsert(['key' => $key], ['value' => '1']);
        }
        $this->assertFalse(\App\CentralLogics\CustomerLogic::create_loyalty_point_transaction(999999999, 'x', 5, 'order_place'));
    }
}
