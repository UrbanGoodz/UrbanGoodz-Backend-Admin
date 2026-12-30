<?php

namespace App\Services;

use App\CentralLogics\CustomerLogic;
use App\CentralLogics\Helpers;
use App\Models\MeasurementRequest;
use App\Models\OrderAnywhereRequest;
use App\Models\User;
use App\Models\UserInfo;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

/**
 * Removes a customer's personal data when they delete their account.
 *
 * Orders, payments, refunds, wallet history, trips and bookings stay as business records, but the
 * name, contact details, exact address and uploaded photos on them are cleared.
 *
 * Rules this class depends on:
 *  - Many tables share one id column between customers, guests, drivers, vendors and admins. Every
 *    query here names the extra column that tells them apart. Never match on a bare id.
 *  - Rows are changed with the query builder, not models: saving a User recreates its `storages` row,
 *    and order models broadcast events.
 *  - All row changes share one transaction. Files are listed in a marker row inside that same
 *    transaction and deleted after commit, so a crash leaves work to retry, never a lost list.
 *  - File paths come partly from client input, so filePath() only accepts folders we write to.
 */
class CustomerAccountErasure
{
    public const EVENT_PENDING = 'customer_erasure_pending';
    public const EVENT_DONE = 'customer_erasure_done';

    /** Roadside requests that are over. */
    private const STRANDED_CLOSED = ['completed', 'cancelled', 'expired'];

    /** How long to keep looking for rows written by requests that were in flight during the deletion. */
    private const LATE_WRITE_HOURS = 24;

    private const NAME = 'Deleted customer';

    /** @var array<string, string[]> */
    private array $columns = [];

    /** @var array<string, array{disk: string, path: string, dir: bool}> */
    private array $files = [];

    /** @var string[]|null */
    private ?array $reasons = null;

    // ------------------------------------------------------------------ public API

