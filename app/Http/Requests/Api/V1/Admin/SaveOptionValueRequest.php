<?php

namespace App\Http\Requests\Api\V1\Admin;

use App\Enums\OptionType;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * A metal/colour or size value (FR-CAT-05, FR-SET-04).
 */
class SaveOptionValueRequest extends FormRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $optionValue = $this->route('optionValue');
        $type = $optionValue?->type->value ?? $this->input('type');

        return [
            'type' => [$optionValue === null ? 'required' : 'prohibited', Rule::enum(OptionType::class)],
            'code' => [
                $optionValue === null ? 'required' : 'sometimes',
                'string',
                'max:32',
                'regex:/^[a-z0-9][a-z0-9-]*$/',
                Rule::unique('option_values', 'code')->where('type', $type)->ignore($optionValue),
            ],
            'name_ar' => [$optionValue === null ? 'required' : 'sometimes', 'string', 'max:100'],
            'name_en' => [$optionValue === null ? 'required' : 'sometimes', 'string', 'max:100'],
            'color_hex' => ['sometimes', 'nullable', 'string', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'sort_order' => ['sometimes', 'integer', 'min:0', 'max:10000'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('code'))) {
            $this->merge(['code' => strtolower(trim($this->input('code')))]);
        }
    }
}
