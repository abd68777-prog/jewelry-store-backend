<?php

namespace App\Services\Payments;

use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Exceptions\ApiException;
use App\Models\Cart;
use App\Models\Order;
use App\Models\Payment;
use App\Services\Orders\OrderStateMachine;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Stripe\Checkout\Session;

/**
 * Applies the result of a Stripe session to its order, once, whoever reports it first: the webhook or the check
 * before an order is cancelled (BR-12, FR-PAY-05..07, FR-PAY-09).
 *
 * Money that was received is always recorded. When the order cannot be confirmed (another amount, or it was
 * already cancelled) it gets an internal note, so the owner can refund it or contact the customer.
 */
class StripePaymentRecorder
{
    public function __construct(private readonly OrderStateMachine $stateMachine) {}

    /**
     * The customer finished the payment page. Some methods only pay later; the order then waits without a deadline.
     */
    public function completed(Order $order, Session $session): void
    {
        if ($session->payment_status === Session::PAYMENT_STATUS_UNPAID) {
            Order::query()->whereKey($order->id)->where('status', OrderStatus::PendingPayment)->update(['expires_at' => null]);

            return;
        }

        DB::transaction(function () use ($order, $session): void {
            // Same lock order as checkout: cart, then order.
            $cart = Cart::query()->where('user_id', $order->user_id)->lockForUpdate()->first();
            $order = Order::query()->lockForUpdate()->findOrFail($order->id);
            $payment = $this->payment($order, $session);

            if ($payment->status === PaymentStatus::Paid) {
                return;
            }

            $currency = strtoupper((string) $session->currency);
            $isExactAmount = $session->amount_total === $order->total && $currency === $order->currency;

            $payment->fill([
                'status' => PaymentStatus::Paid,
                'amount' => $session->amount_total,
                'currency' => $currency,
                'stripe_payment_intent_id' => is_string($session->payment_intent) ? $session->payment_intent : $session->payment_intent?->id,
                'paid_at' => now(),
            ])->save();
            $order->update(['payment_status' => PaymentStatus::Paid, 'expires_at' => null]);

            if (! $isExactAmount) {
                $this->needsAttention($order, 'Stripe received an amount other than the order total. The order was not confirmed.');

                return;
            }

            try {
                $this->stateMachine->transition($order, OrderStatus::Confirmed);
            } catch (ApiException $exception) {
                $this->needsAttention($order, 'The payment arrived but the order could not be confirmed. Refund it or contact the customer.', $exception->errorCode);

                return;
            }

            if ($cart !== null) {
                $this->removeFromCart($cart, $order);
            }
        });
    }

    /**
     * The session ended without a payment, or a delayed payment failed.
     */
    public function notPaid(Order $order, Session $session, string $reason, PaymentStatus $paymentStatus = PaymentStatus::Unpaid): void
    {
        DB::transaction(function () use ($order, $session, $reason, $paymentStatus): void {
            $order = Order::query()->lockForUpdate()->findOrFail($order->id);
            $payment = $this->payment($order, $session);

            if ($payment->status === PaymentStatus::Paid) {
                return;
            }

            $payment->fill(['status' => $paymentStatus])->save();

            if ($order->status === OrderStatus::PendingPayment) {
                $this->stateMachine->transition($order, OrderStatus::Cancelled, reason: $reason, attributes: ['payment_status' => $paymentStatus]);
            }
        });
    }

    private function payment(Order $order, Session $session): Payment
    {
        return $order->payments()->firstOrNew(['stripe_session_id' => $session->id], [
            'method' => PaymentMethod::Stripe,
            'status' => PaymentStatus::Unpaid,
            'amount' => $order->total,
            'currency' => $order->currency,
        ]);
    }

    /**
     * The cart stayed during the payment; take out what was bought and keep anything added since.
     */
    private function removeFromCart(Cart $cart, Order $order): void
    {
        $bought = $order->stockLines();

        foreach ($cart->items()->whereIn('product_variant_id', array_keys($bought))->get() as $item) {
            $left = $item->quantity - $bought[$item->product_variant_id];

            if ($left > 0) {
                $item->update(['quantity' => $left]);
            } else {
                $item->delete();
            }
        }

        if ($cart->coupon_id !== null && $cart->coupon_id === $order->coupon_id) {
            $cart->coupon()->dissociate()->save();
        }
    }

    private function needsAttention(Order $order, string $note, ?string $errorCode = null): void
    {
        $order->notes()->create(['body' => $note]);
        Log::critical($note, ['order' => $order->number, 'error' => $errorCode]);
    }
}
