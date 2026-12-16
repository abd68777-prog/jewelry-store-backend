<?php

namespace App\Http\Requests\Api\V1\Admin;

use App\Enums\OptionType;
use App\Enums\ProductStatus;
use App\Models\Product;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Create or update a product (FR-CAT-03..04, FR-CAT-13..17). Prices are USD cents. On create, metal_ids x size_ids
 * generate the variants (FR-CAT-05..07); afterwards use the variants endpoints.
 */
class SaveProductRequest extends FormRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $product = $this->route('product');
        $presence = $product === null ? 'required' : 'sometimes';

        return [
            'category_id' => [$presence, 'integer', Rule::exists('categories', 'id')],
            'sku' => [$presence, 'string', 'max:40', 'regex:/^[A-Z0-9][A-Z0-9_-]*$/', Rule::unique('products', 'sku')->ignore($product)],
            'name_ar' => [$presence, 'string', 'max:200'],
            'name_en' => [$presence, 'string', 'max:200'],
            'slug_ar' => ['sometimes', 'nullable', 'string', 'max:180', Rule::unique('products', 'slug_ar')->ignore($product)],
            'slug_en' => ['sometimes', 'nullable', 'string', 'max:180', Rule::unique('products', 'slug_en')->ignore($product)],
            'description_ar' => ['sometimes', 'nullable', 'string', 'max:20000'],
            'description_en' => ['sometimes', 'nullable', 'string', 'max:20000'],
            'price_cents' => [$presence, 'integer', 'min:1', 'max:100000000'],
            'compare_at_price_cents' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:100000000'],
            'wholesale_price_cents' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:100000000'],
            'wholesale_min_quantity' => ['sometimes', 'nullable', 'integer', 'min:2', 'max:10000'],
            'status' => ['sometimes', Rule::enum(ProductStatus::class)],
            'is_featured' => ['sometimes', 'boolean'],
            'low_stock_threshold' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:10000'],
            'seo_title_ar' => ['sometimes', 'nullable', 'string', 'max:255'],
            'seo_title_en' => ['sometimes', 'nullable', 'string', 'max:255'],
            'seo_description_ar' => ['sometimes', 'nullable', 'string', 'max:500'],
            'seo_description_en' => ['sometimes', 'nullable', 'string', 'max:500'],
            'specs' => ['sometimes', 'array', 'max:30'],
            'specs.*.name_ar' => ['required', 'string', 'max:100'],
            'specs.*.name_en' => ['required', 'string', 'max:100'],
            'specs.*.value_ar' => ['required', 'string', 'max:255'],
            'specs.*.value_en' => ['required', 'string', 'max:255'],
            'collection_ids' => ['sometimes', 'array'],
            'collection_ids.*' => ['integer', 'distinct', Rule::exists('collections', 'id')],
            'markets' => ['sometimes', 'array'],
            'markets.*' => ['string', 'distinct', Rule::exists('markets', 'code')],
            'metal_ids' => [$product === null ? 'sometimes' : 'prohibited', 'array', 'max:20'],
            'metal_ids.*' => ['integer', 'distinct', Rule::exists('option_values', 'id')->where('type', OptionType::Metal->value)],
            'size_ids' => [$product === null ? 'sometimes' : 'prohibited', 'array', 'max:40'],
            'size_ids.*' => ['integer', 'distinct', Rule::exists('option_values', 'id')->where('type', OptionType::Size->value)],
        ];
    }

    /**
     * Price consistency is checked against the values the product will have after the update.
     *
     * @return array<int, callable>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if ($validator->errors()->isNotEmpty()) {
                    return;
                }

                /** @var Product|null $product */
                $product = $this->route('product');
                $price = $this->input('price_cents', $product?->price_cents);
                $compareAt = $this->exists('compare_at_price_cents') ? $this->input('compare_at_price_cents') : $product?->compare_at_price_cents;
                $wholesale = $this->exists('wholesale_price_cents') ? $this->input('wholesale_price_cents') : $product?->wholesale_price_cents;

                if ($compareAt !== null && $compareAt <= $price) {
                    $validator->errors()->add('compare_at_price_cents', __('The price before discount must be greater than the price.'));
                }

                if ($wholesale !== null && $wholesale >= $price) {
                    $validator->errors()->add('wholesale_price_cents', __('The wholesale price must be lower than the retail price.'));
                }
            },
        ];
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('sku'))) {
            $this->merge(['sku' => strtoupper(trim($this->input('sku')))]);
        }

        if (is_array($this->input('markets'))) {
            $this->merge(['markets' => array_map(fn ($code) => is_string($code) ? strtoupper($code) : $code, $this->input('markets'))]);
        }
    }
}
