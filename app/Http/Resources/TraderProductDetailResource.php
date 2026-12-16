<?php

namespace App\Http\Resources;

use App\Models\Product;
use App\Models\ProductVariant;
use App\Services\Catalog\StorefrontPricing;
use App\Services\StoreSettings;
use Illuminate\Http\Request;

/**
 * Product page for an approved trader: adds the wholesale price, the minimum quantity, and per-variant wholesale
 * prices where a variant overrides the product's (#24).
 *
 * @mixin Product
 */
class TraderProductDetailResource extends ProductDetailResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return parent::toArray($request) + [
            'wholesale' => $this->wholesale_price_cents === null ? null : [
                'price' => app(StorefrontPricing::class)->money($this->wholesale_price_cents),
                'min_quantity' => $this->wholesale_min_quantity ?? (int) app(StoreSettings::class)->get('wholesale.default_min_quantity'),
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function variantData(ProductVariant $variant): array
    {
        $wholesaleCents = $variant->wholesale_price_cents ?? $this->wholesale_price_cents;

        return parent::variantData($variant) + [
            'wholesale_price' => app(StorefrontPricing::class)->money($wholesaleCents),
        ];
    }
}
