<?php

namespace App\Http\Requests\Api\V1\Admin;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Shipping fee (USD cents), activation and delivery estimate of a GCC country or Syrian governorate (FR-SHP-01..03).
 */
class UpdateRegionRequest extends FormRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'shipping_fee_cents' => ['sometimes', 'required', 'integer', 'min:0', 'max:10000000'],
            'is_active' => ['sometimes', 'required', 'boolean'],
            'delivery_estimate_ar' => ['sometimes', 'nullable', 'string', 'max:100'],
            'delivery_estimate_en' => ['sometimes', 'nullable', 'string', 'max:100'],
            'sort_order' => ['sometimes', 'required', 'integer', 'min:0', 'max:1000'],
        ];
    }
}
