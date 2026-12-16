<?php

namespace App\Services\Payments;

use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\RefundStatus;
use App\Exceptions\ApiException;
use App\Models\Order;
use App\Models\Payment;
use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Stripe\Refund as StripeRefund;

/**
 * Records refunds in the order's currency and keeps its payment status in step (FR-PAY-10..11, BR-23). It never
 * moves money: Stripe refunds are made in the Stripe dashboard and reported by its webhook, and Sham Cash ones are
 * transferred by hand.
 */
class RefundRecorder
{
    public function __construct(private readonly AuditLogger $auditLogger) {}

    /**
     * Apply the state of a Stripe refund. Events may repeat or arrive out of order.
     */
    public function fromStripe(Order $order, StripeRefund $stripeRefund): void
    {
        DB::transaction(function () use ($order, $stripeRefund): void {
            $order = Order::query()->lockForUpdate()->findOrFail($order->id);
            $status = match ($stripeRefund->status) {
                StripeRefund::STATUS_SUCCEEDED => RefundStatus::Succeeded,
                StripeRefund::STATUS_FAILED, StripeRefund::STATUS_CANCELED => RefundStatus::Failed,
                default => RefundStatus::Pending,
            };
            $refund = $order->refunds()->firstOrNew(['stripe_refund_id' => $stripeRefund->id]);
            $isLateEvent = $refund->exists && ($status === RefundStatus::Pending || $refund->status === RefundStatus::Failed);

            if ($isLateEvent || $refund->status === $status) {
                return;
            }

            $refund->fill([
                'payment_id' => $order->payments()->where('stripe_payment_intent_id', $this->paymentIntentId($stripeRefund))->value('id'),
                'amount' => $stripeRefund->amount,
                'currency' => strtoupper($stripeRefund->currency),
                'status' => $status,
                'reason' => $stripeRefund->reason,
            ])->save();

            if ($status === RefundStatus::Failed) {
                $note = 'A Stripe refund failed, so the customer did not get the money back. Check it in Stripe.';
                $order->notes()->create(['body' => $note]);
                Log::critical($note, ['order' => $order->number, 'refund' => $stripeRefund->id]);
            }

            $this->updatePaymentStatus($order);
        });
    }

    /**
     * The order a Stripe refund belongs to, or null for payments made outside the store.
     */
    public function orderOf(StripeRefund $stripeRefund): ?Order
    {
        $paymentIntentId = $this->paymentIntentId($stripeRefund);

        return $paymentIntentId === null ? null : Payment::query()->where('stripe_payment_intent_id', $paymentIntentId)->first()?->order;
    }

    /**
     * Record money already sent back through Sham Cash.
     *
     * @throws ApiException refund_in_stripe, refund_exceeds_payment
     */
    public function recordManual(Order $order, int $amount, string $reason, User $user): void
    {
        DB::transaction(function () use ($order, $amount, $reason, $user): void {
            $order = Order::query()->lockForUpdate()->findOrFail($order->id);

            if ($order->payment_method === PaymentMethod::Stripe) {
                throw new ApiException('refund_in_stripe', __('Refund this payment in the Stripe dashboard. It is recorded here automatically.'), 409);
            }

            $refundable = $order->refundableAmount();

            if ($amount > $refundable) {
                throw new ApiException('refund_exceeds_payment', __('The amount is more than what can still be refunded.'), 422, ['refundable' => $refundable]);
            }

            $refund = $order->refunds()->create([
                'payment_id' => $order->payments()->where('status', PaymentStatus::Paid)->value('id'),
                'amount' => $amount,
                'currency' => $order->currency,
                'status' => RefundStatus::Succeeded,
                'reason' => $reason,
                'user_id' => $user->id,
            ]);
            $this->auditLogger->record($user, 'refund.recorded', $refund, ['new' => ['order' => $order->number, 'amount' => $amount, 'currency' => $order->currency]]);
            $this->updatePaymentStatus($order);
        });
    }

    private function updatePaymentStatus(Order $order): void
    {
        $order->unsetRelation('refunds');

        $order->update(['payment_status' => match (true) {
            $order->refundedAmount() === 0 => PaymentStatus::Paid,
            $order->refundableAmount() === 0 => PaymentStatus::Refunded,
            default => PaymentStatus::PartiallyRefunded,
        }]);
    }

    private function paymentIntentId(StripeRefund $stripeRefund): ?string
    {
        return is_string($stripeRefund->payment_intent) ? $stripeRefund->payment_intent : $stripeRefund->payment_intent?->id;
    }
}
