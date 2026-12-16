<?php

namespace App\Services\Catalog;

use App\Enums\ProductStatus;
use App\Http\Resources\ProductCardResource;
use App\Http\Resources\TraderProductCardResource;
use App\Models\Category;
use App\Models\Collection;
use App\Models\Product;
use App\Services\ArabicNormalizer;
use App\Services\MarketContext;
use App\Services\StorefrontViewer;
use Illuminate\Contracts\Pagination\Paginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;

/**
 * Product queries for the storefront: only published products visible in the visitor's market (FR-MKT-05),
 * with in-stock state from that market's stock (FR-SF-06), and the filters and sorts of FR-SF-08..11.
 */
class StorefrontCatalog
{
    public const SORTS = ['newest', 'price_asc', 'price_desc', 'best_selling'];

    public function __construct(
        private readonly MarketContext $marketContext,
        private readonly StorefrontPricing $pricing,
        private readonly StorefrontViewer $viewer,
    ) {}

    /**
     * @return Builder<Product>
     */
    public function products(): Builder
    {
        $market = $this->marketContext->market();

        return Product::query()
            ->availableIn($market)
            ->with('primaryImage')
            ->withExists(['stockLevels as in_stock' => fn (Builder $levels) => $levels
                ->where('stock_levels.market_id', $market->id)
                ->where('product_variants.is_active', true)
                ->whereColumn('stock_levels.quantity', '>', 'stock_levels.reserved')]);
    }

    /**
     * Products with at least one active variant available in the visitor's market.
     *
     * @param  Builder<Product>  $query
     * @return Builder<Product>
     */
    public function whereInStock(Builder $query): Builder
    {
        return $query->whereHas('stockLevels', fn (Builder $levels) => $levels
            ->where('stock_levels.market_id', $this->marketContext->market()->id)
            ->where('product_variants.is_active', true)
            ->whereColumn('stock_levels.quantity', '>', 'stock_levels.reserved'));
    }

    /**
     * @param  array<string, mixed>  $filters  validated listing filters
     * @return Builder<Product>
     */
    public function filtered(array $filters, ?Category $category = null, ?Collection $collection = null): Builder
    {
        $query = $this->products();

        if ($category !== null) {
            $query->where(fn (Builder $query) => $query
                ->where('category_id', $category->id)
                ->orWhereIn('category_id', Category::query()->select('id')->where('parent_id', $category->id)));
        }

        if ($collection !== null) {
            $query->whereHas('collections', fn (Builder $collections) => $collections->whereKey($collection->id));
        }

        if (filled($filters['q'] ?? null)) {
            $query->where('search_text', 'like', '%'.ArabicNormalizer::normalize($filters['q']).'%');
        }

        foreach (['metal' => 'metal', 'size' => 'size'] as $filter => $relation) {
            $codes = array_filter(explode(',', strtolower((string) ($filters[$filter] ?? ''))));

            if ($codes !== []) {
                $query->whereHas('variants', fn (Builder $variants) => $variants
                    ->where('is_active', true)
                    ->whereHas($relation, fn (Builder $values) => $values->whereIn('code', $codes)));
            }
        }

        if (filled($filters['price_min'] ?? null) && ($minCents = $this->pricing->toUsdCents((string) $filters['price_min'])) !== null) {
            $query->where('price_cents', '>=', $minCents);
        }

        if (filled($filters['price_max'] ?? null) && ($maxCents = $this->pricing->toUsdCents((string) $filters['price_max'], roundUp: true)) !== null) {
            $query->where('price_cents', '<=', $maxCents);
        }

        if (($filters['in_stock'] ?? false) == true) {
            $this->whereInStock($query);
        }

        $this->sort($query, $filters['sort'] ?? null, $collection);

        return $query;
    }

    /**
     * Cards for listings: approved traders get the wholesale variant (#24).
     *
     * @param  iterable<Product>|Paginator<int, Product>  $products
     */
    public function cards(iterable $products): AnonymousResourceCollection
    {
        return $this->viewer->seesWholesalePrices()
            ? TraderProductCardResource::collection($products)
            : ProductCardResource::collection($products);
    }

    /**
     * Without an explicit sort a collection keeps the admin's order (FR-CAT-02); otherwise newest first.
     * "Best selling" ranks by units sold once orders exist; until then it falls back to featured, then newest.
     *
     * @param  Builder<Product>  $query
     */
    private function sort(Builder $query, ?string $sort, ?Collection $collection): void
    {
        match ($sort) {
            'price_asc' => $query->orderBy('price_cents')->orderByDesc('id'),
            'price_desc' => $query->orderByDesc('price_cents')->orderByDesc('id'),
            'best_selling' => $query->orderByDesc('is_featured')->orderByDesc('published_at')->orderByDesc('id'),
            'newest' => $query->orderByDesc('published_at')->orderByDesc('id'),
            default => $collection !== null
                ? $query->orderBy(DB::table('collection_product')->select('sort_order')->whereColumn('product_id', 'products.id')->where('collection_id', $collection->id))->orderByDesc('id')
                : $query->orderByDesc('published_at')->orderByDesc('id'),
        };
    }

    /**
     * Published product by its Arabic or English slug, regardless of market visibility.
     */
    public function findBySlug(string $slug): ?Product
    {
        return Product::query()
            ->where('status', ProductStatus::Published)
            ->where(fn (Builder $query) => $query->where('slug_ar', $slug)->orWhere('slug_en', $slug))
            ->first();
    }
}
