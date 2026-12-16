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
 * Safety net for a Stripe webhook that never arrived (FR-PAY-07): each overdue order is checked with Stripe first,
 * so a paid one is confirmed and only an unpaid one is cancelled.
 */
#[Signature('orders:cancel-unpaid')]
#[Description('Cancel Stripe orders whose payment time ended, and confirm those that were paid')]
class CancelUnpaidOrders extends Command
{
    /** Time left for the webhook, which normally does this. */
    private const GRACE_MINUTES = 2;

    public function handle(StripeCheckout $checkout, OrderStateMachine $stateMachine): int
    {
        $overdue = Order::query()
            ->where('status', OrderStatus::PendingPayment)
            ->where('payment_method', PaymentMethod::Stripe)
            ->where('expires_at', '<', now()->subMinutes(self::GRACE_MINUTES))
            ->orderBy('id')
            ->get();

        foreach ($overdue as $order) {
            try {
                if ($checkout->close($order)?->status !== Session::STATUS_COMPLETE) {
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
