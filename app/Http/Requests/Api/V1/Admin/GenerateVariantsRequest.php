<?php

namespace App\Http\Requests\Api\V1\Admin;

use App\Enums\OptionType;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Metal and size values whose missing combinations should be generated (FR-CAT-05..07).
 */
class GenerateVariantsRequest extends FormRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'metal_ids' => ['present', 'array', 'max:20'],
            'metal_ids.*' => ['integer', 'distinct', Rule::exists('option_values', 'id')->where('type', OptionType::Metal->value)],
            'size_ids' => ['present', 'array', 'max:40'],
            'size_ids.*' => ['integer', 'distinct', Rule::exists('option_values', 'id')->where('type', OptionType::Size->value)],
        ];
    }
}
