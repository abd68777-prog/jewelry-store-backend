<?php

namespace App\Http\Requests\Api\V1\Admin;

use App\Enums\OptionType;
use App\Models\Product;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Multi-upload of product images: JPG/PNG/WebP up to 10 MB, at most 10 per product (FR-CAT-10, FR-CAT-12..14).
 */
class StoreProductImagesRequest extends FormRequest
{
    public const MAX_IMAGES_PER_PRODUCT = 10;

    public const MAX_FILE_KILOBYTES = 10240;

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'images' => ['required', 'array', 'min:1', 'max:'.self::MAX_IMAGES_PER_PRODUCT],
            'images.*' => ['required', 'file', 'mimes:jpg,jpeg,png,webp', 'mimetypes:image/jpeg,image/png,image/webp', 'max:'.self::MAX_FILE_KILOBYTES],
            'metal_id' => ['sometimes', 'nullable', 'integer', Rule::exists('option_values', 'id')->where('type', OptionType::Metal->value)],
        ];
    }

    /**
     * @return array<int, callable>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                /** @var Product $product */
                $product = $this->route('product');
                $total = $product->images()->count() + count((array) $this->file('images', []));

                if ($total > self::MAX_IMAGES_PER_PRODUCT) {
                    $validator->errors()->add('images', __('A product can have at most :max images.', ['max' => self::MAX_IMAGES_PER_PRODUCT]));
                }
            },
        ];
    }
}
