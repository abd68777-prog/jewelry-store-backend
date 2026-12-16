<?php

namespace App\Services\Cart;

use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\ProductStatus;
use App\Enums\StockState;
use App\Exceptions\ApiException;
use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Market;
use App\Models\OrderItem;
use App\Models\ProductVariant;
use App\Models\StockLevel;
use App\Models\User;
use App\Services\MarketContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Finds, merges and edits the visitor's cart (FR-CART-01..04, FR-MKT-04, BR-07..09):
 *
 * - a guest holds the cart by the X-Cart-Token header; a customer's cart is attached to the account;
 * - on sign-in the guest cart is merged into the account cart (same variant quantities are added);
 * - the cart follows the visitor's market; on a switch, and whenever the cart is read, lines are matched
 *   against that market's stock: unavailable lines are removed and quantities above the available stock
 *   are reduced, each with a notice for the customer.
 */
class CartService
{
    public const MAX_LINE_QUANTITY = 999;

    /**
     * @var list<array<string, mixed>>
     */
    private array $notices = [];

    /**
     * Available stock per variant id in the cart's market, from the last reconcile.
     *
     * @var array<int, int>
     */
    private array $availability = [];

    public function __construct(private readonly MarketContext $marketContext) {}

    /**
     * The visitor's cart in the current market, merged and reconciled. Null for a guest without a cart unless
     * $create is true.
     */
    public function current(Request $request, ?User $user, bool $create = false): ?Cart
    {
        $market = $this->marketContext->market();
        $token = $request->header('X-Cart-Token');
        $guestCart = is_string($token) && Str::isUuid($token)
            ? Cart::query()->where('token', $token)->whereNull('user_id')->first()
            : null;

        $cart = DB::transaction(function () use ($user, $guestCart, $market, $create): ?Cart {
            if ($user === null) {
                return $guestCart ?? ($create ? Cart::create(['market_id' => $market->id]) : null);
            }

            $cart = Cart::query()->where('user_id', $user->id)->lockForUpdate()->first();

            if ($guestCart !== null && $cart === null) {
                $guestCart->user()->associate($user)->save();

                return $guestCart;
            }

            if ($guestCart !== null) {
                $this->merge($guestCart, $cart);
            }

            return $cart ?? ($create ? Cart::create(['user_id' => $user->id, 'market_id' => $market->id]) : null);
        });

        if ($cart === null) {
            return null;
        }

        if ($cart->market_id !== $market->id) {
            $cart->market()->associate($market)->save();
            $this->notices[] = ['type' => 'market_changed', 'market' => $market->code];
        }

        $cart->setRelation('market', $market);
        $this->reconcile($cart);

        return $cart;
    }

    /**
     * Add a variant (merged with an existing line). The resulting quantity may not exceed the available stock
     * of the cart's market (BR-07, TS-04).
     */
    public function add(Cart $cart, int $variantId, int $quantity): CartItem
    {
        $variant = $this->purchasableVariant($variantId, $cart->market);
        $item = $cart->items()->firstOrNew(['product_variant_id' => $variant->id], ['quantity' => 0]);

        $this->assertQuantity($variant, $cart, $item->quantity + $quantity, $item->quantity);
        $item->quantity += $quantity;
        $item->save();
        $cart->touch();

        return $item;
    }

    public function update(Cart $cart, CartItem $item, int $quantity): CartItem
    {
        $variant = $this->purchasableVariant($item->product_variant_id, $cart->market);
        $this->assertQuantity($variant, $cart, $quantity, 0);

        $item->update(['quantity' => $quantity]);
        $cart->touch();

        return $item;
    }

    public function remove(Cart $cart, CartItem $item): void
    {
        $item->delete();
        $cart->touch();
    }

    /**
     * Notices produced while resolving and reconciling the cart in this request.
     *
     * @return list<array<string, mixed>>
     */
    public function notices(): array
    {
        return $this->notices;
    }

    /**
     * @return array<int, int>
     */
    public function availability(): array
    {
        return $this->availability;
    }

