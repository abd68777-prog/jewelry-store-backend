<?php

namespace App\Services\Catalog;

use App\Enums\MarketCode;
use App\Enums\ProductStatus;
use App\Exceptions\ApiException;
use App\Models\Market;
use App\Models\Product;
use App\Models\ProductImage;
use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Creates, updates, duplicates and bulk-edits products (FR-CAT-03..19).
 */
class ProductManager
{
    /**
     * Keys of the validated payload that are not product columns.
     */
    private const RELATION_KEYS = ['specs', 'collection_ids', 'markets', 'metal_ids', 'size_ids', 'status'];

    public function __construct(
        private readonly SlugGenerator $slugGenerator,
        private readonly VariantGenerator $variantGenerator,
        private readonly AuditLogger $auditLogger,
    ) {}

    /**
     * @param  array<string, mixed>  $data  validated SaveProductRequest payload
     */
    public function create(array $data, User $actor): Product
    {
        return DB::transaction(function () use ($data, $actor): Product {
            $product = new Product(Arr::except($data, self::RELATION_KEYS));
            $this->fillSlugs($product);
            $product->save();

            $this->syncRelations($product, $data);
            $this->variantGenerator->generate($product, $data['metal_ids'] ?? [], $data['size_ids'] ?? []);
            $this->applyStatus($product, ProductStatus::tryFrom($data['status'] ?? '') ?? ProductStatus::Draft);

            $this->auditLogger->record($actor, 'product.created', $product, ['new' => ['sku' => $product->sku, 'price_cents' => $product->price_cents]]);

            return $product;
        });
    }

    /**
     * @param  array<string, mixed>  $data  validated SaveProductRequest payload
     */
    public function update(Product $product, array $data, User $actor): Product
    {
        return DB::transaction(function () use ($product, $data, $actor): Product {
            $product->fill(Arr::except($data, self::RELATION_KEYS));
            $this->fillSlugs($product);
            $this->auditLogger->recordChanges($actor, 'product.updated', $product);
            $product->save();

            $this->syncRelations($product, $data);

            if (isset($data['status'])) {
                $this->applyStatus($product, ProductStatus::from($data['status']), $actor);
            }

            return $product;
        });
    }

    /**
     * A draft copy with new SKUs and slugs, the same variants, specs, collections, visibility and images (add-on).
     */
    public function duplicate(Product $source, User $actor): Product
    {
        $source->loadMissing(['variants.metal', 'variants.size', 'specs', 'collections', 'markets', 'images']);

        return DB::transaction(function () use ($source, $actor): Product {
            $copy = $source->replicate(['status', 'published_at', 'search_text', 'slug_ar', 'slug_en', 'sku', 'is_featured']);
            $copy->sku = $this->uniqueProductSku($source->sku.'-COPY');
            $copy->name_ar = $source->name_ar.' (نسخة)';
            $copy->name_en = $source->name_en.' (copy)';
            $copy->status = ProductStatus::Draft;
            $copy->is_featured = false;
            $this->fillSlugs($copy);
            $copy->save();

            $copy->specs()->createMany($source->specs->map->only(['name_ar', 'name_en', 'value_ar', 'value_en', 'sort_order'])->all());
            $copy->collections()->sync($source->collections->mapWithKeys(fn ($collection) => [$collection->id => ['sort_order' => $collection->pivot->sort_order]]));
            $copy->markets()->sync($source->markets->modelKeys());

            foreach ($source->variants as $variant) {
                $newVariant = $copy->variants()->create([
                    'metal_id' => $variant->metal_id,
                    'size_id' => $variant->size_id,
                    'sku' => $this->variantGenerator->uniqueSku($copy->sku, $variant->metal, $variant->size),
                    'wholesale_price_cents' => $variant->wholesale_price_cents,
                    'is_active' => $variant->is_active,
                    'sort_order' => $variant->sort_order,
                ]);
                $this->variantGenerator->ensureStockLevels($newVariant);
            }

            foreach ($source->images as $image) {
                $copy->images()->create([
                    ...$image->only(['metal_id', 'alt_ar', 'alt_en', 'sort_order', 'is_primary']),
                    ...$this->copyImageFiles($image, $copy),
                ]);
            }

            $this->auditLogger->record($actor, 'product.duplicated', $copy, ['new' => ['source_id' => $source->id]]);

            return $copy;
        });
    }

