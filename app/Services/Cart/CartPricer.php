<?php

namespace App\Services\Cart;

use App\Enums\CouponType;
use App\Exceptions\ApiException;
use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Category;
use App\Models\Coupon;
use App\Models\Currency;
use App\Models\Region;
use App\Services\CurrencyConverter;
use App\Services\MarketContext;
use App\Services\StoreSettings;

/**
 * Prices a cart (BR-11..15, BR-20..21, BR-24..27, FR-WHS-10..12):
 *
 * - each line's unit price is converted from USD to the display currency first, then multiplied by the
 *   quantity, so the amounts shown are exactly the amounts charged;
 * - approved traders get the wholesale price on a product once all its variants in the cart reach the
 *   product's minimum quantity; otherwise a hint says how many pieces are missing;
 * - one coupon, on the items subtotal before shipping, excluding wholesale lines unless the coupon allows them;
 * - shipping from the delivery region, free when the subtotal after discount reaches the market's threshold.
 *
 * Every amount is an integer in the currency's minor units; "usd" holds the same figures in USD cents.
 */
class CartPricer
{
    public function __construct(
        private readonly CurrencyConverter $converter,
        private readonly CouponValidator $couponValidator,
        private readonly MarketContext $marketContext,
        private readonly StoreSettings $settings,
    ) {}

    /**
     * Requires the cart's items with variant.product loaded.
     *
     * @param  bool  $strictCoupon  throw when the coupon does not apply (when applying it) instead of dropping it
     * @return array<string, mixed>
     */
    public function price(Cart $cart, ?Region $shippingRegion = null, bool $strictCoupon = false): array
    {
        $currency = $this->currencyFor($cart, $shippingRegion);
        $lines = $this->lines($cart, $currency);

        $subtotal = array_sum(array_column($lines, 'line_total'));
        $subtotalUsd = array_sum(array_column($lines, 'line_total_usd'));

        [$discount, $discountUsd, $couponError] = $this->discount($cart, $lines, $currency, $subtotalUsd, $strictCoupon);

        $freeShipping = $this->freeShipping($cart, $currency, $subtotal - $discount);
        $shipping = $shippingUsd = null;

        if ($shippingRegion !== null) {
            $isFree = $freeShipping !== null && $freeShipping['remaining'] === 0;
            $shipping = $isFree ? 0 : $this->convert($shippingRegion->shipping_fee_cents, $currency);
            $shippingUsd = $isFree ? 0 : $shippingRegion->shipping_fee_cents;
        }

        return [
            'currency' => ['code' => $currency->code, 'decimals' => $currency->decimals, 'rate_per_usd' => (string) $currency->rate_per_usd],
            'lines' => $lines,
            'coupon' => $cart->coupon === null ? null : ['code' => $cart->coupon->code, 'type' => $cart->coupon->type, 'value' => $cart->coupon->value],
            'coupon_error' => $couponError,
            'subtotal' => $subtotal,
            'discount' => $discount,
            'shipping' => $shipping,
            'total' => $subtotal - $discount + ($shipping ?? 0),
            'free_shipping' => $freeShipping,
            'usd' => [
                'subtotal' => $subtotalUsd,
                'discount' => $discountUsd,
                'shipping' => $shippingUsd,
                'total' => $subtotalUsd - $discountUsd + ($shippingUsd ?? 0),
            ],
        ];
    }