    /**
     * @return array<int, array{code: string, message: string}> empty when the account was erased
     */
    public function erase(User $user): array
    {
        $markerId = null;

        // Several tables have no index on the customer, so two deletions at once can deadlock. Hence the retries.
        $blockers = DB::transaction(function () use ($user, &$markerId) {
            $this->files = [];
            $markerId = null;
            $row = DB::table('users')->where('id', $user->id)->lockForUpdate()->first();
            if (! $row) {
                return [];
            }
            if ($blockers = $this->blockers($row)) {
                return $blockers;
            }

            $id = (int) $row->id;
            // Looked up first: the next step clears the contact details some of them are found by.
            $creatorProfiles = $this->ownCreatorProfileIds($row);
            $this->eraseByContact($row);
            $this->eraseChats($row);
            $this->eraseProfileImage($row);
            $this->eraseFashionFit($id);
            $this->eraseOrders($row);
            $this->eraseOrderAnywhere($row);
            $this->eraseTrips($id);
            $this->eraseBookings($id);
            $this->eraseCreator($creatorProfiles);
            $this->eraseReferral($row);
            $this->eraseCommunity($id);
            $this->eraseReviews($id);
            $this->eraseSimpleRows($id);
            $this->eraseLogs($id);
            $held = $this->eraseStranded($id);
            $this->eraseTokens($id);

            // Referred customers would otherwise point at a missing user when their first order completes.
            DB::table('users')->whereIn('id', DB::table('users')->where('ref_by', $id)->pluck('id'))->update(['ref_by' => null]);
            DB::table('users')->where('id', $id)->delete();

            $markerId = DB::table('urban_goodz_activity_logs')->insertGetId([
                'loggable_type' => User::class,
                'loggable_id' => $id,
                'event' => self::EVENT_PENDING,
                'description' => 'Customer deleted their account',
                'metadata' => json_encode(['files' => array_values($this->files), 'held' => $held]),
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            return [];
        }, 3);

        if ($markerId) {
            try {
                $this->deleteFiles($markerId);
            } catch (\Throwable $e) {
                // The account is already gone; accounts:finish-erasures retries what is left.
                Log::error('Account erasure: file cleanup will be retried', ['marker' => $markerId, 'error' => get_class($e)]);
            }
        }

        return $blockers;
    }

    /**
     * Retries failed files, removes rows written while the deletion was running, and removes roadside
     * ID that was kept for a safety report once that report is closed.
     *
     * @return array{finished: int, waiting: int}
     */
    public function finishPending(): array
    {
        $result = ['finished' => 0, 'waiting' => 0];

        foreach (DB::table('urban_goodz_activity_logs')->where('event', self::EVENT_PENDING)->orderBy('id')->pluck('id') as $markerId) {
            try {
                $result[$this->finishOne((int) $markerId) ? 'finished' : 'waiting']++;
            } catch (\Throwable $e) {
                $result['waiting']++;
                Log::error('Account erasure: follow-up failed, will retry', ['marker' => $markerId, 'error' => get_class($e)]);
            }
        }

        return $result;
    }

    // ------------------------------------------------------------------ blockers

    /** @return array<int, array{code: string, message: string}> */
    public function blockers(object $user): array
    {
        $id = (int) $user->id;
        $found = [];
        $block = function (string $code, string $message) use (&$found) {
            $found[] = ['code' => $code, 'message' => $message];
        };

        // Listing the finished states means a status nobody thought of blocks, instead of slipping through.
        $openOrders = $this->ownOrders($user)
            ->whereNotIn('order_status', ['delivered', 'canceled', 'cancelled', 'failed', 'refunded', 'refund_request_canceled', 'returned', 'replacement_ordered']);
        if ($openOrders->exists()) {
            $block('on-going', translate('messages.Please_complete_your_ongoing_and_accepted_orders'));
        }

        // An abandoned card checkout keeps the part already taken from the wallet until the order is cancelled.
        if ($this->ownOrders($user)->where('order_status', 'failed')->whereIn('payment_status', ['partially_paid', 'paid'])->exists()) {
            // With wallet refunds switched off, cancelling would close the order without giving the money back.
            $refunds = (int) $this->table('business_settings')?->where('key', 'wallet_add_refund')->value('value') === 1;
            $block('unfinished-payment', 'An order you did not finish paying for still holds money from your wallet. ' . ($refunds
                ? 'Please cancel that order first so the money goes back to your wallet, or contact support.' : 'Please contact support to get it back first.'));
        }

        if ($this->table('refunds')?->where('user_id', $id)->where('refund_status', 'pending')->exists()) {
            $block('refund', 'You have a refund request in progress. Please wait until it is decided, then delete your account.');
        }

        // A parcel cancelled after pickup is still with the driver until it is returned.
        if ($this->has('parcel_cancellations', 'before_pickup') && DB::table('parcel_cancellations')
            ->where('before_pickup', 0)->whereIn('order_id', $this->ownOrders($user)->where('order_status', 'canceled')->select('id'))->exists()) {
            $block('parcel-return', 'A cancelled parcel is still being returned to you. Please wait until you have it back.');
        }

        if ((float) ($user->wallet_balance ?? 0) > 0) {
            $block('wallet-balance', 'You still have money in your wallet. Please use it or contact support for help with it before deleting your account.');
        }

        // A checkout that is still open could be paid after the account is gone. Stripe keeps its page open for a day.
        if ($this->has('payment_requests', 'payer_id')) {
            $unpaid = fn () => $this->customerPayments($user)->where('is_paid', 0);
            if ($unpaid()->where('created_at', '>', now()->subHour())->exists()) {
                $block('payment', 'A payment was started less than an hour ago. Please finish it, or try again tomorrow.');
            } elseif ($unpaid()->where('created_at', '>', now()->subHours(25))->where('additional_data', 'like', '%stripe\_session\_id%')->exists()) {
                $block('payment', 'A card payment you started in the last day can still go through. Please finish it, or try again tomorrow.');
            }
        }

        foreach ($this->ownOrderAnywhere($user) as $request) {
            $open = ! in_array($request->status, ['completed', 'delivered', 'cancelled', 'rejected'], true);
            $moneyOpen = in_array($request->payment_status, ['authorized', 'capture_pending', 'refund_failed', 'disputed'], true)
                || (in_array($request->status, ['cancelled', 'rejected'], true)
                    && in_array($request->payment_status, ['captured', 'partially_captured', 'partially_refunded'], true)
                    && (float) $request->refunded_amount < (float) $request->captured_amount);
            if ($open || $moneyOpen) {
                $block('order-anywhere', $open
                    ? 'You have an open Order Anywhere request. Please complete or cancel it first.'
                    : 'An Order Anywhere payment is not settled yet. Please contact support first.');
                break;
            }
        }

        if ($this->table('trips')?->where('user_id', $id)->where('is_guest', 0)->where(fn ($q) => $q
            ->whereNotIn('trip_status', ['completed', 'canceled', 'payment_failed'])
            ->orWhere(fn ($q) => $q->where('trip_status', 'completed')->where('payment_status', '!=', 'paid')))->exists()) {
            $block('trip', 'You have a rental trip that is not finished or not paid. Please complete it first.');
        }

        if ($this->table('urban_goodz_rental_bookings')?->where('customer_id', $id)->where(fn ($q) => $q
            ->whereNotIn('status', ['declined', 'completed', 'cancelled', 'canceled'])
            ->orWhereIn('deposit_status', ['held', 'collected', 'authorized'])
            ->orWhere('payment_status', 'authorized')
            // Paid, then called off, and the refund is not recorded yet.
            ->orWhere(fn ($q) => $q->whereIn('status', ['declined', 'cancelled', 'canceled'])->whereIn('payment_status', ['paid', 'captured', 'partially_refunded'])))->exists()) {
            $block('rental', 'You have a rental booking or deposit that is not finished. Please complete it or contact support first.');
        }

        if ($this->table('urban_goodz_service_requests')?->where('user_id', $id)
            ->whereNotIn('status', ['completed', 'declined', 'canceled', 'cancelled'])
            // Unpaid "pending" rows cannot be cancelled in the app, so erasing closes them instead.
            ->where(fn ($q) => $q->where('status', '!=', 'pending')->orWhere('amount_paid_minor', '>', 0))->exists()) {
            $block('service', 'You have an open service booking. Please complete or cancel it first.');
        }

        if ($this->table('fashion_fit_requests')?->where('customer_id', $id)->whereNull('deleted_at')
            ->whereIn('status', ['accepted', 'in_progress'])->exists()) {
            $block('fashion-fit', 'A provider is working on your Fashion Fit request. Please contact them or support first.');
        }
        // An analysis that is running now would write new measurements after they were deleted.
        if ($this->table('fashion_fit_analyses')?->where('customer_id', $id)
            ->whereIn('status', ['uploaded', 'processing'])->where('updated_at', '>', now()->subMinutes(15))->exists()) {
            $block('fashion-fit-analysis', 'Your Fashion Fit photos are being measured. Please try again in 15 minutes.');
        }

        $this->strandedBlockers($id, $block);

        if ($this->has('urban_goodz_creator_earnings', 'creator_profile_id')
            && DB::table('urban_goodz_creator_earnings')->whereIn('creator_profile_id', $this->ownCreatorProfileIds($user))
                ->where('status', '!=', 'paid')->where('amount', '>', 0)->exists()) {
            $block('creator-earnings', 'You have creator earnings that have not been paid yet. Please contact support first.');
        }

        return $found;
    }

    private function strandedBlockers(int $id, callable $block): void
    {
        if (! $this->has('urban_goodz_stranded_requests', 'user_id')) {
            return;
        }
        $requests = fn () => DB::table('urban_goodz_stranded_requests');

        if ($requests()->where('user_id', $id)->where(fn ($q) => $q
            ->where(fn ($q) => $q->whereNotIn('status', self::STRANDED_CLOSED)
                // A draft nobody was asked to answer and nothing was paid for is closed by the erasure.
                ->where(fn ($q) => $q->where('status', '!=', 'draft')->orWhereNotIn('help_request_fee_status', ['unpaid', 'waived'])))
            ->orWhereIn('escrow_status', ['held', 'disputed'])
            ->orWhere('help_request_fee_status', 'processing'))->exists()) {
            $block('stranded', 'You have an open roadside help request. Please complete or cancel it first.');
        }

        if ($requests()->where('assigned_responder_id', $id)->whereNotIn('status', self::STRANDED_CLOSED)->exists()) {
            $block('stranded-helper', 'You are helping someone on the roadside right now. Please finish or release that job first.');
        }

        // payout_held usually happens after the job is completed, so the request status says nothing about it.
        if ($requests()->whereIn('escrow_status', ['held', 'payout_held', 'disputed'])->where(fn ($q) => $q
            ->where('assigned_responder_id', $id)
            ->orWhereIn('selected_offer_id', DB::table('urban_goodz_stranded_offers')->where('responder_id', $id)->select('id')))->exists()) {
            $block('stranded-payout', 'You are still owed money for roadside help. Please finish your payout setup or contact support first.');
        }
    }

    // ------------------------------------------------------------------ erasing

    /** Rows that can only be found by phone or email. Unconfirmed contact details are not proof of ownership. */
    private function eraseByContact(object $user): void
    {
        $email = trim((string) $user->email);
        $phone = trim((string) $user->phone);

        if ($phone !== '') {
            $this->delete('phone_verifications', ['phone' => $phone]);
            $this->delete('password_resets', ['phone' => $phone, 'created_by' => 'user']);
        }
        if ($email !== '') {
            $this->delete('email_verifications', ['email' => $email]);
            // Driver resets are keyed by email and also carry created_by = user.
            if (! DB::table('delivery_men')->where('email', $email)->exists()) {
                $this->delete('password_resets', ['email' => $email, 'created_by' => 'user']);
            }
        }
        if ($this->emailConfirmed($user)) {
            $this->delete('newsletters', ['email' => $email]);
            $this->delete('contacts', ['email' => $email]);
            $this->delete('urban_goodz_waitlist', ['email' => $email, 'interest' => 'app']);
        }
        $this->anonymiseCreatorApplications($this->ownCreatorApplicationIds($user));
    }

    private function emailConfirmed(object $user): bool
    {
        return trim((string) $user->email) !== '' && (! empty($user->is_email_verified) || ! empty($user->email_verified_at));
    }

    /** Applications carry no customer id, only what was typed on the form. @return int[] */
    private function ownCreatorApplicationIds(object $user): array
    {
        $email = trim((string) $user->email);
        $phone = trim((string) $user->phone);
        $byEmail = $this->emailConfirmed($user);
        $byPhone = $phone !== '' && ! empty($user->is_phone_verified);
        if (! $byEmail && ! $byPhone) {
            return [];
        }

        return ($this->table('urban_goodz_creator_applications')?->where(function ($q) use ($email, $phone, $byEmail, $byPhone) {
            if ($byEmail) {
                $q->orWhere('email', $email);
            }
            if ($byPhone) {
                $q->orWhere(fn ($q) => $q->where('phone', $phone)
                    ->where(fn ($q) => $q->whereNull('email')->orWhere('email', '')->orWhere('email', $email)));
            }
        })->pluck('id') ?? collect())->map(fn ($id) => (int) $id)->all();
    }

    /**
     * Approving an application creates a public profile that points at the application, not at the customer.
     *
     * @return int[]
     */
    private function ownCreatorProfileIds(object $user): array
    {
        if (! $this->has('urban_goodz_creator_profiles', 'user_id')) {
            return [];
        }

        return DB::table('urban_goodz_creator_profiles')->where('user_id', $user->id)
            ->orWhere(fn ($q) => $q->whereNull('user_id')->whereNull('vendor_id')->whereIn('creator_application_id', $this->ownCreatorApplicationIds($user)))
            ->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    /** The person who invited this customer was told their name, and their wallet history holds the phone number. */
    private function eraseReferral(object $user): void
    {
        $phone = trim((string) $user->phone);
        if ($phone !== '') {
            $this->update('wallet_transactions', ['transaction_type' => 'referrer', 'reference' => $phone],
                // Not blank: sign-up looks for this to stop a second bonus for the same number.
                ['reference' => CustomerLogic::deletedPhoneMark($phone)]);
        }

        // Compared with the spacing the notices were written with, so "Al" does not match "Alice" or "Al Brown".
        $name = ' ' . $user->f_name . ' ' . $user->l_name;
        if (empty($user->ref_by) || trim($name) === '') {
            return;
        }
        foreach ($this->table('user_notifications')?->where('user_id', $user->ref_by)->where('data', 'like', '%referral\_code%')->get(['id', 'data']) ?? [] as $notice) {
            $data = json_decode((string) $notice->data, true) ?: [];
            if (($data['type'] ?? null) === 'referral_code' && (str_ends_with($data['title'] ?? '', $name) || str_contains($data['description'] ?? '', $name . ' '))) {
                DB::table('user_notifications')->where('id', $notice->id)->delete();
            }
        }
    }

    /**
     * The customer's chats go completely: the other side's messages quote their name and address, and the
     * driver and vendor apps crash on a conversation whose customer is missing.
     */
    private function eraseChats(object $user): void
    {
        foreach ($this->ownUserInfoIds($user) as $infoId) {
            $this->deleteConversations(fn ($q) => $q->where('sender_id', $infoId)->orWhere('receiver_id', $infoId));
            $this->delete('storages', ['data_type' => UserInfo::class, 'data_id' => (string) $infoId]);
            $this->delete('user_infos', ['id' => $infoId]);
        }

        // What is left under this id is a driver's row. If the customer's app picked it up, it now shows the
        // customer's name and holds their chats: put the driver back and keep only the driver's admin chat.
        $driver = DB::table('delivery_men')->where('id', $user->id)->first(['f_name', 'l_name', 'email', 'image']);
        foreach ($driver ? DB::table('user_infos')->where('user_id', $user->id)->whereNull('vendor_id')->whereNull('deliveryman_id')->whereNull('admin_id')->pluck('id') : [] as $infoId) {
            $this->deleteConversations(fn ($q) => $q->where(fn ($q) => $q->where('sender_id', $infoId)->where('receiver_id', '!=', 0))
                ->orWhere(fn ($q) => $q->where('receiver_id', $infoId)->where('sender_id', '!=', 0)));
            DB::table('user_infos')->where('id', $infoId)->update((array) $driver);

            // The driver's own app never sends from this row, so messages sent from it are the customer's.
            foreach (DB::table('conversations')->where('sender_id', $infoId)->orWhere('receiver_id', $infoId)->pluck('id') as $chatId) {
                $sent = DB::table('messages')->where('conversation_id', $chatId)->where('sender_id', $infoId)->get(['id', 'file']);
                if ($sent->isEmpty()) {
                    continue;
                }
                $sent->each(fn ($message) => $this->queueImages('conversation/', $message->file));
                DB::table('messages')->whereIn('id', $sent->pluck('id'))->delete();
                DB::table('conversations')->where('id', $chatId)->update(['unread_message_count' => 0,
                    'last_message_id' => DB::table('messages')->where('conversation_id', $chatId)->max('id')]);
            }
        }
    }

    private function deleteConversations(callable $match): void
    {
        foreach (DB::table('conversations')->where($match)->pluck('id')->chunk(200) as $ids) {
            foreach (DB::table('messages')->whereIn('conversation_id', $ids)->whereNotNull('file')->pluck('file') as $file) {
                $this->queueImages('conversation/', $file);
            }
            DB::table('messages')->whereIn('conversation_id', $ids)->delete();
            DB::table('conversations')->whereIn('id', $ids)->delete();
        }
    }

    private function sameText(?string $a, ?string $b): bool
    {
        return trim((string) $a) !== '' && strcasecmp(trim((string) $a), trim((string) $b)) === 0;
    }

    /**
     * user_infos.user_id is not always a customer: when an admin messages a driver, the driver's id is
     * stored there. Skip a row that carries that driver's contact details and not this customer's. The phone
     * decides, because a customer who edits their profile overwrites the name and email on such a row.
     *
     * @return int[]
     */
    private function ownUserInfoIds(object $user): array
    {
        $driver = DB::table('delivery_men')->where('id', $user->id)->first(['phone', 'email']);
        $same = $this->sameText(...);

        return DB::table('user_infos')->where('user_id', $user->id)
            ->whereNull('vendor_id')->whereNull('deliveryman_id')->whereNull('admin_id')->get()
            ->reject(function ($info) use ($user, $driver, $same) {
                if ($driver && $same($info->phone, $driver->phone) && ! $same($info->phone, $user->phone)) {
                    return true;
                }
                $isCustomer = $same($info->phone, $user->phone) || $same($info->email, $user->email);
                $isDriver = $driver && ($same($info->phone, $driver->phone) || $same($info->email, $driver->email));

                return $isDriver && ! $isCustomer;
            })->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    private function eraseProfileImage(object $user): void
    {
        $where = ['data_type' => User::class, 'data_id' => (string) $user->id];
        $disk = $this->table('storages')?->where($where)->where('key', 'image')->value('value') ?: 'public';
        $this->queueFile($disk, 'profile/', $user->image);
        $this->delete('storages', $where);
    }

    private function eraseFashionFit(int $id): void
    {
        $profiles = $this->table('fashion_fit_profiles')?->where('customer_id', $id)->pluck('id') ?? collect();

        if ($this->has('fashion_fit_measurements', 'profile_id')) {
            $measurements = DB::table('fashion_fit_measurements')->whereIn('profile_id', $profiles)->pluck('id');
            $this->table('fashion_fit_measurement_versions')?->whereIn('measurement_id', $measurements)->delete();
            DB::table('fashion_fit_measurements')->whereIn('profile_id', $profiles)->delete();
        }
        $this->table('urban_goodz_fit_recommendations')?->whereIn('fashion_fit_profile_id', $profiles)->delete();

        // Includes soft-deleted rows, and uploads that never got a fashion_fit_photos row.
        if ($this->has('urban_goodz_files', 'uploaded_by')) {
            $photoFiles = $this->table('fashion_fit_photos')?->where('customer_id', $id)->pluck('file_id') ?? collect();
            $files = DB::table('urban_goodz_files')->where('file_category', 'like', 'fashion\_fit\_photo\_%')
                ->where(fn ($q) => $q->where('uploaded_by', $id)->orWhereIn('id', $photoFiles))->get(['id', 'disk', 'stored_path']);
            foreach ($files as $file) {
                $this->queueFile($file->disk, '', $file->stored_path);
            }
            DB::table('urban_goodz_files')->whereIn('id', $files->pluck('id'))->delete();

            // Receipts and proofs are purchase records: keep the file, drop the IP address and file name.
            foreach (DB::table('urban_goodz_files')->where('uploaded_by', $id)->get(['id', 'metadata']) as $file) {
                DB::table('urban_goodz_files')->where('id', $file->id)
                    ->update(['original_name' => 'file', 'metadata' => $this->scrub($file->metadata)]);
            }
        }

        foreach (['fashion_fit_photos', 'fashion_fit_analyses', 'fashion_fit_consents', 'fashion_fit_access_grants', 'fashion_fit_profiles'] as $table) {
            $this->delete($table, ['customer_id' => $id]);
        }

        // Kept because they can carry an agreed price and payment reference.
        $this->update('fashion_fit_requests', ['customer_id' => $id], ['notes' => null, 'access_revoked_at' => now(), 'share_measurements' => 0, 'share_photos' => 0]);
        $this->table('fashion_fit_requests')?->where('customer_id', $id)
            ->whereNotIn('status', ['completed', 'canceled', 'declined'])->update(['status' => 'canceled']);

        // Older measuring flow: photos sit in one public folder per request. The stored paths can be any
        // text the client sent, so only the folder built from our own row id is removed.
        foreach ($this->table('urban_goodz_measurement_requests')?->where('customer_id', $id)->pluck('id') ?? [] as $requestId) {
            $this->queueDirectory('public', "measurements/{$requestId}");
            $this->queueDirectory(config('filesystems.default'), "public/measurements/{$requestId}");
            $this->table('urban_goodz_files')?->where('owner_type', MeasurementRequest::class)->where('owner_id', $requestId)->where('uploaded_by', $id)->delete();
        }
        $this->delete('urban_goodz_measurement_requests', ['customer_id' => $id]);
    }

    private function eraseOrders(object $user): void
    {
        $columns = $this->only('orders', ['delivery_address', 'receiver_details', 'order_attachment', 'canceled_by', 'cancellation_reason']);
        $listed = $this->listedReasons();

        $this->ownOrders($user)->select(array_merge(['id'], $columns))
            ->chunkById(200, function ($orders) use ($listed) {
                foreach ($orders as $order) {
                    // Saved prescriptions are copied here at checkout.
                    $this->queueImages('order/', $order->order_attachment ?? null);
                    DB::table('orders')->where('id', $order->id)->update($this->known('orders', [
                        // Invoices read these keys directly, so the keys stay and only the values go.
                        'delivery_address' => $this->scrub($order->delivery_address ?? null),
                        'receiver_details' => $this->scrub($order->receiver_details ?? null),
                        'order_attachment' => null,
                        'order_note' => null,
                        'delivery_instruction' => null,
                        'unavailable_item_note' => null,
                        'cancellation_note' => null,
                        'delivery_address_id' => null,
                    ]));
                    if (($order->canceled_by ?? null) === 'customer' && ! in_array($order->cancellation_reason, $listed, true)) {
                        DB::table('orders')->where('id', $order->id)->update(['cancellation_reason' => null]);
                    }
                }

                $ids = $orders->pluck('id');
                // Every driver offer carries a copy of the delivery address.
                $this->scrubColumn('ai_dispatches', 'metadata', fn ($q) => $q->whereIn('order_id', $ids));
                $this->table('parcel_cancellations')?->whereIn('order_id', $ids)->update($this->known('parcel_cancellations', ['note' => null]));
                foreach ($this->table('offline_payments')?->whereIn('order_id', $ids)->get(['id', 'payment_info']) ?? [] as $payment) {
                    DB::table('offline_payments')->where('id', $payment->id)
                        ->update(['customer_note' => null, 'payment_info' => $this->scrubPaymentInfo($payment->payment_info)]);
                }
            });

        foreach ($this->table('refunds')?->where('user_id', $user->id)->get(['id', 'image', 'customer_reason']) ?? [] as $refund) {
            $this->queueImages('refund/', $refund->image);
            DB::table('refunds')->where('id', $refund->id)->update(['image' => null, 'customer_note' => null,
                'customer_reason' => in_array($refund->customer_reason, $listed, true) ? $refund->customer_reason : null]);
        }

        if ($this->has('payment_requests', 'payer_information')) {
            foreach ($this->customerPayments($user)->get(['id', 'payer_information']) as $payment) {
                DB::table('payment_requests')->where('id', $payment->id)
                    ->update(['payer_information' => $this->scrub($payment->payer_information)]);
            }
        }
    }

    private function eraseOrderAnywhere(object $user): void
    {
        foreach ($this->ownOrderAnywhere($user) as $request) {
            DB::table('order_anywhere_requests')->where('id', $request->id)->update($this->known('order_anywhere_requests', [
                'customer_name' => self::NAME,
                'customer_phone' => null,
                'customer_email' => null,
                'dropoff_address' => null,
                'dropoff_latitude' => null,
                'dropoff_longitude' => null,
                'metadata' => $this->scrub($request->metadata),
            ]));
            $this->scrubColumn('ai_copilot_recommendations', 'metadata', fn ($q) => $q->where('relatable_type', OrderAnywhereRequest::class)->where('relatable_id', $request->id));

            foreach ($this->table('urban_goodz_activity_logs')?->where('loggable_type', OrderAnywhereRequest::class)
                ->where('loggable_id', $request->id)->get(['id', 'old_values', 'new_values', 'metadata']) ?? [] as $log) {
                DB::table('urban_goodz_activity_logs')->where('id', $log->id)->update([
                    'old_values' => $this->scrub($log->old_values),
                    'new_values' => $this->scrub($log->new_values),
                    'metadata' => $this->scrub($log->metadata),
                ]);
            }
        }
    }

    private function eraseTrips(int $id): void
    {
        foreach ($this->table('trips')?->where('user_id', $id)->where('is_guest', 0)->get() ?? [] as $trip) {
            DB::table('trips')->where('id', $trip->id)->update($this->known('trips', [
                'user_info' => $this->scrub($trip->user_info ?? null),
                'pickup_location' => $this->scrub($trip->pickup_location ?? null),
                'destination_location' => $this->scrub($trip->destination_location ?? null),
                'trip_note' => null,
                'cancellation_reason' => ($trip->canceled_by ?? null) !== 'user' || in_array($trip->cancellation_reason ?? null, $this->listedReasons(), true)
                    ? ($trip->cancellation_reason ?? null) : null,
            ]));
        }
    }

    /** Must run before the user row goes: the database then blanks the link these rows are found by. */
    private function eraseBookings(int $id): void
    {
        $this->update('urban_goodz_rental_bookings', ['customer_id' => $id], ['customer_name' => self::NAME, 'customer_phone' => null, 'customer_notes' => null]);
        // Damage photos are stored inside the row, not as files.
        $this->update('urban_goodz_rental_damages', ['reported_by' => $id], ['photos' => null, 'description' => null, 'ai_analysis' => null]);

        $this->table('urban_goodz_service_requests')?->where('user_id', $id)->where('status', 'pending')->update(['status' => 'canceled']);
        $this->update('urban_goodz_service_booking_events', ['actor_type' => 'customer', 'actor_id' => $id], ['metadata' => null]);
        $this->update('urban_goodz_service_requests', ['user_id' => $id], [
            'customer_name' => self::NAME, 'customer_email' => null, 'customer_phone' => null,
            'description' => null, 'location' => null, 'location_details' => null, 'metadata' => null, 'notes' => null,
            'cancellation_reason' => null,
        ]);
        $this->delete('urban_goodz_book_anywhere_requests', ['customer_id' => $id]);
    }

    /** @param int[] $profileIds */
    private function eraseCreator(array $profileIds): void
    {
        foreach ($profileIds ? DB::table('urban_goodz_creator_profiles')->whereIn('id', $profileIds)->get() : [] as $profile) {
            if ($profile->vendor_id) {
                // The store keeps its own creator page.
                DB::table('urban_goodz_creator_profiles')->where('id', $profile->id)->update(['user_id' => null]);

                continue;
            }

            foreach (['avatar_url', 'banner_url'] as $column) {
                $this->queueFile('public', '', $profile->{$column} ?? null);
            }
            if ($this->has('reels', 'creator_profile_id')) {
                $reels = DB::table('reels')->where('creator_profile_id', $profile->id)->whereNull('store_id')->get(['id', 'video', 'thumbnail']);
                foreach ($reels as $reel) {
                    $this->queueFile('public', '', $reel->video);
                    $this->queueFile('public', '', $reel->thumbnail);
                }
                $this->table('storages')?->whereIn('data_type', ['App\Models\UrbanGoodzReel', 'Modules\ReelsModule\Entities\Reel'])
                    ->whereIn('data_id', $reels->pluck('id')->map(fn ($v) => (string) $v))->delete();
                DB::table('reels')->whereIn('id', $reels->pluck('id'))->delete();
            }
            if ($profile->creator_application_id) {
                $this->anonymiseCreatorApplications([$profile->creator_application_id]);
            }

            // Earnings point at this row, so it stays without the person.
            DB::table('urban_goodz_creator_profiles')->where('id', $profile->id)->update($this->known('urban_goodz_creator_profiles', [
                'user_id' => null, 'handle' => 'deleted-' . $profile->id, 'display_name' => 'Deleted creator', 'bio' => null,
                'avatar_url' => null, 'banner_url' => null, 'city' => null, 'social_links' => null, 'content_samples' => null,
                'audience_info' => null, 'portfolio' => null, 'admin_notes' => null, 'is_approved' => 0, 'is_featured' => 0,
            ]));
        }
    }

    /** @param int[] $ids */
    private function anonymiseCreatorApplications(array $ids): void
    {
        $this->table('urban_goodz_creator_applications')?->whereIn('id', $ids)->update($this->known('urban_goodz_creator_applications', [
            'creator_name' => 'Deleted creator', 'email' => null, 'phone' => null, 'username' => null, 'city' => null,
            'bio' => null, 'social_links' => null, 'content_samples' => null,
        ]));
    }

    private function eraseCommunity(int $id): void
    {
        $this->update('urban_goodz_community_posts', ['user_id' => $id], ['author_name' => 'Deleted user', 'author_email' => null]);
        $this->update('urban_goodz_community_comments', ['user_id' => $id], ['author_name' => 'Deleted user']);
        $this->delete('urban_goodz_community_marketplace_items', ['user_id' => $id]);
        $this->update('creator_reel_reports', ['user_id' => $id], ['details' => null]);
        $this->update('urban_goodz_events', ['organiser_user_id' => $id, 'organiser_type' => 'user'], ['organiser_user_id' => null, 'organizer_name' => null, 'organizer_contact' => null]);

        // The database deletes these comments with the user, and replies with their parent. Detach other
        // people's replies first so they survive, and correct the reel's public count.
        foreach (['creator_reel_comments', 'urban_goodz_reel_comments'] as $table) {
            if (! $this->has($table, 'user_id')) {
                continue;
            }
            $own = DB::table($table)->where('user_id', $id)->get(['id', 'reel_id', 'status']);
            DB::table($table)->whereIn('parent_id', $own->pluck('id'))->where('user_id', '!=', $id)->update(['parent_id' => null]);
            DB::table($table)->where('user_id', $id)->update(['parent_id' => null]);
            DB::table($table)->where('user_id', $id)->delete();
            if ($table === 'creator_reel_comments') {
                foreach ($own->where('status', 'published')->countBy('reel_id') as $reelId => $count) {
                    $this->table('reels')?->where('id', $reelId)->update(['total_comments' => DB::raw('GREATEST(0, CAST(total_comments AS SIGNED) - ' . (int) $count . ')')]);
                }
            }
        }
    }

    /** Written reviews stay: they carry no name of their own. Photos go. */
    private function eraseReviews(int $id): void
    {
        foreach (['reviews', 'd_m_reviews', 'vehicle_reviews'] as $table) {
            foreach ($this->table($table)?->where('user_id', $id)->whereNotNull('attachment')->get(['id', 'attachment']) ?? [] as $review) {
                foreach ((array) json_decode((string) $review->attachment, true) as $path) {
                    $this->queueFile('public', '', is_string($path) ? $path : null);
                }
                DB::table($table)->where('id', $review->id)->update(['attachment' => null]);
            }
        }
    }

    private function eraseSimpleRows(int $id): void
    {
        foreach ($this->table('user_files')?->where('user_id', $id)->get(['file_name', 'storage']) ?? [] as $file) {
            $this->queueFile($file->storage ?: 'public', 'order/saved_files/', $file->file_name);
        }
        foreach (['user_files', 'customer_addresses', 'wishlists', 'rental_wishlishes'] as $table) {
            $this->delete($table, ['user_id' => $id]);
        }
        // A guest and a customer can have the same number here.
        foreach (['carts', 'rental_carts', 'rental_cart_user_data'] as $table) {
            $this->delete($table, ['user_id' => $id, 'is_guest' => 0]);
        }

        // Shop rankings and demand counts add these up, so unlink them instead of deleting.
        $this->update('visitor_logs', ['user_id' => $id], ['user_id' => null]);
        $this->update('reel_engagements', ['user_id' => $id], ['user_id' => null]);
        $this->update('urban_goodz_demand_signals', ['customer_id' => $id], ['customer_id' => null]);

        $this->eraseRewritableRows($id);
        // recent_searches is deliberately untouched: it holds admin and vendor searches, never customers'.
    }

    /** Rows a request that was already running can write again after the deletion. Safe to repeat. */
    private function eraseRewritableRows(int $id): void
    {
        $this->delete('user_notifications', ['user_id' => $id]);
        $this->delete('urban_goodz_notifications', ['recipient_type' => 'customer', 'recipient_id' => $id]);
        $this->delete('urban_goodz_notification_preferences', ['recipient_type' => 'customer', 'recipient_id' => $id]);
        $this->delete('ai_companion_contexts', ['user_id' => $id]);
        // The owner's own chats with Monique are in this table under the admin's id.
        foreach (['urban_goodz_ai_conversations', 'ug_backup_ai_conversations_20260803_4f29bff'] as $table) {
            $this->table($table)?->where('customer_id', $id)->where('source', '!=', 'chief_of_staff_chat')->delete();
        }
    }

    private function eraseLogs(int $id): void
    {
        $this->table('urban_goodz_activity_logs')?->where('loggable_type', User::class)->where('loggable_id', $id)->delete();
        $this->table('urban_goodz_activity_logs')?->where('causer_type', User::class)->where('causer_id', $id)->update(['causer_type' => null, 'causer_id' => null]);
        $this->table('ai_action_logs')?->whereIn('affected_user_type', [User::class, 'customer', 'user'])->where('affected_user_id', $id)
            ->update(['before_value' => null, 'after_value' => null, 'reason' => null]);
    }

    /**
     * Roadside help. ID and everything tied to a request with an open safety report is kept until the
     * report is closed (owner's decision, 2026-12-29); finishPending() then comes back here.
     *
     * @return bool whether something was kept back
     */
    private function eraseStranded(int $id): bool
    {
        if (! $this->has('urban_goodz_stranded_requests', 'user_id')) {
            return false;
        }

        $held = $this->requestsUnderReport($id);

        $this->delete('urban_goodz_stranded_nearby_presence', ['user_id' => $id]);
        $this->update('urban_goodz_stranded_responders', ['user_id' => $id], ['is_online' => 0, 'last_latitude' => null, 'last_longitude' => null]);
        $this->table('urban_goodz_stranded_offers')?->where('responder_id', $id)->whereIn('status', ['offered', 'accepted'])->update(['status' => 'declined']);
        DB::table('urban_goodz_stranded_requests')->where('user_id', $id)->where('status', 'draft')->update(['status' => 'cancelled', 'cancelled_at' => now()]);

        DB::table('urban_goodz_stranded_requests')->where('user_id', $id)->whereNotIn('id', $held)->update($this->known('urban_goodz_stranded_requests', [
            // The middle of the coverage report's 0.1 degree square (about 7 miles), so the report stays right.
            'latitude' => DB::raw('FLOOR(latitude * 10) / 10 + 0.05'), 'longitude' => DB::raw('FLOOR(longitude * 10) / 10 + 0.05'),
            'address' => null, 'location_notes' => null, 'destination_latitude' => null, 'destination_longitude' => null, 'destination_address' => null,
            'vehicle_make' => null, 'vehicle_model' => null, 'vehicle_year' => null, 'vehicle_color' => null, 'vehicle_plate' => null,
            'notes' => null, 'photos' => null, 'help_code' => null, 'cancellation_reason' => null,
        ]));

        // The folder holds both people's photos, so files go one by one.
        $messages = $this->table('urban_goodz_stranded_messages')?->where('sender_id', $id)->whereNotIn('request_id', $held)
            ->where('sender_role', '!=', 'system')->get(['id', 'photo_path', 'request_id', 'sender_role']) ?? collect();
        foreach ($messages as $message) {
            $this->queueFile('local', '', $message->photo_path);
        }
        $this->eraseMessagePreviews($id, $messages->pluck('request_id')->unique());
        $this->table('urban_goodz_stranded_messages')?->whereIn('id', $messages->pluck('id'))->delete();

        foreach ($this->table('urban_goodz_stranded_offers')?->where('responder_id', $id)->whereNotIn('request_id', $held)->whereNotNull('vehicle_photo_path')->pluck('id') ?? [] as $offerId) {
            $this->queueUploadDirectory("stranded/offers/{$offerId}");
        }
        $this->table('urban_goodz_stranded_offers')?->where('responder_id', $id)->whereNotIn('request_id', $held)->update($this->known('urban_goodz_stranded_offers', [
            'vehicle_make' => null, 'vehicle_model' => null, 'vehicle_color' => null, 'vehicle_plate' => null, 'vehicle_photo_path' => null,
        ]));
        $this->table('urban_goodz_stranded_ratings')?->where('rater_user_id', $id)->whereNotIn('request_id', $held)->update(['comment' => null]);

        if ($held) {
            return true;
        }

        // Re-uploads leave the old photo behind, so the whole personal folder goes.
        if ($this->table('urban_goodz_stranded_responders')?->where('user_id', $id)->exists()) {
            $this->queueUploadDirectory("stranded/responders/{$id}");
            $this->delete('urban_goodz_stranded_responders', ['user_id' => $id]);
        }
        if ($this->table('urban_goodz_stranded_verifications')?->where('user_id', $id)->exists()) {
            $this->queueDirectory('local', "stranded/verifications/{$id}");
            $this->delete('urban_goodz_stranded_verifications', ['user_id' => $id]);
        }

        return false;
    }

    /** The other person was alerted to each roadside message with a copy of its text. */
    private function eraseMessagePreviews(int $id, \Illuminate\Support\Collection $requestIds): void
    {
        foreach (DB::table('urban_goodz_stranded_requests')->whereIn('id', $requestIds)->pluck('uuid') as $uuid) {
            $notices = $this->table('user_notifications')?->where(fn ($q) => $q->whereNull('user_id')->orWhere('user_id', '!=', $id))
                ->where('data', 'like', '%message\_received%')->where('data', 'like', '%' . $uuid . '%')->get(['id', 'data']) ?? [];
            foreach ($notices as $notice) {
                $data = json_decode((string) $notice->data, true) ?: [];
                if (($data['event'] ?? null) === 'message_received' && ($data['request_uuid'] ?? null) === $uuid) {
                    DB::table('user_notifications')->where('id', $notice->id)->delete();
                }
            }
        }
    }

    /**
     * Requests with an open safety report in which this person took part, on either side. A helper who
     * backed out is no longer on the request, only on the offer that was selected.
     *
     * @return int[]
     */
    private function requestsUnderReport(int $id): array
    {
        if (! $this->has('urban_goodz_stranded_safety_reports', 'resolved_at')) {
            return [];
        }

        return DB::table('urban_goodz_stranded_safety_reports')->whereNull('resolved_at')->where(fn ($q) => $q
            ->where('reporter_user_id', $id)
            ->orWhereIn('request_id', DB::table('urban_goodz_stranded_requests')->where('user_id', $id)->orWhere('assigned_responder_id', $id)->select('id'))
            ->orWhereIn('request_id', DB::table('urban_goodz_stranded_offers')->where('responder_id', $id)->whereNotNull('selected_at')->select('request_id')))
            ->distinct()->pluck('request_id')->map(fn ($v) => (int) $v)->all();
    }

    private function eraseTokens(int $id): void
    {
        if ($this->has('oauth_access_tokens', 'user_id')) {
            $this->table('oauth_refresh_tokens')?->whereIn('access_token_id', DB::table('oauth_access_tokens')->where('user_id', $id)->select('id'))->delete();
            $this->delete('oauth_access_tokens', ['user_id' => $id]);
        }
        $this->delete('oauth_auth_codes', ['user_id' => $id]);
    }

    // ------------------------------------------------------------------ follow-up

    private function finishOne(int $markerId): bool
    {
        $marker = DB::table('urban_goodz_activity_logs')->where('id', $markerId)->where('event', self::EVENT_PENDING)->first();
        if (! $marker) {
            return true;
        }
        $id = (int) $marker->loggable_id;

        // Never act on an id that belongs to an account again.
        if (DB::table('users')->where('id', $id)->exists()) {
            Log::warning('Account erasure: user id is in use again, follow-up skipped', ['marker' => $markerId]);

            return false;
        }

        $this->files = [];
        $held = DB::transaction(function () use ($id, $markerId) {
            $this->eraseRewritableRows($id);
            $held = $this->eraseStranded($id);

            $metadata = json_decode((string) DB::table('urban_goodz_activity_logs')->where('id', $markerId)->lockForUpdate()->value('metadata'), true) ?: [];
            $files = array_merge($metadata['files'] ?? [], array_values($this->files));
            DB::table('urban_goodz_activity_logs')->where('id', $markerId)
                ->update(['metadata' => json_encode(['files' => $files, 'held' => $held]), 'updated_at' => now()]);

            return $held;
        });

        $left = $this->deleteFiles($markerId);
        if ($held || $left > 0 || now()->subHours(self::LATE_WRITE_HOURS)->lt($marker->created_at)) {
            return false;
        }

        DB::table('urban_goodz_activity_logs')->where('id', $markerId)
            ->update(['event' => self::EVENT_DONE, 'metadata' => null, 'updated_at' => now()]);

        return true;
    }

    /** @return int how many files are still there */
    private function deleteFiles(int $markerId): int
    {
        $metadata = json_decode((string) DB::table('urban_goodz_activity_logs')->where('id', $markerId)->value('metadata'), true) ?: [];
        $left = [];

        foreach ($metadata['files'] ?? [] as $file) {
            try {
                $disk = Storage::disk($file['disk']);
                if ($file['dir']) {
                    $disk->deleteDirectory($file['path']);
                    $gone = $disk->allFiles($file['path']) === [];
                } else {
                    $disk->delete($file['path']);
                    $gone = ! $disk->exists($file['path']);
                }
            } catch (\Throwable $e) {
                $gone = false;
            }
            if (! $gone) {
                $left[] = $file;
            }
        }

        if ($left) {
            Log::error('Account erasure: some files could not be deleted, will retry', ['marker' => $markerId, 'count' => count($left)]);
        }
        $metadata['files'] = $left;
        DB::table('urban_goodz_activity_logs')->where('id', $markerId)->update(['metadata' => json_encode($metadata)]);

        return count($left);
    }

    // ------------------------------------------------------------------ files

    private function queueFile(?string $disk, string $folder, ?string $name): void
    {
        $name = trim((string) $name);
        if ($name === '' || $name === 'def.png') {
            return;
        }
        $path = $folder . $name;
        $allowed = '#^(profile|conversation|order|refund|review|reels|creator-avatars|creator-banners|stranded/messages|urban_goodz/fashion_fit/measurement_profiles)/#';
        if (! preg_match($allowed, $path) || str_ends_with($path, '/')) {
            return;
        }
        $this->queue($disk, $path, false);
    }

    /** Images saved as JSON [{"img": name, "storage": disk}], or as bare names on the public disk. */
    private function queueImages(string $folder, ?string $json): void
    {
        $images = json_decode((string) $json, true);
        if (! is_array($images)) {
            $images = $json ? [$json] : [];
        } elseif (isset($images['img'])) {
            $images = [$images];
        }
        foreach ($images as $image) {
            $name = is_array($image) ? ($image['img'] ?? null) : $image;
            // Only bare names are ever written here; a slash means it is not one of our uploads.
            if (is_string($name) && ! str_contains($name, '/')) {
                $this->queueFile(is_array($image) ? ($image['storage'] ?? 'public') : 'public', $folder, $name);
            }
        }
    }

    private function queueDirectory(?string $disk, string $path): void
    {
        if (preg_match('#^(stranded/(verifications|responders|offers)|(public/)?measurements)/[1-9]\d*$#', $path)) {
            $this->queue($disk, $path, true);
        }
    }

    /** For uploads whose row does not say which disk was active at the time. */
    private function queueUploadDirectory(string $path): void
    {
        foreach (array_unique(['public', Helpers::getDisk()]) as $disk) {
            $this->queueDirectory($disk, $path);
        }
    }

    private function queue(?string $disk, string $path, bool $dir): void
    {
        $disk = $disk ?: 'public';
        if (str_contains($path, '..') || str_contains($path, '\\') || str_contains($path, "\0") || ! in_array($disk, ['public', 'local', 's3'], true)) {
            Log::warning('Account erasure: unexpected file reference skipped');

            return;
        }
        $this->files["{$disk}:{$path}"] = ['disk' => $disk, 'path' => $path, 'dir' => $dir];
    }

    // ------------------------------------------------------------------ helpers

    /**
     * payer_id also holds guest and store ids, so the payment must point back to something this customer owns.
     */
    private function customerPayments(object $user): \Illuminate\Database\Query\Builder
    {
        $id = (int) $user->id;

        return DB::table('payment_requests')->where('payer_id', (string) $id)->where(function ($q) use ($id, $user) {
            $q->where('attribute', 'wallet_payments');
            $q->orWhere(fn ($q) => $q->where('attribute', 'order')
                ->whereIn('attribute_id', $this->ownOrders($user)->select('id')));
            if ($this->has('trips', 'is_guest')) {
                $q->orWhere(fn ($q) => $q->where('attribute', 'trip_booking')
                    ->whereIn('attribute_id', DB::table('trips')->where('user_id', $id)->where('is_guest', 0)->select('id')));
            }
        });
    }

    /**
     * An order made from a guest's Order Anywhere request carries the guest's number but not the guest mark,
     * so those are left out by hand.
     */
    private function ownOrders(object $user): \Illuminate\Database\Query\Builder
    {
        $guests = $this->orderAnywhereByOwner($user)[1]->pluck('order_id')->filter()->values()->all();

        return DB::table('orders')->where('user_id', $user->id)->where('is_guest', 0)->whereNotIn('id', $guests);
    }

    private function ownOrderAnywhere(object $user): \Illuminate\Support\Collection
    {
        return $this->orderAnywhereByOwner($user)[0]->values();
    }

    /**
     * A guest checkout stores the guest's number in customer_id with nothing to mark it. Such a row is only
     * this customer's if the contact details match too.
     *
     * @return \Illuminate\Support\Collection[] the customer's requests, then guests' requests
     */
    private function orderAnywhereByOwner(object $user): \Illuminate\Support\Collection
    {
        $email = trim((string) $user->email);
        $digits = fn ($v) => preg_replace('/\D+/', '', (string) $v);
        $phone = $digits($user->phone);

        return ($this->table('order_anywhere_requests')?->where('customer_id', $user->id)->get() ?? collect())
            ->partition(function ($request) use ($user, $email, $phone, $digits) {
                $metadata = json_decode((string) $request->metadata, true) ?: [];
                $guest = ! empty($metadata['auto_routed']) && (string) ($metadata['guest_id'] ?? '') === (string) $user->id;

                return ! $guest
                    || ($email !== '' && strcasecmp($email, trim((string) $request->customer_email)) === 0)
                    || ($phone !== '' && $phone === $digits($request->customer_phone));
            });
    }

    /** Reasons picked from a list say nothing about a person; anything else was typed. @return string[] */
    private function listedReasons(): array
    {
        return $this->reasons ??= collect(['order_cancel_reasons', 'refund_reasons'])
            ->flatMap(fn ($table) => $this->table($table)?->pluck('reason') ?? [])->filter()->values()->all();
    }

    private function scrubColumn(string $table, string $column, callable $match): void
    {
        if (! $this->has($table, $column)) {
            return;
        }
        foreach (DB::table($table)->where($match)->whereNotNull($column)->get(['id', $column]) as $row) {
            DB::table($table)->where('id', $row->id)->update([$column => $this->scrub($row->{$column})]);
        }
    }

    /** Blanks personal values in a JSON column, keeping every key so pages that read them still work. */
    private function scrub(?string $json): ?string
    {
        if ($json === null || $json === '') {
            return $json;
        }
        // A trip without a destination stores the word null, and its pages rely on that.
        if (trim($json) === 'null') {
            return $json;
        }
        $data = json_decode($json, true);
        if (is_string($data)) {
            $data = json_decode($data, true);
        }

        return is_array($data) ? json_encode($this->scrubArray($data)) : json_encode(['contact_person_name' => self::NAME, 'contact_person_number' => '', 'address' => '']);
    }

    private function scrubArray(array $data): array
    {
        static $names = ['contact_person_name', 'customer_name', 'name', 'full_name', 'f_name', 'l_name'];
        static $coordinates = ['latitude', 'longitude', 'lat', 'lng', 'dropoff_latitude', 'dropoff_longitude', 'customer_latitude', 'customer_longitude'];
        static $blank = [
            'contact_person_number', 'contact_person_email', 'customer_phone', 'customer_email', 'phone', 'email', 'contact_number', 'contact_phone', 'contact_email', 'contact_name',
            'address', 'delivery_address', 'dropoff_address', 'location_name', 'road', 'house', 'floor', 'user', 'password', 'guest_id',
            'customer_notes', 'customer_note', 'notes', 'order_note', 'delivery_instruction', 'delivery_instructions', 'unavailable_item_note', 'ip', 'ip_address', 'client_ip', 'user_agent', 'fcm_token', 'cm_firebase_token',
        ];

        foreach ($data as $key => $value) {
            $field = is_string($key) ? strtolower($key) : '';
            if (in_array($field, $blank, true)) {
                // Nested address blocks keep their shape.
                $data[$key] = is_array($value) && $field !== 'user' ? $this->scrubArray($value) : '';
            } elseif (is_array($value)) {
                $data[$key] = $this->scrubArray($value);
            } elseif (in_array($field, $names, true)) {
                $data[$key] = self::NAME;
            } elseif (in_array($field, $coordinates, true) && is_numeric($value)) {
                $data[$key] = (string) round((float) $value, 1);
            }
        }

        return $data;
    }

    /** What a customer typed for a manual payment can be an account name or number. Keep only the method. */
    private function scrubPaymentInfo(?string $json): ?string
    {
        $data = json_decode((string) $json, true);
        if (! is_array($data)) {
            return $json === null ? null : json_encode([]);
        }
        foreach ($data as $key => $value) {
            if (! in_array($key, ['method_id', 'method_name'], true)) {
                $data[$key] = is_array($value) ? [] : '';
            }
        }

        return json_encode($data);
    }

    private function table(string $table): ?\Illuminate\Database\Query\Builder
    {
        return $this->columnsOf($table) ? DB::table($table) : null;
    }

    private function delete(string $table, array $where): void
    {
        // A missing column must never widen the match.
        if (count($this->only($table, array_keys($where))) === count($where)) {
            DB::table($table)->where($where)->delete();
        }
    }

    private function update(string $table, array $where, array $values): void
    {
        $values = $this->known($table, $values);
        if ($values && count($this->only($table, array_keys($where))) === count($where)) {
            DB::table($table)->where($where)->update($values);
        }
    }

    private function has(string $table, string $column): bool
    {
        return in_array($column, $this->columnsOf($table), true);
    }

    /** @return string[] */
    private function only(string $table, array $columns): array
    {
        return array_values(array_intersect($columns, $this->columnsOf($table)));
    }

    private function known(string $table, array $values): array
    {
        return array_intersect_key($values, array_flip($this->columnsOf($table)));
    }

    /** @return string[] */
    private function columnsOf(string $table): array
    {
        return $this->columns[$table] ??= Schema::getColumnListing($table);
    }
}
