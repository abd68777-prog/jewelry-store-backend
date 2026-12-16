<?php

namespace App\Http\Resources;

use App\Models\Product;
use App\Services\Catalog\StorefrontPricing;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A product card for listings, search and home sections (FR-SF-06). Never exposes wholesale prices; approved
 * traders get TraderProductCardResource instead (#24).
 *
 * @mixin Product
 */
class ProductCardResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $pricing = app(StorefrontPricing::class);
        $image = $this->primaryImage;

        return [
            'id' => $this->id,
            'sku' => $this->sku,
            'name_ar' => $this->name_ar,
            'name_en' => $this->name_en,
            'slug_ar' => $this->slug_ar,
            'slug_en' => $this->slug_en,
            'price' => $pricing->money($this->price_cents),
            'compare_at_price' => $pricing->money($this->compare_at_price_cents),
            'badges' => [
                'featured' => $this->is_featured,
                'new' => $this->isNew(),
                'discount_percent' => $this->discountPercent(),
            ],
            'image' => $image === null ? null : [
                'urls' => $image->urls(),
                'alt_ar' => $image->alt_ar,
                'alt_en' => $image->alt_en,
            ],
            'sold_out' => $this->when(isset($this->in_stock), fn () => ! $this->in_stock),
        ];
    }
}