    /**
     * The delivery region fixes the currency (FR-CUR-06); before an address the visitor's display currency is used.
     */
    private function currencyFor(Cart $cart, ?Region $shippingRegion): Currency
    {
        $currency = $shippingRegion?->loadMissing('currency')->currency;

        if ($currency === null && $this->marketContext->market()->is($cart->market)) {
            $currency = $this->marketContext->currency();
        }

        $currency ??= $cart->market->regions()->active()->orderBy('sort_order')->orderBy('id')->with('currency')->first()?->currency;

        return $currency ?? throw new ApiException('currency_unavailable', __('No currency is configured for this market.'), 503);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function lines(Cart $cart, Currency $currency): array
    {
        $isTrader = $cart->market->wholesale_enabled && $cart->user?->isApprovedTrader() === true;
        $defaultMinimum = (int) $this->settings->get('wholesale.default_min_quantity');
        $quantityByProduct = $cart->items->groupBy(fn (CartItem $item) => $item->variant->product_id)->map->sum('quantity');

        return $cart->items->map(function (CartItem $item) use ($isTrader, $defaultMinimum, $quantityByProduct, $currency): array {
            $variant = $item->variant;
            $product = $variant->product;
            $wholesaleCents = $variant->wholesale_price_cents ?? $product->wholesale_price_cents;
            $minimum = $product->wholesale_min_quantity ?? $defaultMinimum;
            $productQuantity = $quantityByProduct[$product->id];

            $isWholesale = $isTrader && $wholesaleCents !== null && $productQuantity >= $minimum;
            $unitUsd = $isWholesale ? $wholesaleCents : $product->price_cents;
            $unit = $this->convert($unitUsd, $currency);

            return [
                'item_id' => $item->id,
                'product_id' => $product->id,
                'category_id' => $product->category_id,
                'variant_id' => $variant->id,
                'quantity' => $item->quantity,
                'price_type' => $isWholesale ? 'wholesale' : 'retail',
                'unit_price' => $unit,
                'line_total' => $unit * $item->quantity,
                'unit_price_usd' => $unitUsd,
                'line_total_usd' => $unitUsd * $item->quantity,
                'wholesale_hint' => $isTrader && $wholesaleCents !== null && ! $isWholesale
                    ? ['min_quantity' => $minimum, 'missing_quantity' => $minimum - $productQuantity]
                    : null,
            ];
        })->values()->all();
    }

    /**
     * @param  list<array<string, mixed>>  $lines
     * @return array{0: int, 1: int, 2: array{code: string, message: string}|null}
     */
    private function discount(Cart $cart, array $lines, Currency $currency, int $subtotalUsd, bool $strict): array
    {
        $coupon = $cart->coupon;

        if ($coupon === null) {
            return [0, 0, null];
        }

        try {
            $this->couponValidator->assertUsable($coupon, $cart, $cart->user);

            return $this->couponAmounts($coupon, $lines, $currency, $subtotalUsd);
        } catch (ApiException $exception) {
            if ($strict) {
                throw $exception;
            }

            $cart->coupon()->dissociate()->save();

            return [0, 0, ['code' => $exception->errorCode, 'message' => $exception->getMessage()]];
        }
    }

    /**
     * @param  list<array<string, mixed>>  $lines
     * @return array{0: int, 1: int, 2: null}
     */
    private function couponAmounts(Coupon $coupon, array $lines, Currency $currency, int $subtotalUsd): array
    {
        if ($coupon->min_subtotal_cents !== null && $subtotalUsd < $coupon->min_subtotal_cents) {
            $minimum = $this->convert($coupon->min_subtotal_cents, $currency);

            throw $this->couponValidator->refuse('coupon_min_subtotal', __('This discount code needs a subtotal of at least :amount :currency.', [
                'amount' => number_format($minimum / 10 ** $currency->decimals, $currency->decimals),
                'currency' => $currency->code,
            ]), ['min_subtotal' => $minimum]);
        }

        $categoryIds = $coupon->loadMissing('categories')->categories->modelKeys();
        $subcategoryIds = $categoryIds === [] ? [] : Category::query()->whereIn('parent_id', $categoryIds)->pluck('id')->all();
        $allowedCategories = [...$categoryIds, ...$subcategoryIds];

        $eligible = array_filter($lines, fn (array $line) => ($line['price_type'] === 'retail' || $coupon->applies_to_wholesale)
            && ($allowedCategories === [] || in_array($line['category_id'], $allowedCategories, true)));

        $eligibleTotal = array_sum(array_column($eligible, 'line_total'));
        $eligibleUsd = array_sum(array_column($eligible, 'line_total_usd'));

        if ($eligibleTotal === 0) {
            throw $this->couponValidator->refuse('coupon_not_applicable', __('This discount code does not apply to the items in your cart.'));
        }

        if ($coupon->type === CouponType::Percentage) {
            $multiple = max(1, $currency->rounding_multiple);
            $discount = intdiv($eligibleTotal * $coupon->value + 50 * $multiple, 100 * $multiple) * $multiple;
            $discountUsd = intdiv($eligibleUsd * $coupon->value + 50, 100);

            return [min($discount, $eligibleTotal), min($discountUsd, $eligibleUsd), null];
        }

        return [
            min($this->convert($coupon->value, $currency), $eligibleTotal),
            min($coupon->value, $eligibleUsd),
            null,
        ];
    }

    /**
     * @return array{threshold: int, remaining: int}|null
     */
    private function freeShipping(Cart $cart, Currency $currency, int $subtotalAfterDiscount): ?array
    {
        $thresholdUsd = $cart->market->free_shipping_threshold_cents;

        if ($thresholdUsd === null) {
            return null;
        }

        $threshold = $this->convert($thresholdUsd, $currency);

        return ['threshold' => $threshold, 'remaining' => max(0, $threshold - $subtotalAfterDiscount)];
    }

    private function convert(int $usdCents, Currency $currency): int
    {
        return $this->converter->fromUsdCents($usdCents, $currency);
    }
}
