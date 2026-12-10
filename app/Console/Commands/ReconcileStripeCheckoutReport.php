<?php

namespace App\Console\Commands;

use App\Http\Controllers\StripePaymentController;
use App\Models\PaymentRequest;
use Illuminate\Console\Command;

/**
 * Read-only daily reconciliation for the legacy store-checkout Stripe gateway. Lists every
 * payment_requests row tagged attribute = 'order' in the window, looks each one up at Stripe by
 * its stored Checkout Session id, and flags any mismatch between what Stripe says and what the
 * local row says. Never calls completePaidSession() or writes anything — ReconcileStripeCheckout
 * (the scheduled command) is the one that fixes mismatches; this one only reports them for a human
 * to read, so it is safe to run against production at any time, including right after a live-mode
 * cutover, without risk of mutating a single row.
 */
class ReconcileStripeCheckoutReport extends Command
{
    protected $signature = 'payments:reconcile-checkout-report {--hours=24 : How far back to look}';

    protected $description = 'Read-only: list store-checkout orders next to their Stripe Checkout Session status and flag mismatches';

    public function handle(): int
    {
        $controller = app(StripePaymentController::class);
        $since = now()->subHours((int) $this->option('hours'));

        $rows = PaymentRequest::query()
            ->where('payment_method', 'stripe')
            ->where('attribute', 'order')
            ->where('created_at', '>=', $since)
            ->orderBy('created_at')
            ->get();

        if ($rows->isEmpty()) {
            $this->info("No store-checkout Stripe payment_requests rows in the last {$this->option('hours')}h.");

            return self::SUCCESS;
        }

        $this->table(
            ['order_id', 'local is_paid', 'stripe status', 'stripe payment_status', 'flag'],
            $rows->map(function (PaymentRequest $row) use ($controller) {
                $extra = json_decode((string) $row->additional_data, true) ?: [];
                $sessionId = $extra['stripe_session_id'] ?? null;

                if (! $sessionId) {
                    // Pre-reconciler-era rows never stored a session id — nothing to check them against.
                    return [$row->attribute_id, $row->is_paid, '—', '—', 'NO_SESSION_ID_STORED'];
                }

                try {
                    $session = $controller->retrieveSession($sessionId);
                } catch (\Throwable $e) {
                    return [$row->attribute_id, $row->is_paid, 'ERROR', $e->getMessage(), 'LOOKUP_FAILED'];
                }

                $stripePaid = $session->payment_status === 'paid' && $session->status === 'complete';
                $localPaid = (bool) $row->is_paid;

                $flag = match (true) {
                    $stripePaid && ! $localPaid => 'MISMATCH: Stripe took the money, order still unpaid (likely a closed-tab case)',
                    ! $stripePaid && $localPaid => 'MISMATCH: order marked paid but Stripe does not confirm it',
                    default => 'ok',
                };

                return [$row->attribute_id, $row->is_paid, $session->status, $session->payment_status, $flag];
            })->all()
        );

        $mismatches = $rows->filter(function (PaymentRequest $row) use ($controller) {
            $extra = json_decode((string) $row->additional_data, true) ?: [];
            $sessionId = $extra['stripe_session_id'] ?? null;
            if (! $sessionId) {
                return false;
            }
            try {
                $session = $controller->retrieveSession($sessionId);
            } catch (\Throwable $e) {
                return true;
            }
            $stripePaid = $session->payment_status === 'paid' && $session->status === 'complete';

            return $stripePaid !== (bool) $row->is_paid;
        })->count();

        $this->info("Checked {$rows->count()} order(s), {$mismatches} mismatch(es) flagged.");

        return $mismatches > 0 ? self::FAILURE : self::SUCCESS;
    }
}
