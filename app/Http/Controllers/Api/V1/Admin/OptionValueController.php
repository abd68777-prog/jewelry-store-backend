<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Enums\OptionType;
use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Admin\SaveOptionValueRequest;
use App\Http\Resources\Admin\OptionValueResource;
use App\Models\OptionValue;
use App\Models\ProductVariant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;

/**
 * Metal/colour and size values that product variants combine (FR-CAT-05, FR-SET-04).
 */
class OptionValueController extends Controller
{
    public function index(Request $request): AnonymousResourceCollection
    {
        $request->validate(['type' => ['sometimes', Rule::enum(OptionType::class)]]);

        $values = OptionValue::query()
            ->when($request->query('type'), fn ($query, string $type) => $query->where('type', $type))
            ->orderBy('type')
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();

        return OptionValueResource::collection($values);
    }

    public function store(SaveOptionValueRequest $request): JsonResponse
    {
        $optionValue = OptionValue::create($request->validated());

        return (new OptionValueResource($optionValue))->response()->setStatusCode(Response::HTTP_CREATED);
    }

    public function update(SaveOptionValueRequest $request, OptionValue $optionValue): OptionValueResource
    {
        $optionValue->update($request->validated());

        return new OptionValueResource($optionValue);
    }

    /**
     * Values used by any variant cannot be deleted (their SKUs and orders refer to them); deactivate them instead.
     */
    public function destroy(OptionValue $optionValue): Response
    {
        $inUse = ProductVariant::withTrashed()
            ->where(fn ($query) => $query->where('metal_id', $optionValue->id)->orWhere('size_id', $optionValue->id))
            ->exists();

        if ($inUse) {
            throw new ApiException('option_value_in_use', __('This value is used by product variants. Deactivate it instead.'), 409);
        }

        $optionValue->delete();

        return response()->noContent();
    }
}