    /**
     * Match every line with the market's stock (BR-09, FR-MKT-04) and load what pricing and display need.
     */
    public function reconcile(Cart $cart): void
    {
        $market = $cart->market;
        $cart->load([
            'user',
            'coupon',
            'items.variant' => fn ($query) => $query->withTrashed()->with([
                'product' => fn ($query) => $query->withTrashed()->with(['primaryImage', 'markets:id']),
                'metal',
                'size',
            ]),
        ]);

        $available = StockLevel::query()
            ->where('market_id', $market->id)
            ->whereIn('product_variant_id', $cart->items->pluck('product_variant_id'))
            ->get()
            ->mapWithKeys(fn (StockLevel $level) => [$level->product_variant_id => $level->available()]);
        $held = $this->heldByCustomer($cart);

        foreach ($cart->items as $item) {
            $variant = $item->variant;
            $stock = (int) ($available[$variant->id] ?? 0) + ($held[$variant->id] ?? 0);

            if (! $this->isPurchasable($variant, $market) || $stock === 0) {
                $item->delete();
                $this->notices[] = [
                    'type' => 'removed',
                    'reason' => $this->isPurchasable($variant, $market) ? 'out_of_stock' : 'unavailable',
                    'variant_id' => $variant->id,
                    'sku' => $variant->sku,
                ];

                continue;
            }

            if ($item->quantity > $stock) {
                $this->notices[] = ['type' => 'reduced', 'variant_id' => $variant->id, 'sku' => $variant->sku, 'from' => $item->quantity, 'to' => $stock];
                $item->update(['quantity' => $stock]);
            }

            $this->availability[$variant->id] = $stock;
        }

        $cart->setRelation('items', $cart->items->filter(fn (CartItem $item) => $item->exists)->values());
    }

    /**
     * Move the guest cart's lines into the account cart, then delete the guest cart (sign-in on a new device).
     */
    private function merge(Cart $guestCart, Cart $cart): void
    {
        foreach ($guestCart->items()->get() as $guestItem) {
            $item = $cart->items()->firstOrNew(['product_variant_id' => $guestItem->product_variant_id], ['quantity' => 0]);
            $item->quantity = min(self::MAX_LINE_QUANTITY, $item->quantity + $guestItem->quantity);
            $item->save();
        }

        if ($cart->coupon_id === null && $guestCart->coupon_id !== null) {
            $cart->coupon()->associate($guestCart->coupon_id)->save();
        }

        $guestCart->delete();
        $this->notices[] = ['type' => 'merged'];
    }

    private function purchasableVariant(int $variantId, Market $market): ProductVariant
    {
        $variant = ProductVariant::query()->with(['product.markets:id'])->find($variantId);

        if ($variant === null || ! $this->isPurchasable($variant, $market)) {
            throw new ApiException('variant_unavailable', __('This item is not available in your market.'), 422);
        }

        return $variant;
    }

    private function isPurchasable(ProductVariant $variant, Market $market): bool
    {
        $product = $variant->product;

        return ! $variant->trashed()
            && $variant->is_active
            && $product !== null
            && ! $product->trashed()
            && $product->status === ProductStatus::Published
            && $product->markets->contains('id', $market->id);
    }

    /**
     * Pieces held by the customer's own unpaid Stripe order. They count as available to that customer, because
     * the cart stays during payment and a new order replaces the unpaid one.
     *
     * @return array<int, int>
     */
    private function heldByCustomer(Cart $cart): array
    {
        if ($cart->user_id === null) {
            return [];
        }

        return OrderItem::query()
            ->whereHas('order', fn ($query) => $query
                ->where('user_id', $cart->user_id)
                ->where('market_id', $cart->market_id)
                ->where('payment_method', PaymentMethod::Stripe)
                ->where('status', OrderStatus::PendingPayment)
                ->where('stock_state', StockState::Reserved))
            ->get()
            ->groupBy('product_variant_id')
            ->map(fn ($items): int => (int) $items->sum('quantity'))
            ->all();
    }

    private function assertQuantity(ProductVariant $variant, Cart $cart, int $quantity, int $alreadyInCart): void
    {
        $level = StockLevel::query()->where('product_variant_id', $variant->id)->where('market_id', $cart->market_id)->first();
        $available = ($level?->available() ?? 0) + ($this->heldByCustomer($cart)[$variant->id] ?? 0);

        if ($available === 0) {
            throw new ApiException('out_of_stock', __('This item is out of stock.'), 422, ['available' => 0]);
        }

        if ($quantity > $available || $quantity > self::MAX_LINE_QUANTITY) {
            throw new ApiException('quantity_unavailable', __('Only :available pieces are available.', ['available' => $available]), 422, [
                'available' => $available,
                'in_cart' => $alreadyInCart,
            ]);
        }
    }
}
