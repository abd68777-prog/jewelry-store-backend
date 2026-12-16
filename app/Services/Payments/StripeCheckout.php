<?php

namespace App\Services\Payments;

use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Exceptions\ApiException;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\User;
use App\Services\Orders\OrderStateMachine;
use Illuminate\Support\Facades\Cache;
use Stripe\Checkout\Session;

/**
 * Opens and closes the Stripe Checkout page of an order, in the order's own currency (FR-PAY-01..05, FR-CUR-07).
 * Which cards and wallets appear is set in the Stripe dashboard.
 */
class StripeCheckout
{
    /** Stripe accepts 30 minutes at least; the extra minute covers the time the request takes. */
    private const SESSION_MINUTES = 31;

    private const INTEGRATION_IDENTIFIER = 'jewelry_store_checkout_qmzvktha';

    public function __construct(
        private readonly StripeGateway $stripe,
        private readonly StripePaymentRecorder $recorder,
        private readonly OrderStateMachine $stateMachine,
    ) {}

    /**
     * The payment page of an unpaid Stripe order. Asking again returns the same page, so an order can never have
     * two pages open and be paid twice.
     *
     * @throws ApiException payment_unavailable
     */
    public function open(Order $order): void
    {
        if ($order->payment_method !== PaymentMethod::Stripe) {
            return;
        }

        Cache::lock("stripe-checkout-{$order->id}", 180)->block(15, function () use ($order): void {
            if ($order->refresh()->status !== OrderStatus::PendingPayment || $order->payments()->whereNotNull('stripe_session_id')->exists()) {
                return;
            }

            $session = $this->stripe->createSession($this->sessionParameters($order));

            $order->payments()->create([
                'method' => PaymentMethod::Stripe,
                'status' => PaymentStatus::Unpaid,
                'amount' => $order->total,
                'currency' => $order->currency,
                'stripe_session_id' => $session->id,
                'checkout_url' => $session->url,
            ]);
            $order->update(['expires_at' => $session->expires_at]);
        });
    }

    /**
     * Close the payment pages of the customer's unpaid orders and cancel them before a new order replaces them. If
     * one was paid in the meantime it is confirmed, and the new order is refused so the customer does not pay twice.
     *
     * @throws ApiException payment_processing, payment_unavailable
     */
    public function cancelUnpaid(User $user, int $marketId): void
    {
        $orders = $user->orders()
            ->where('market_id', $marketId)
            ->where('payment_method', PaymentMethod::Stripe)
            ->where('status', OrderStatus::PendingPayment)
            ->get();

        foreach ($orders as $order) {
            $this->cancel($order, null, 'Replaced by a newer order.');
        }
    }

    /**
     * Cancel an order. The payment page of an unpaid one is closed first, so a cancelled order can never be paid; if
     * it was paid in the meantime it is confirmed instead and the caller decides again.
     *
     * @throws ApiException payment_processing, payment_unavailable, invalid_transition
     */
    public function cancel(Order $order, ?User $actor, ?string $reason): void
    {
        $isOpen = $order->payment_method === PaymentMethod::Stripe && $order->status === OrderStatus::PendingPayment;

        if ($isOpen && $this->close($order)?->status === Session::STATUS_COMPLETE) {
            throw new ApiException('payment_processing', __('Order :number was just paid. Check it before continuing.', ['number' => $order->number]), 409, ['number' => $order->number]);
        }

        $this->stateMachine->transition($order, OrderStatus::Cancelled, $actor, $reason);
    }

    /**
     * Close the order's payment page, and record the payment if it was already made.
     *
     * @throws ApiException payment_unavailable
     */
    public function close(Order $order): ?Session
    {
        $sessionId = $order->payments()->whereNotNull('stripe_session_id')->latest('id')->value('stripe_session_id');
        $session = $sessionId === null ? null : $this->stripe->closeSession($sessionId);

        if ($session?->status === Session::STATUS_COMPLETE) {
            $this->recorder->completed($order, $session);
        }

        return $session;
    }

    /**
     * @return array<string, mixed>
     */
    private function sessionParameters(Order $order): array
    {
        $currency = strtolower($order->currency);
        $metadata = ['order_id' => (string) $order->id, 'order_number' => $order->number];

        $parameters = [
            'mode' => 'payment',
            'client_reference_id' => $order->number,
            'customer_email' => $order->customer_email,
            // The API does not list Arabic, so Arabic orders follow the browser's language.
            'locale' => $order->locale === 'en' ? 'en' : 'auto',
            'line_items' => $order->items->map(fn (OrderItem $item): array => $this->lineItem($item, $order->locale, $currency))->all(),
            'shipping_options' => [['shipping_rate_data' => [
                'type' => 'fixed_amount',
                'display_name' => __('Shipping', [], $order->locale),
                'fixed_amount' => ['amount' => $order->shipping, 'currency' => $currency],
            ]]],
            // The customer pays exactly the amount and currency of the order.
            'adaptive_pricing' => ['enabled' => false],
            'metadata' => $metadata,
            'payment_intent_data' => ['metadata' => $metadata, 'description' => $order->number],
            'integration_identifier' => self::INTEGRATION_IDENTIFIER,
            'expires_at' => now()->addMinutes(self::SESSION_MINUTES)->getTimestamp(),
            'success_url' => str_replace('{order}', $order->number, (string) config('services.stripe.success_url')),
            'cancel_url' => str_replace('{order}', $order->number, (string) config('services.stripe.cancel_url')),
        ];

        if ($order->discount > 0) {
            $parameters['discounts'] = [['coupon' => $this->stripe->createDiscount($order->discount, $currency, $order->coupon_code ?? $order->number)]];
        }

        return $parameters;
    }

    /**
     * @return array<string, mixed>
     */
    private function lineItem(OrderItem $item, string $locale, string $currency): array
    {
        $options = collect($item->options)->filter()->pluck("name_{$locale}")->implode(' / ');

        return [
            'quantity' => $item->quantity,
            'price_data' => [
                'currency' => $currency,
                'unit_amount' => $item->unit_price,
                'product_data' => [
                    'name' => $item->getAttribute("name_{$locale}"),
                    ...($options !== '' ? ['description' => $options] : []),
                    'metadata' => ['sku' => $item->sku],
                ],
            ],
        ];
    }
}
