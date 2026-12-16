<?php

namespace App\Services\Orders;

use App\Enums\CancellationStatus;
use App\Enums\OrderStatus;
use App\Exceptions\ApiException;
use App\Models\Order;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Payments\StripeCheckout;
use Illuminate\Support\Facades\DB;

/**
 * Cancelling by the customer (FR-ACC-02). An unpaid order is cancelled at once. A confirmed one only gets a request:
 * staff approve it by cancelling the order, or decline it, and cannot prepare the order before that.
 */
class OrderCancellations
{
    public function __construct(
        private readonly StripeCheckout $stripeCheckout,
        private readonly AuditLogger $auditLogger,
    ) {}

    /**
     * @throws ApiException order_not_cancellable, payment_processing, payment_unavailable
     */
    public function cancelByCustomer(Order $order, User $customer, ?string $reason): void
    {
        if ($order->status === OrderStatus::PendingPayment) {
            $this->stripeCheckout->cancel($order, $customer, $reason ?? 'Cancelled by the customer.');

            return;
        }

        DB::transaction(function () use ($order, $reason): void {
            $order = Order::query()->lockForUpdate()->findOrFail($order->id);

            if (! $order->canBeCancelledByCustomer()) {
                throw new ApiException('order_not_cancellable', __('This order can no longer be cancelled here. Contact us for help.'), 409, ['status' => $order->status]);
            }

            $order->update(['cancellation_requested_at' => now(), 'cancellation_reason' => $reason]);
        });
    }

    /**
     * @throws ApiException no_cancellation_request
     */
    public function decline(Order $order, User $user, string $reason): void
    {
        DB::transaction(function () use ($order, $user, $reason): void {
            $order = Order::query()->lockForUpdate()->findOrFail($order->id);

            if ($order->cancellationStatus() !== CancellationStatus::Pending) {
                throw new ApiException('no_cancellation_request', __('This order has no cancellation request waiting for a decision.'), 409, ['status' => $order->status]);
            }

            $order->update(['cancellation_declined_at' => now(), 'cancellation_decline_reason' => $reason]);
            $this->auditLogger->record($user, 'order.cancellation_declined', $order, ['new' => ['order' => $order->number, 'reason' => $reason]]);
        });
    }
}
