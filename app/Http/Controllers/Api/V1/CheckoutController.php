<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\PaymentMethod;
use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\PlaceOrderRequest;
use App\Http\Requests\Api\V1\QuoteRequest;
use App\Http\Resources\CartResource;
use App\Http\Resources\OrderResource;
use App\Models\Address;
use App\Models\Order;
use App\Models\Region;
use App\Models\User;
use App\Services\Cart\CartPricer;
use App\Services\Cart\CartService;
use App\Services\Orders\CheckoutService;
use App\Services\Payments\ShamCashReceipts;
use App\Services\Payments\StripeCheckout;
use App\Services\StorefrontViewer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

/**
 * Checkout: pricing for a destination, then placing the order.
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

    /**
     * Place the order (UC-03, UC-04). Repeating the request with the same Idempotency-Key returns the same order.
     * Stock, prices, the coupon and the address are checked again; the order is refused when the total is not the
     * one the customer saw (FR-CHK-07).
     */
    public function store(PlaceOrderRequest $request, CartService $carts, CartPricer $pricer, CheckoutService $checkout, StripeCheckout $stripeCheckout, ShamCashReceipts $receipts): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $key = $request->idempotencyKey();
        $existing = $checkout->existing($user, $key);

        if ($existing !== null) {
            $stripeCheckout->open($existing);

            return $this->respond($existing);
        }

        if ($user->email_verified_at === null) {
            throw new ApiException('email_not_verified', __('Verify your email before placing an order.'), 403);
        }

        $cart = $carts->current($request, $user);
        $changes = array_values(array_filter($carts->notices(), fn (array $notice): bool => in_array($notice['type'], ['removed', 'reduced'], true)));

        if ($changes !== []) {
            throw new ApiException('cart_changed', __('Some items are no longer available in the requested quantity.'), 409, ['notices' => $changes]);
        }

        if ($cart === null || $cart->items->isEmpty()) {
            throw new ApiException('cart_empty', __('Your cart is empty.'), 422);
        }

        if ($cart->market->payment_method === PaymentMethod::ShamCash && ! $receipts->isConfigured()) {
            throw new ApiException('payment_unavailable', __('Payment is temporarily unavailable. Please try again shortly.'), 503);
        }

        $address = $this->orderAddress($request, $user);
        $pricing = $pricer->price($cart, $this->assertServed($address->region, $cart->market_id));

        if ($pricing['coupon_error'] !== null) {
            throw new ApiException($pricing['coupon_error']['code'], $pricing['coupon_error']['message'], 422);
        }

        if ($pricing['total'] !== $request->integer('expected_total')) {
            throw new ApiException('total_changed', __('The total has changed. Review the new amount before ordering.'), 409, ['total' => $pricing['total']]);
        }

        $stripeCheckout->cancelUnpaid($user, $cart->market_id);

        $order = DB::transaction(function () use ($request, $checkout, $user, $cart, $address, $pricing, $key): Order {
            $order = $checkout->place($user, $cart, $address, $pricing, $key);

            if (! $address->exists && $request->boolean('save_address') && $order->wasRecentlyCreated) {
                $address->is_default = ! $user->addresses()->where('market_id', $address->market_id)->exists();
                $address->save();
            }

            return $order;
        });

        $isNew = $order->wasRecentlyCreated;
        $stripeCheckout->open($order);

        return $this->respond($order, $isNew);
    }

    private function respond(Order $order, bool $isNew = false): JsonResponse
    {
        return (new OrderResource($order->load(OrderResource::RELATIONS)))
            ->response()
            ->setStatusCode($isNew ? Response::HTTP_CREATED : Response::HTTP_OK);
    }

    private function orderAddress(PlaceOrderRequest $request, User $user): Address
    {
        if ($request->filled('address_id')) {
            return $this->savedAddress((int) $request->validated('address_id'), $user->id);
        }

        $attributes = $request->newAddressAttributes();
        $address = (new Address($attributes))->forceFill(['user_id' => $user->id, 'market_id' => $attributes['market_id']]);

        return $address->setRelation('region', $request->newAddressRegion()->loadMissing('currency'));
    }

    private function destination(QuoteRequest $request, int $marketId, ?int $userId): Region
    {
        $region = $request->filled('address_id')
            ? $this->savedAddress((int) $request->validated('address_id'), $userId)->region
            : Region::query()->with('currency')->where('code', strtoupper((string) $request->validated('region')))->first();

        return $this->assertServed($region, $marketId);
    }

    private function savedAddress(int $addressId, ?int $userId): Address
    {
        $address = $userId === null
            ? null
            : Address::query()->whereKey($addressId)->where('user_id', $userId)->with('region.currency')->first();

        return $address ?? throw new ApiException('not_found', __('errors.not_found'), 404);
    }

    private function assertServed(?Region $region, int $marketId): Region
    {
        if ($region === null || ! $region->is_active || $region->market_id !== $marketId) {
            throw new ApiException('region_not_served', __('We do not deliver to this destination from the selected market.'), 422);
        }

        return $region;
    }
}
