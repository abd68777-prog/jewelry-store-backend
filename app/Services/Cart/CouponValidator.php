<?php

namespace App\Services\Cart;

use App\Exceptions\ApiException;
use App\Models\Cart;
use App\Models\Coupon;
use App\Models\CouponRedemption;
use App\Models\User;

/**
 * Checks that a coupon can be used by a cart, with a reason for each refusal (BR-12..14, FR-DSC-01..05).
 * Minimum subtotal and eligible items are checked by CartPricer, which knows the cart's prices.
 */
class CouponValidator
{
    public function find(string $code): Coupon
    {
        return Coupon::query()->where('code', Coupon::normalizeCode($code))->first()
            ?? throw $this->refuse('coupon_not_found', __('This discount code does not exist.'));
    }

    public function assertUsable(Coupon $coupon, Cart $cart, ?User $user): void
    {
        if (! $coupon->is_active) {
            throw $this->refuse('coupon_inactive', __('This discount code is not active.'));
        }

        if ($coupon->starts_at !== null && $coupon->starts_at->isFuture()) {
            throw $this->refuse('coupon_not_started', __('This discount code is not valid yet.'));
        }

        if ($coupon->ends_at !== null && $coupon->ends_at->isPast()) {
            throw $this->refuse('coupon_expired', __('This discount code has expired.'));
        }

        if ($coupon->usage_limit !== null && $coupon->used_count >= $coupon->usage_limit) {
            throw $this->refuse('coupon_exhausted', __('This discount code has reached its usage limit.'));
        }

        if ($coupon->market_id !== null && $coupon->market_id !== $cart->market_id) {
            throw $this->refuse('coupon_wrong_market', __('This discount code is not valid in your market.'));
        }

        if ($coupon->per_customer_limit !== null) {
            if ($user === null) {
                throw $this->refuse('coupon_requires_account', __('Sign in to use this discount code.'));
            }

            $used = CouponRedemption::query()->counted()->whereBelongsTo($coupon)->whereBelongsTo($user)->count();

            if ($used >= $coupon->per_customer_limit) {
                throw $this->refuse('coupon_customer_limit', __('You have already used this discount code the maximum number of times.'));
            }
        }
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    public function refuse(string $code, string $message, array $extra = []): ApiException
    {
        return new ApiException($code, $message, 422, $extra);
    }
}
