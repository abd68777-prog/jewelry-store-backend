<?php

namespace App\Console\Commands;

use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Models\Order;
use App\Services\Orders\OrderStateMachine;
use App\Services\Payments\StripeCheckout;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Stripe\Checkout\Session;
use Throwable;

/**
 * Cancels orders whose payment time ended:
 *
 * - Stripe: a safety net for a webhook that never arrived (FR-PAY-07). Each overdue order is checked with Stripe
 *   first, so a paid one is confirmed and only an unpaid one is cancelled.
 * - Sham Cash: no receipt was uploaded before the deadline (FR-SC-07).
 */
#[Signature('orders:cancel-unpaid')]
#[Description('Cancel orders whose payment time ended, and confirm Stripe orders that were paid')]
class CancelUnpaidOrders extends Command
{
    /** Time left for the webhook, which normally does this. */
    private const GRACE_MINUTES = 2;

    public function handle(StripeCheckout $checkout, OrderStateMachine $stateMachine): int
    {
        $overdue = Order::query()
            ->where('status', OrderStatus::PendingPayment)
            ->where(fn ($query) => $query
                ->where(fn ($stripe) => $stripe->where('payment_method', PaymentMethod::Stripe)->where('expires_at', '<', now()->subMinutes(self::GRACE_MINUTES)))
                ->orWhere(fn ($shamCash) => $shamCash->where('payment_method', PaymentMethod::ShamCash)->where('expires_at', '<', now())))
            ->orderBy('id')
            ->get();

        foreach ($overdue as $order) {
            try {
                if ($order->payment_method === PaymentMethod::ShamCash) {
                    $stateMachine->transition($order, OrderStatus::Cancelled, reason: 'The receipt was not uploaded in time.');
                } elseif ($checkout->close($order)?->status !== Session::STATUS_COMPLETE) {
                    $stateMachine->transition($order, OrderStatus::Cancelled, reason: 'The payment time ended.');
                }
            } catch (Throwable $exception) {
                // Tried again on the next run; one order must not stop the others.
                report($exception);
            }
        }

        $this->info("{$overdue->count()} overdue orders checked.");

        return self::SUCCESS;
    }
}
