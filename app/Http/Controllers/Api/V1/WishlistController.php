<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\User;
use App\Models\WishlistItem;
use App\Services\Cart\CartService;
use App\Services\Catalog\StorefrontCatalog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;

/**
 * The customer's wishlist, and moving a piece from it to the cart (FR-CART-07). Guests must sign in (401).
 */
class WishlistController extends Controller
{
    public function __construct(private readonly StorefrontCatalog $catalog) {}

    /**
     * Wishlisted products visible in the visitor's market, newest first, as product cards.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        /** @var User $user */
        $user = $request->user();
        $productIds = WishlistItem::query()->whereBelongsTo($user)->latest('id')->pluck('product_id');

        $products = $this->catalog->products()
            ->whereKey($productIds)
            ->get()
            ->sortBy(fn (Product $product) => $productIds->search($product->id))
            ->values();

        return $this->catalog->cards($products);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'product_id' => ['required', 'integer', Rule::exists('products', 'id')->whereNull('deleted_at')],
            'variant_id' => ['sometimes', 'nullable', 'integer', Rule::exists('product_variants', 'id')->where('product_id', $request->integer('product_id'))->whereNull('deleted_at')],
        ]);

        $item = WishlistItem::query()->updateOrCreate(
            ['user_id' => $request->user()->id, 'product_id' => $validated['product_id']],
            ['product_variant_id' => $validated['variant_id'] ?? null],
        );

        return response()->json(['data' => $item->only(['product_id', 'product_variant_id'])], $item->wasRecentlyCreated ? 201 : 200);
    }

    public function destroy(Request $request, int $product): Response
    {
        WishlistItem::query()->where('user_id', $request->user()->id)->where('product_id', $product)->delete();

        return response()->noContent();
    }

    /**
     * Add the saved (or chosen) variant to the cart and remove the product from the wishlist.
     */
    public function moveToCart(Request $request, int $product, CartService $carts, CartController $cartController): JsonResponse
    {
        $validated = $request->validate([
            'variant_id' => ['sometimes', 'nullable', 'integer'],
            'quantity' => ['sometimes', 'integer', 'min:1', 'max:'.CartService::MAX_LINE_QUANTITY],
        ]);

        $item = WishlistItem::query()->where('user_id', $request->user()->id)->where('product_id', $product)->firstOrFail();
        $variantId = $validated['variant_id'] ?? $item->product_variant_id
            ?? throw new ApiException('variant_required', __('Choose the metal and size first.'), 422);

        $cart = $carts->current($request, $request->user(), create: true);
        $carts->add($cart, (int) $variantId, (int) ($validated['quantity'] ?? 1));
        $item->delete();

        return $cartController->show($request);
    }
}
