<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\QuoteRequest;
use App\Http\Resources\CartResource;
use App\Models\Address;
use App\Models\Region;
use App\Services\Cart\CartPricer;
use App\Services\Cart\CartService;
use App\Services\StorefrontViewer;
use Illuminate\Http\JsonResponse;

/**
 * Checkout steps before payment.
 */
class CheckoutController extends Controller
{
    /**
     * Price the cart for a delivery destination: shipping fee, free shipping, discount and total, in the
     * destination's currency (BR-05, BR-11, BR-15, FR-CUR-06). The destination must be in the cart's market.
     */
    public function quote(QuoteRequest $request, CartService $carts, CartPricer $pricer, StorefrontViewer $viewer): JsonResponse
    {
        $user = $viewer->user();
        $cart = $carts->current($request, $user);

        if ($cart === null || $cart->items->isEmpty()) {
            throw new ApiException('cart_empty', __('Your cart is empty.'), 422);
        }

        $region = $this->destination($request, $cart->market_id, $user?->id);
        $pricing = $pricer->price($cart, $region);

        return (new CartResource($cart, $pricing, $carts->availability()))
            ->additional(['meta' => [
                'region' => $region->code,
                'notices' => $carts->notices(),
                'coupon_error' => $pricing['coupon_error'],
            ]])
            ->response();
    }

    private function destination(QuoteRequest $request, int $marketId, ?int $userId): Region
    {
        if ($request->filled('address_id')) {
            $address = $userId === null
                ? null
                : Address::query()->whereKey($request->validated('address_id'))->where('user_id', $userId)->with('region.currency')->first();

            if ($address === null) {
                throw new ApiException('not_found', __('errors.not_found'), 404);
            }

            $region = $address->region;
        } else {
            $region = Region::query()->with('currency')->where('code', strtoupper((string) $request->validated('region')))->first();
        }

        if ($region === null || ! $region->is_active || $region->market_id !== $marketId) {
            throw new ApiException('region_not_served', __('We do not deliver to this destination from the selected market.'), 422);
        }

        return $region;
    }
}
