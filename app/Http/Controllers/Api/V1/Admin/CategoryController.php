<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Admin\SaveCategoryRequest;
use App\Http\Resources\Admin\CategoryResource;
use App\Models\Category;
use App\Services\Catalog\SlugGenerator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;

/**
 * The two-level category tree (FR-CAT-01).
 */
class CategoryController extends Controller
{
    public function __construct(private readonly SlugGenerator $slugGenerator) {}

    /**
     * Top-level categories with their subcategories nested.
     */
    public function index(): AnonymousResourceCollection
    {
        $categories = Category::query()
            ->whereNull('parent_id')
            ->with(['children' => fn ($query) => $query->ordered()->withCount('products')])
            ->withCount('products')
            ->ordered()
            ->get();

        return CategoryResource::collection($categories);
    }

    public function store(SaveCategoryRequest $request): JsonResponse
    {
        $category = new Category($request->validated());
        $this->fillSlugs($category);
        $category->save();

        return (new CategoryResource($category))->response()->setStatusCode(Response::HTTP_CREATED);
    }

    public function update(SaveCategoryRequest $request, Category $category): CategoryResource
    {
        $category->fill($request->validated());
        $this->fillSlugs($category);
        $category->save();

        return new CategoryResource($category->load(['children' => fn ($query) => $query->ordered()]));
    }

    /**
     * Only empty leaf categories can be deleted; otherwise deactivate them instead.
     */
    public function destroy(Category $category): Response
    {
        if ($category->children()->exists() || $category->products()->withTrashed()->exists()) {
            throw new ApiException('category_in_use', __('This category still has subcategories or products. Move them or deactivate the category instead.'), 409);
        }

        $category->delete();

        return response()->noContent();
    }

    private function fillSlugs(Category $category): void
    {
        foreach (['ar', 'en'] as $locale) {
            $column = "slug_{$locale}";

            if (blank($category->{$column})) {
                $category->{$column} = $this->slugGenerator->unique(Category::class, $column, $category->{"name_{$locale}"}, $category->id);
            } elseif ($category->isDirty($column)) {
                $category->{$column} = SlugGenerator::slugify($category->{$column});
            }
        }
    }
}
