<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Admin\GenerateVariantsRequest;
use App\Http\Requests\Api\V1\Admin\UpdateVariantRequest;
use App\Http\Resources\Admin\ProductVariantResource;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Services\Catalog\VariantGenerator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

/**
 * Product variants: generate the missing metal x size combinations, edit, and remove the unneeded ones (FR-CAT-05..08).
 */
class ProductVariantController extends Controller
{
    public function generate(GenerateVariantsRequest $request, Product $product, VariantGenerator $generator): JsonResponse
    {
        $created = DB::transaction(fn () => $generator->generate(
            $product,
            $request->validated('metal_ids'),
            $request->validated('size_ids'),
        ));

        $variants = $product->variants()->with(['metal', 'size', 'stockLevels.market'])->get();

        return ProductVariantResource::collection($variants)
            ->additional(['meta' => ['created' => $created->count()]])
            ->response()
            ->setStatusCode($created->isEmpty() ? Response::HTTP_OK : Response::HTTP_CREATED);
    }

    public function update(UpdateVariantRequest $request, Product $product, ProductVariant $variant): ProductVariantResource
    {
        $variant->update($request->validated());

        return new ProductVariantResource($variant->load(['metal', 'size', 'stockLevels.market']));
    }

    /**
     * Soft delete, so past orders keep their variant; generating the combination again restores it.
     */
    public function destroy(Product $product, ProductVariant $variant): Response
    {
        $variant->delete();
        $product->refreshSearchText();

        return response()->noContent();
    }
}
