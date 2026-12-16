<?php

namespace App\Http\Resources\Admin;

use App\Models\Product;
use App\Models\ProductSpec;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Dashboard view of a product, including wholesale data.
 *
 * @mixin Product
 */
class ProductResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'sku' => $this->sku,
            'category' => $this->whenLoaded('category', fn () => [
                'id' => $this->category->id,
                'name_ar' => $this->category->name_ar,
                'name_en' => $this->category->name_en,
            ]),
            'name_ar' => $this->name_ar,
            'name_en' => $this->name_en,
            'slug_ar' => $this->slug_ar,
            'slug_en' => $this->slug_en,
            'description_ar' => $this->description_ar,
            'description_en' => $this->description_en,
            'price_cents' => $this->price_cents,
            'compare_at_price_cents' => $this->compare_at_price_cents,
            'discount_percent' => $this->discountPercent(),
            'wholesale_price_cents' => $this->wholesale_price_cents,
            'wholesale_min_quantity' => $this->wholesale_min_quantity,
            'status' => $this->status,
            'is_featured' => $this->is_featured,
            'is_new' => $this->isNew(),
            'low_stock_threshold' => $this->low_stock_threshold,
            'published_at' => $this->published_at,
            'seo_title_ar' => $this->seo_title_ar,
            'seo_title_en' => $this->seo_title_en,
            'seo_description_ar' => $this->seo_description_ar,
            'seo_description_en' => $this->seo_description_en,
            'markets' => $this->whenLoaded('markets', fn () => $this->markets->pluck('code')->values()),
            'collection_ids' => $this->whenLoaded('collections', fn () => $this->collections->modelKeys()),
            'specs' => $this->whenLoaded('specs', fn () => $this->specs->map(fn (ProductSpec $spec) => $spec->only(['name_ar', 'name_en', 'value_ar', 'value_en']))->values()),
            'primary_image' => new ProductImageResource($this->whenLoaded('primaryImage')),
            'images' => ProductImageResource::collection($this->whenLoaded('images')),
            'variants' => ProductVariantResource::collection($this->whenLoaded('variants')),
            'variants_count' => $this->whenCounted('variants'),
            'stock_quantity' => $this->when($this->resource->hasAttribute('stock_levels_sum_quantity'), fn (): int => (int) $this->stock_levels_sum_quantity),
            'stock_reserved' => $this->when($this->resource->hasAttribute('stock_levels_sum_reserved'), fn (): int => (int) $this->stock_levels_sum_reserved),
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
