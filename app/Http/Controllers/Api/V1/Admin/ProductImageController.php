<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Admin\ReorderProductImagesRequest;
use App\Http\Requests\Api\V1\Admin\StoreProductImagesRequest;
use App\Http\Requests\Api\V1\Admin\UpdateProductImageRequest;
use App\Http\Resources\Admin\ProductImageResource;
use App\Models\Product;
use App\Models\ProductImage;
use App\Services\Catalog\ProductImageProcessor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Product images: multi-upload converted to WebP, drag-and-drop order, primary image, alt text and metal link
 * (FR-CAT-10..14).
 */
class ProductImageController extends Controller
{
    public function __construct(private readonly ProductImageProcessor $processor) {}

    public function store(StoreProductImagesRequest $request, Product $product): JsonResponse
    {
        $stored = [];

        try {
            foreach ($request->file('images') as $file) {
                $stored[] = $this->processor->store($file, $product);
            }
        } catch (Throwable $exception) {
            foreach ($stored as $paths) {
                $this->processor->delete(new ProductImage($paths));
            }

            throw $exception;
        }

        DB::transaction(function () use ($product, $stored, $request): void {
            $nextSortOrder = (int) $product->images()->max('sort_order') + 1;
            $hasPrimary = $product->images()->where('is_primary', true)->exists();

            foreach ($stored as $index => $paths) {
                $product->images()->create([
                    ...$paths,
                    'metal_id' => $request->validated('metal_id'),
                    'sort_order' => $nextSortOrder + $index,
                    'is_primary' => ! $hasPrimary && $index === 0,
                ]);
            }
        });

        return ProductImageResource::collection($product->images()->get())->response()->setStatusCode(Response::HTTP_CREATED);
    }

    public function update(UpdateProductImageRequest $request, Product $product, ProductImage $image): ProductImageResource
    {
        DB::transaction(function () use ($request, $product, $image): void {
            if ($request->boolean('is_primary')) {
                $product->images()->whereKeyNot($image->id)->update(['is_primary' => false]);
            }

            $image->update($request->safe()->except('is_primary') + ($request->boolean('is_primary') ? ['is_primary' => true] : []));
        });

        return new ProductImageResource($image);
    }

    public function reorder(ReorderProductImagesRequest $request, Product $product): AnonymousResourceCollection
    {
        DB::transaction(function () use ($request, $product): void {
            foreach ($request->validated('image_ids') as $position => $imageId) {
                $product->images()->whereKey($imageId)->update(['sort_order' => $position]);
            }
        });

        return ProductImageResource::collection($product->images()->get());
    }

    /**
     * Deleting the primary image promotes the next image in order.
     */
    public function destroy(Product $product, ProductImage $image): Response
    {
        DB::transaction(function () use ($product, $image): void {
            $image->delete();

            if ($image->is_primary) {
                $product->images()->first()?->update(['is_primary' => true]);
            }
        });

        $this->processor->delete($image);

        return response()->noContent();
    }
}
