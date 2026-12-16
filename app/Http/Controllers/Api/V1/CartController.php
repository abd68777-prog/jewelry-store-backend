<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\AddCartItemRequest;
use App\Http\Requests\Api\V1\ApplyCouponRequest;
use App\Http\Requests\Api\V1\UpdateCartItemRequest;
use App\Http\Resources\CartResource;
use App\Models\Cart;
use App\Services\Cart\CartPricer;
use App\Services\Cart\CartService;
use App\Services\Cart\CouponValidator;
use App\Services\StorefrontViewer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The visitor's cart, for guests (X-Cart-Token) and customers (FR-CART-01..07). Every response is the full,
 * re-priced cart, with notices about lines removed or reduced to match the market's stock.
 */
class CartController extends Controller
{
    public function __construct(
        private readonly CartService $carts,
        private readonly CartPricer $pricer,
        private readonly StorefrontViewer $viewer,
    ) {}

    public function show(Request $request): JsonResponse
    {
        return $this->respond($this->carts->current($request, $this->viewer->user()));
    }

    public function addItem(AddCartItemRequest $request): JsonResponse
    {
        $cart = $this->carts->current($request, $this->viewer->user(), create: true);
        $this->carts->add($cart, (int) $request->validated('variant_id'), (int) $request->validated('quantity', 1));

        return $this->respond($this->refreshed($cart));
    }

    public function updateItem(UpdateCartItemRequest $request, int $item): JsonResponse
    {
        $cart = $this->requireCart($request);
        $this->carts->update($cart, $cart->items()->findOrFail($item), (int) $request->validated('quantity'));

        return $this->respond($this->refreshed($cart));
    }

    public function removeItem(Request $request, int $item): JsonResponse
    {
        $cart = $this->requireCart($request);
        $this->carts->remove($cart, $cart->items()->findOrFail($item));

        return $this->respond($this->refreshed($cart));
    }

    /**
     * One code per order; a new code replaces the previous one (BR-12). Refusals explain the reason (BR-14).
     */
    public function applyCoupon(ApplyCouponRequest $request, CouponValidator $validator): JsonResponse
    {
        $cart = $this->requireCart($request);
        $coupon = $validator->find($request->validated('code'));

        $cart->setRelation('coupon', $coupon);
        $this->pricer->price($cart, strictCoupon: true);
        $cart->coupon()->associate($coupon)->save();

        return $this->respond($cart);
    }

    public function removeCoupon(Request $request): JsonResponse
    {
        $cart = $this->requireCart($request);
        $cart->coupon()->dissociate()->save();

        return $this->respond($cart);
    }

    private function requireCart(Request $request): Cart
    {
        return $this->carts->current($request, $this->viewer->user())
            ?? abort(404);
    }

    private function refreshed(Cart $cart): Cart
    {
        $this->carts->reconcile($cart);

        return $cart;
    }

    private function respond(?Cart $cart): JsonResponse
    {
        $pricing = $cart === null ? [] : $this->pricer->price($cart);

        return (new CartResource($cart, $pricing, $this->carts->availability()))
            ->additional(['meta' => [
                'notices' => $this->carts->notices(),
                'coupon_error' => $pricing['coupon_error'] ?? null,
            ]])
            ->response()
            ->setStatusCode(200);
    }
}
