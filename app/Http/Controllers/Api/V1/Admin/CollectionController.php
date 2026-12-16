<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Admin\SaveCollectionRequest;
use App\Http\Requests\Api\V1\Admin\SyncCollectionProductsRequest;
use App\Http\Resources\Admin\CollectionResource;
use App\Models\Collection;
use App\Services\Catalog\SlugGenerator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;

/**
 * Hand-curated collections and the order of their products (FR-CAT-02).
 */
class CollectionController extends Controller
{
    public function __construct(private readonly SlugGenerator $slugGenerator) {}

    public function index(): AnonymousResourceCollection
    {
        $collections = Collection::query()
            ->withCount('products')
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();

        return CollectionResource::collection($collections);
    }

    public function show(Collection $collection): CollectionResource
    {
        return new CollectionResource($collection->load('products:id')->loadCount('products'));
    }

    public function store(SaveCollectionRequest $request): JsonResponse
    {
        $collection = new Collection($request->validated());
        $this->fillSlugs($collection);
        $collection->save();

        return (new CollectionResource($collection))->response()->setStatusCode(Response::HTTP_CREATED);
    }

    public function update(SaveCollectionRequest $request, Collection $collection): CollectionResource
    {
        $collection->fill($request->validated());
        $this->fillSlugs($collection);
        $collection->save();

        return new CollectionResource($collection);
    }

    /**
     * Replace the collection's products; the array order becomes the display order.
     */
    public function syncProducts(SyncCollectionProductsRequest $request, Collection $collection): CollectionResource
    {
        $collection->products()->sync(
            collect($request->validated('product_ids'))
                ->values()
                ->mapWithKeys(fn (int $productId, int $position) => [$productId => ['sort_order' => $position]]),
        );

        return new CollectionResource($collection->load('products:id')->loadCount('products'));
    }

    public function destroy(Collection $collection): Response
    {
        $collection->delete();

        return response()->noContent();
    }

    private function fillSlugs(Collection $collection): void
    {
        foreach (['ar', 'en'] as $locale) {
            $column = "slug_{$locale}";

            if (blank($collection->{$column})) {
                $collection->{$column} = $this->slugGenerator->unique(Collection::class, $column, $collection->{"name_{$locale}"}, $collection->id);
            } elseif ($collection->isDirty($column)) {
                $collection->{$column} = SlugGenerator::slugify($collection->{$column});
            }
        }
    }
}
