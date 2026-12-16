<?php

namespace App\Services\Catalog;

use App\Enums\OptionType;
use App\Models\Market;
use App\Models\OptionValue;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\StockLevel;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Generates every metal x size combination of a product (FR-CAT-05..08). A product without sizes gets
 * metal-only variants (FR-CAT-07). Existing combinations are kept; deleted ones are restored.
 */
class VariantGenerator
{
    /**
     * @param  list<int>  $metalIds
     * @param  list<int>  $sizeIds
     * @return Collection<int, ProductVariant> the variants that were created or restored
     */
    public function generate(Product $product, array $metalIds, array $sizeIds): Collection
    {
        $metals = $this->optionValues(OptionType::Metal, $metalIds);
        $sizes = $this->optionValues(OptionType::Size, $sizeIds);

        $metalChoices = $metals->isEmpty() ? collect([null]) : $metals;
        $sizeChoices = $sizes->isEmpty() ? collect([null]) : $sizes;

        $existing = $product->variants()->withTrashed()->get()
            ->keyBy(fn (ProductVariant $variant) => $variant->metal_id.':'.$variant->size_id);

        $nextSortOrder = (int) $product->variants()->withTrashed()->max('sort_order') + 1;
        $touched = collect();

        foreach ($metalChoices as $metal) {
            foreach ($sizeChoices as $size) {
                $key = $metal?->id.':'.$size?->id;
                $variant = $existing->get($key);

                if ($variant !== null && ! $variant->trashed()) {
                    continue;
                }

                if ($variant !== null) {
                    $variant->restore();
                } else {
                    $variant = $product->variants()->create([
                        'metal_id' => $metal?->id,
                        'size_id' => $size?->id,
                        'sku' => $this->uniqueSku($product->sku, $metal, $size),
                        'sort_order' => $nextSortOrder++,
                    ]);
                }

                $this->ensureStockLevels($variant);
                $touched->push($variant);
            }
        }

        return $touched;
    }

    /**
     * Stock rows (quantity 0) in every market, so the inventory table has one row per variant (FR-INV-01..02).
     */
    public function ensureStockLevels(ProductVariant $variant): void
    {
        foreach (Market::query()->pluck('id') as $marketId) {
            StockLevel::firstOrCreate(['product_variant_id' => $variant->id, 'market_id' => $marketId]);
        }
    }

    /**
     * PRODUCTSKU-METAL-SIZE, upper-cased, suffixed -2, -3... if another variant already uses it (FR-CAT-08).
     */
    public function uniqueSku(string $productSku, ?OptionValue $metal, ?OptionValue $size): string
    {
        $base = Str::upper(implode('-', array_filter([$productSku, $metal?->code, $size?->code])));
        $sku = $base;
        $suffix = 2;

        while (ProductVariant::withTrashed()->where('sku', $sku)->exists()) {
            $sku = $base.'-'.$suffix++;
        }

        return $sku;
    }

    /**
     * @param  list<int>  $ids
     * @return Collection<int, OptionValue>
     */
    private function optionValues(OptionType $type, array $ids): Collection
    {
        if ($ids === []) {
            return collect();
        }

        return OptionValue::query()
            ->where('type', $type)
            ->whereKey($ids)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();
    }
}
