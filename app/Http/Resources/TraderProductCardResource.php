<?php

namespace App\Http\Resources;

use App\Models\Product;
use App\Services\Catalog\StorefrontPricing;
use App\Services\StoreSettings;
use Illuminate\Http\Request;

/**
 * Product card for an approved trader in a wholesale-enabled market: adds the wholesale price and minimum
 * quantity (#24).
 *
 * @mixin Product
 */
class TraderProductCardResource extends ProductCardResource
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
}
