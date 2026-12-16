<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Http\Resources\CategoryResource;
use App\Http\Resources\CollectionResource;
use App\Models\Category;
use App\Models\Collection;
use App\Services\Catalog\StorefrontCatalog;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * Storefront home sections, category tree and collections (FR-SF-02, FR-SF-05, FR-SF-11).
 */
class CatalogController extends Controller
{
    public const HOME_SECTION_LIMIT = 8;

    public function __construct(private readonly StorefrontCatalog $catalog) {}

    /**
     * Categories, home collections, featured and newest products of the visitor's market. Banners come with the
     * CMS.
     */
    public function home(): JsonResponse
    {
        return response()->json(['data' => [
            'categories' => CategoryResource::collection($this->categoryTree()),
            'collections' => CollectionResource::collection(Collection::query()->active()->where('show_on_home', true)->orderBy('sort_order')->orderBy('id')->get()),
            'featured' => $this->catalog->cards($this->catalog->products()->where('is_featured', true)->orderByDesc('published_at')->orderByDesc('id')->limit(self::HOME_SECTION_LIMIT)->get()),
            'newest' => $this->catalog->cards($this->catalog->products()->orderByDesc('published_at')->orderByDesc('id')->limit(self::HOME_SECTION_LIMIT)->get()),
        ]]);
    }

    public function categories(): AnonymousResourceCollection
    {
        return CategoryResource::collection($this->categoryTree());
    }

    /**
     * A category page header with its breadcrumbs parent and subcategories (FR-SF-11).
     */
    public function category(string $slug): CategoryResource
    {
        $category = $this->findActive(Category::query(), $slug);

        return new CategoryResource($category->load(['parent', 'children' => fn ($query) => $query->active()->ordered()]));
    }

    public function collections(): AnonymousResourceCollection
    {
        return CollectionResource::collection(Collection::query()->active()->orderBy('sort_order')->orderBy('id')->get());
    }

    public function collection(string $slug): CollectionResource
    {
        return new CollectionResource($this->findActive(Collection::query(), $slug));
    }

    /**
     * @return \Illuminate\Database\Eloquent\Collection<int, Category>
     */
    private function categoryTree(): \Illuminate\Database\Eloquent\Collection
    {
        return Category::query()
            ->active()
            ->whereNull('parent_id')
            ->with(['children' => fn ($query) => $query->active()->ordered()])
            ->ordered()
            ->get();
    }

    /**
     * @template TModel of Category|Collection
     *
     * @param  Builder<TModel>  $query
     * @return TModel
     */
    private function findActive(Builder $query, string $slug): Category|Collection
    {
        return $query
            ->where('is_active', true)
            ->where(fn (Builder $query) => $query->where('slug_ar', $slug)->orWhere('slug_en', $slug))
            ->first()
            ?? throw new ApiException('not_found', __('errors.not_found'), 404);
    }
}