    /**
     * Bulk publish / unpublish / archive, or show / hide in a market (add-on).
     *
     * @param  list<int>  $productIds
     * @return int the number of products changed
     */
    public function bulk(array $productIds, string $action, ?MarketCode $marketCode, User $actor): int
    {
        return DB::transaction(function () use ($productIds, $action, $marketCode, $actor): int {
            $products = Product::query()->whereKey($productIds)->lockForUpdate()->get();

            match ($action) {
                'publish' => $products->each(fn (Product $product) => $this->applyStatus($product, ProductStatus::Published, $actor)),
                'unpublish' => $products->each(fn (Product $product) => $this->applyStatus($product, ProductStatus::Draft, $actor)),
                'archive' => $products->each(fn (Product $product) => $this->applyStatus($product, ProductStatus::Archived, $actor)),
                'show', 'hide' => $this->setMarketVisibility($products->modelKeys(), Market::where('code', $marketCode)->firstOrFail(), $action === 'show'),
            };

            $this->auditLogger->record($actor, 'product.bulk_'.$action, null, ['new' => ['product_ids' => $products->modelKeys(), 'market' => $marketCode?->value]]);

            return $products->count();
        });
    }

    /**
     * Publishing requires at least one active variant and a market to be shown in.
     */
    public function applyStatus(Product $product, ProductStatus $status, ?User $actor = null): void
    {
        if ($status === ProductStatus::Published && $product->status !== ProductStatus::Published) {
            $publishable = $product->variants()->where('is_active', true)->exists() && $product->markets()->exists();

            if (! $publishable) {
                throw new ApiException(
                    'product_not_publishable',
                    __('Product :sku needs at least one active variant and one market before it can be published.', ['sku' => $product->sku]),
                    422,
                );
            }
        }

        $product->status = $status;

        if ($actor !== null) {
            $this->auditLogger->recordChanges($actor, 'product.status_changed', $product);
        }

        $product->save();
    }

    /**
     * @param  list<int>  $productIds
     */
    private function setMarketVisibility(array $productIds, Market $market, bool $visible): void
    {
        if ($visible) {
            $market->products()->syncWithoutDetaching($productIds);
        } else {
            $market->products()->detach($productIds);
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function syncRelations(Product $product, array $data): void
    {
        if (array_key_exists('specs', $data)) {
            $product->specs()->delete();
            $product->specs()->createMany(collect($data['specs'])->values()->map(fn (array $spec, int $position) => [...$spec, 'sort_order' => $position])->all());
        }

        if (array_key_exists('collection_ids', $data)) {
            $product->collections()->sync($data['collection_ids']);
        }

        if (array_key_exists('markets', $data)) {
            $product->markets()->sync(Market::query()->whereIn('code', $data['markets'])->pluck('id'));
        }
    }

    private function fillSlugs(Product $product): void
    {
        foreach (['ar', 'en'] as $locale) {
            $column = "slug_{$locale}";

            if (blank($product->{$column})) {
                $product->{$column} = $this->slugGenerator->unique(Product::class, $column, $product->{"name_{$locale}"}, $product->id);
            } elseif ($product->isDirty($column)) {
                $product->{$column} = SlugGenerator::slugify($product->{$column});
            }
        }
    }

    private function uniqueProductSku(string $base): string
    {
        $base = Str::upper($base);
        $sku = $base;
        $suffix = 2;

        while (Product::withTrashed()->where('sku', $sku)->exists()) {
            $sku = $base.'-'.$suffix++;
        }

        return $sku;
    }

    /**
     * @return array{path_thumb: string, path_gallery: string, path_zoom: string}
     */
    private function copyImageFiles(ProductImage $image, Product $target): array
    {
        $disk = Storage::disk(ProductImage::DISK);
        $name = (string) Str::uuid();
        $paths = [];

        foreach (['thumb', 'gallery', 'zoom'] as $size) {
            $paths["path_{$size}"] = "products/{$target->id}/{$name}-{$size}.webp";

            if ($disk->exists($image->{"path_{$size}"})) {
                $disk->copy($image->{"path_{$size}"}, $paths["path_{$size}"]);
            }
        }

        return $paths;
    }
}
