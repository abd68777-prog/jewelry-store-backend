<?php

namespace App\Http\Resources;

use App\Models\OptionValue;
use App\Models\Product;
use App\Models\ProductImage;
use App\Models\ProductSpec;
use App\Models\ProductVariant;
use App\Services\Catalog\StorefrontPricing;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Collection;

/**
 * The product page (FR-SF-17..18): gallery, specs, metal/size options with availability in the visitor's
 * market, per-variant stock for the quantity limit (BR-08), breadcrumbs and similar products.
 *
 * @mixin Product
 */
class ProductDetailResource extends JsonResource
{
    /**
     * "Last piece" / "N left" is shown when available stock is below this (FR-SF add-on).
     */
    public const SCARCITY_THRESHOLD = 3;

    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $pricing = app(StorefrontPricing::class);
        $variants = $this->variants;

        return [
            'id' => $this->id,
            'sku' => $this->sku,
            'name_ar' => $this->name_ar,
            'name_en' => $this->name_en,
            'slug_ar' => $this->slug_ar,
            'slug_en' => $this->slug_en,
            'description_ar' => $this->description_ar,
            'description_en' => $this->description_en,
            'seo_title_ar' => $this->seo_title_ar,
            'seo_title_en' => $this->seo_title_en,
            'seo_description_ar' => $this->seo_description_ar,
            'seo_description_en' => $this->seo_description_en,
            'price' => $pricing->money($this->price_cents),
            'compare_at_price' => $pricing->money($this->compare_at_price_cents),
            'badges' => [
                'featured' => $this->is_featured,
                'new' => $this->isNew(),
                'discount_percent' => $this->discountPercent(),
            ],
            'breadcrumbs' => $this->breadcrumbs(),
            'images' => $this->images->map(fn (ProductImage $image) => [
                'id' => $image->id,
                'metal_id' => $image->metal_id,
                'is_primary' => $image->is_primary,
                'urls' => $image->urls(),
                'alt_ar' => $image->alt_ar,
                'alt_en' => $image->alt_en,
            ])->values(),
            'specs' => $this->specs->map(fn (ProductSpec $spec) => $spec->only(['name_ar', 'name_en', 'value_ar', 'value_en']))->values(),
            'options' => [
                'metals' => $this->optionSummary($variants, 'metal'),
                'sizes' => $this->optionSummary($variants, 'size'),
            ],
            'variants' => $variants->map(fn (ProductVariant $variant) => $this->variantData($variant))->values(),
            'sold_out' => $variants->every(fn (ProductVariant $variant) => $this->available($variant) === 0),
            'similar' => ProductCardResource::collection($this->whenLoaded('similarProducts', fn () => $this->similarProducts)),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function variantData(ProductVariant $variant): array
    {
        $available = $this->available($variant);

        return [
            'id' => $variant->id,
            'sku' => $variant->sku,
            'metal_id' => $variant->metal_id,
            'size_id' => $variant->size_id,
            'available' => $available,
            'low_stock' => $available > 0 && $available < self::SCARCITY_THRESHOLD,
        ];
    }

    protected function available(ProductVariant $variant): int
    {
        return $variant->stockLevels->first()?->available() ?? 0;
    }

    /**
     * Distinct option values used by the product's variants; a value is unavailable when none of its variants
     * has stock in the visitor's market (shown disabled, FR-SF-18).
     *
     * @param  Collection<int, ProductVariant>  $variants
     * @return list<array<string, mixed>>
     */
    private function optionSummary(Collection $variants, string $relation): array
    {
        return $variants
            ->filter(fn (ProductVariant $variant) => $variant->{$relation} !== null)
            ->groupBy(fn (ProductVariant $variant) => $variant->{$relation}->id)
            ->map(function (Collection $group) use ($relation) {
                /** @var OptionValue $value */
                $value = $group->first()->{$relation};

                return [
                    'id' => $value->id,
                    'code' => $value->code,
                    'name_ar' => $value->name_ar,
                    'name_en' => $value->name_en,
                    'color_hex' => $value->color_hex,
                    'available' => $group->contains(fn (ProductVariant $variant) => $this->available($variant) > 0),
                    'sort_order' => $value->sort_order,
                ];
            })
            ->sortBy([['sort_order', 'asc'], ['id', 'asc']])
            ->map(fn (array $value) => collect($value)->except('sort_order')->all())
            ->values()
            ->all();
    }

    /**
     * @return list<array{name_ar: string, name_en: string, slug_ar: string, slug_en: string}>
     */
    private function breadcrumbs(): array
    {
        $category = $this->category;
        $trail = array_filter([$category->parent, $category]);

        return array_values(array_map(fn ($node) => $node->only(['name_ar', 'name_en', 'slug_ar', 'slug_en']), $trail));
    }
}
