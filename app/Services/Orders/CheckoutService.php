<?php

namespace App\Services\Orders;

use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\PriceType;
use App\Enums\StockState;
use App\Exceptions\ApiException;
use App\Models\Address;
use App\Models\Cart;
use App\Models\OptionValue;
use App\Models\Order;
use App\Models\User;
use App\Services\StoreSettings;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Turns a priced cart into an order (UC-03, UC-04, FR-CHK-07..08, BR-02, BR-22). Prices, address and names are
 * copied, so later changes do not touch the order.
 *
 * - Stripe: the pieces are held for 30 minutes and the cart stays until the payment succeeds, so a customer who
 *   cancels the payment finds it again. StripeCheckout cancels the customer's previous unpaid order first.
 * - Sham Cash: the cart is emptied, and the pieces are held once the receipt is uploaded.
 */
class CheckoutService
{
    public const STRIPE_MINUTES = 30;

    public function __construct(
        private readonly OrderStateMachine $stateMachine,
        private readonly StoreSettings $settings,
    ) {}

    public function existing(User $user, string $idempotencyKey): ?Order
    {
        return $user->orders()->where('idempotency_key', $idempotencyKey)->first();
    }

    /**
     * @param  array<string, mixed>  $pricing  CartPricer::price() result for the address's region
     */
    public function place(User $user, Cart $cart, Address $address, array $pricing, string $idempotencyKey): Order
    {
        return DB::transaction(function () use ($user, $cart, $address, $pricing, $idempotencyKey): Order {
            Cart::query()->whereKey($cart->id)->lockForUpdate()->first();

            // The same request sent twice waits for the lock above, then finds the first one's order.
            $existing = $this->existing($user, $idempotencyKey);

            if ($existing !== null) {
                return $existing;
            }

            $this->assertUnchanged($cart, $pricing);
            $isStripe = $cart->market->payment_method === PaymentMethod::Stripe;

            if ($isStripe) {
                $this->assertNoOtherUnpaid($user, $cart);
            }

            $order = Order::create([
                'user_id' => $user->id,
                'market_id' => $cart->market_id,
                'region_id' => $address->region_id,
                'coupon_id' => $cart->coupon_id,
                'coupon_code' => $cart->coupon?->code,
                'idempotency_key' => $idempotencyKey,
                'status' => OrderStatus::PendingPayment,
                'payment_status' => PaymentStatus::Unpaid,
                'payment_method' => $cart->market->payment_method,
                'stock_state' => StockState::None,
                'currency' => $pricing['currency']['code'],
                'currency_decimals' => $pricing['currency']['decimals'],
                'rate_per_usd' => $pricing['currency']['rate_per_usd'],
                'subtotal' => $pricing['subtotal'],
                'discount' => $pricing['discount'],
                'shipping' => $pricing['shipping'],
                'total' => $pricing['total'],
                'subtotal_usd_cents' => $pricing['usd']['subtotal'],
                'discount_usd_cents' => $pricing['usd']['discount'],
                'shipping_usd_cents' => $pricing['usd']['shipping'],
                'total_usd_cents' => $pricing['usd']['total'],
                'customer_name' => $address->recipient_name,
                'customer_email' => $user->email,
                'customer_phone' => $address->phone,
                'shipping_address' => $this->addressCopy($address),
                'locale' => app()->getLocale(),
                'expires_at' => $this->paymentDeadline($isStripe),
            ]);

            $this->copyLines($cart, $order, $pricing);
            $order->statusLogs()->create(['to_status' => OrderStatus::PendingPayment, 'user_id' => $user->id]);

            if ($isStripe) {
                $this->stateMachine->reserve($order);
            } else {
                $cart->items()->delete();
                $cart->coupon()->dissociate()->save();
            }

            return $order;
        });
    }

    /**
     * Another tab may have changed the cart, or ordered it, between pricing and the lock.
     *
     * @param  array<string, mixed>  $pricing
     */
    private function assertUnchanged(Cart $cart, array $pricing): void
    {
        $priced = collect($pricing['lines'])->pluck('quantity', 'variant_id')->sortKeys()->all();
        $current = $cart->items()->pluck('quantity', 'product_variant_id')->sortKeys()->all();

        if ($priced !== $current) {
            throw new ApiException('cart_changed', __('Your cart has changed. Review it before ordering.'), 409, ['notices' => []]);
        }
    }

    /**
     * The previous unpaid order was cancelled before this point, together with its payment page. One that appeared
     * since comes from another tab, and its page may already be open.
     */
    private function assertNoOtherUnpaid(User $user, Cart $cart): void
    {
        $exists = $user->orders()
            ->where('market_id', $cart->market_id)
            ->where('payment_method', PaymentMethod::Stripe)
            ->where('status', OrderStatus::PendingPayment)
            ->exists();

        if ($exists) {
            throw new ApiException('cart_changed', __('Your cart has changed. Review it before ordering.'), 409, ['notices' => []]);
        }
    }

    private function paymentDeadline(bool $isStripe): Carbon
    {
        return $isStripe
            ? now()->addMinutes(self::STRIPE_MINUTES)
            : now()->addHours((int) $this->settings->get('sham_cash.receipt_deadline_hours'));
    }

    /**
     * @return array<string, mixed>
     */
    private function addressCopy(Address $address): array
    {
        return [
            'region' => $address->region->only(['code', 'name_ar', 'name_en']),
            ...$address->only(['recipient_name', 'phone', 'city', 'area', 'street', 'building', 'address_details', 'notes']),
        ];
    }

    /**
     * @param  array<string, mixed>  $pricing
     */
    private function copyLines(Cart $cart, Order $order, array $pricing): void
    {
        $items = $cart->items->keyBy('id');

        foreach ($pricing['lines'] as $line) {
            $variant = $items[$line['item_id']]->variant;

            $order->items()->create([
                'product_id' => $line['product_id'],
                'product_variant_id' => $variant->id,
                'sku' => $variant->sku,
                'name_ar' => $variant->product->name_ar,
                'name_en' => $variant->product->name_en,
                'options' => ['metal' => $this->optionCopy($variant->metal), 'size' => $this->optionCopy($variant->size)],
                'quantity' => $line['quantity'],
                'price_type' => PriceType::from($line['price_type']),
                'unit_price' => $line['unit_price'],
                'line_total' => $line['line_total'],
                'unit_price_usd_cents' => $line['unit_price_usd'],
                'line_total_usd_cents' => $line['line_total_usd'],
            ]);
        }
    }

    /**
     * @return array<string, string>|null
     */
    private function optionCopy(?OptionValue $value): ?array
    {
        return $value?->only(['code', 'name_ar', 'name_en']);
    }
}
