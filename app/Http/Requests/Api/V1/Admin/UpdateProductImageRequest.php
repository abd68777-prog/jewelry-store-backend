<?php

namespace App\Http\Requests\Api\V1\Admin;

use App\Enums\OptionType;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Alt text in both languages, the linked metal, and the primary flag of an image (FR-CAT-10..11).
 */
class UpdateProductImageRequest extends FormRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'alt_ar' => ['sometimes', 'nullable', 'string', 'max:255'],
            'alt_en' => ['sometimes', 'nullable', 'string', 'max:255'],
            'metal_id' => ['sometimes', 'nullable', 'integer', Rule::exists('option_values', 'id')->where('type', OptionType::Metal->value)],
            'is_primary' => ['sometimes', 'accepted'],
        ];
    }
}
