<?php

namespace App\Http\Requests\Api\V1;

use App\Services\Cart\CartService;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Add a variant to the cart (FR-CART-01).
 */
class AddCartItemRequest extends FormRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'variant_id' => ['required', 'integer'],
            'quantity' => ['sometimes', 'integer', 'min:1', 'max:'.CartService::MAX_LINE_QUANTITY],
        ];
    }
}
