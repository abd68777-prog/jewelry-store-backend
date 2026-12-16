<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Http\Resources\CategoryResource;
use App\Http\Resources\ProductDetailResource;
use App\Http\Resources\TraderProductDetailResource;
use App\Models\Category;
use App\Models\Collection;
use App\Services\Catalog\StorefrontCatalog;
use App\Services\MarketContext;
use App\Services\StorefrontViewer;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Validation\Rule;

/**
 * Storefront product listing (category, collection and search results pages) and the product page
 * (FR-SF-06..18).
 */
class ProductController extends Controller
{
    public const PER_PAGE = 24;

    public const SIMILAR_LIMIT = 8;

    public function __construct(private readonly StorefrontCatalog $catalog) {}

    /**
     * Filters, sort and page are plain query parameters so the URL can be shared (FR-SF-09..10).
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $filters = $request->validate([
            'q' => ['sometimes', 'nullable', 'string', 'min:2', 'max:100'],
            'category' => ['sometimes', 'string', 'max:180'],
            'collection' => ['sometimes', 'string', 'max:180'],
            'metal' => ['sometimes', 'string', 'max:200'],
            'size' => ['sometimes', 'string', 'max:200'],
            'price_min' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:100000000'],
            'price_max' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:100000000'],
            'in_stock' => ['sometimes', 'boolean'],
            'sort' => ['sometimes', Rule::in(StorefrontCatalog::SORTS)],
        ]);

        $category = isset($filters['category']) ? $this->activeBySlug(Category::query(), $filters['category']) : null;
        $collection = isset($filters['collection']) ? $this->activeBySlug(Collection::query(), $filters['collection']) : null;

        $products = $this->catalog->filtered($filters, $category, $collection)
            ->paginate(self::PER_PAGE)
            ->withQueryString();

        $meta = [];

        if ($products->total() === 0 && filled($filters['q'] ?? null)) {
            $meta['suggested_categories'] = CategoryResource::collection(
                Category::query()->active()->whereNull('parent_id')->ordered()->get(),
            );
        }

        return $this->catalog->cards($products)->additional(['meta' => $meta]);
    }

    public function show(string $slug, MarketContext $marketContext, StorefrontViewer $viewer): JsonResource
    {
        $market = $marketContext->market();
        $product = $this->catalog->findBySlug($slug)
            ?? throw new ApiException('not_found', __('errors.not_found'), 404);

        if (! $product->markets()->whereKey($market->id)->exists()) {
            throw new ApiException('product_unavailable_in_market', __('This product is not available in your market.'), 404, [
                'markets' => $product->markets()->pluck('code'),
            ]);
        }

        $product->load([
            'category.parent',
            'images',
            'specs',
            'variants' => fn ($variants) => $variants->where('is_active', true)->with(['metal', 'size', 'stockLevels' => fn ($levels) => $levels->whereBelongsTo($market)]),
        ]);

        $product->setRelation('similarProducts', $this->catalog->whereInStock($this->catalog->products())
            ->where('category_id', $product->category_id)
            ->whereKeyNot($product->id)
            ->orderByDesc('published_at')
            ->limit(self::SIMILAR_LIMIT)
            ->get());

        return $viewer->seesWholesalePrices()
            ? new TraderProductDetailResource($product)
            : new ProductDetailResource($product);
    }

    /**
     * @template TModel of Category|Collection
     *
     * @param  Builder<TModel>  $query
     * @return TModel
     */
    private function activeBySlug(Builder $query, string $slug): Category|Collection
    {
        return $query
            ->where('is_active', true)
            ->where(fn (Builder $query) => $query->where('slug_ar', $slug)->orWhere('slug_en', $slug))
            ->first()
            ?? throw new ApiException('not_found', __('errors.not_found'), 404);
    }
}
