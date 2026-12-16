<?php

namespace App\Http\Resources;

use App\Models\Cart;
use App\Models\CartItem;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The cart with its priced lines and summary (FR-CART-05..06). Amounts are integers in the currency's minor
 * units; "currency" says which. The guest token is returned so the storefront can keep it for 30 days.
 *
 * @mixin Cart
 */
class CartResource extends JsonResource
{
    /**
     * @param  array<string, mixed>  $pricing  CartPricer::price() result
     * @param  array<int, int>  $availability  available stock per variant id
     */
    public function __construct(?Cart $cart, private readonly array $pricing = [], private readonly array $availability = [])
    {
        parent::__construct($cart);
    }

    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        if ($this->resource === null) {
            return ['token' => null, 'items' => [], 'item_count' => 0, 'coupon' => null, 'summary' => null];
        }

        $lines = collect($this->pricing['lines'] ?? [])->keyBy('item_id');

        return [
            'token' => $this->user_id === null ? $this->token : null,
            'market' => $this->market->code,
            'currency' => $this->pricing['currency'] ?? null,
            'items' => $this->items->map(function (CartItem $item) use ($lines): array {
                $variant = $item->variant;
                $product = $variant->product;
                $line = $lines[$item->id] ?? [];

                return [
                    'id' => $item->id,
                    'variant_id' => $variant->id,
                    'sku' => $variant->sku,
                    'product' => [
                        'id' => $product->id,
                        'name_ar' => $product->name_ar,
                        'name_en' => $product->name_en,
                        'slug_ar' => $product->slug_ar,
                        'slug_en' => $product->slug_en,
                        'image' => $product->primaryImage?->urls(),
                    ],
                    'metal' => $variant->metal?->only(['id', 'code', 'name_ar', 'name_en', 'color_hex']),
                    'size' => $variant->size?->only(['id', 'code', 'name_ar', 'name_en']),
                    'quantity' => $item->quantity,
                    'available' => $this->availability[$variant->id] ?? 0,
                    'price_type' => $line['price_type'] ?? 'retail',
                    'unit_price' => $line['unit_price'] ?? null,
                    'line_total' => $line['line_total'] ?? null,
                    'wholesale_hint' => $line['wholesale_hint'] ?? null,
                ];
            })->values(),
            'item_count' => $this->items->sum('quantity'),
            'coupon' => $this->pricing['coupon'] ?? null,
            'summary' => [
                'subtotal' => $this->pricing['subtotal'] ?? 0,
                'discount' => $this->pricing['discount'] ?? 0,
                'shipping' => $this->pricing['shipping'] ?? null,
                'total' => $this->pricing['total'] ?? 0,
                'free_shipping' => $this->pricing['free_shipping'] ?? null,
            ],
        ];
    }
}
