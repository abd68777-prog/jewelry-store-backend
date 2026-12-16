<?php

namespace App\Http\Requests\Api\V1\Admin;

use App\Enums\MarketCode;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Bulk publish / unpublish / archive, or show / hide in a market (FR-CAT-19 add-on).
 */
class BulkProductActionRequest extends FormRequest
{
    public const ACTIONS = ['publish', 'unpublish', 'archive', 'show', 'hide'];

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'action' => ['required', Rule::in(self::ACTIONS)],
            'market' => ['required_if:action,show,hide', 'nullable', Rule::enum(MarketCode::class)],
            'product_ids' => ['required', 'array', 'min:1', 'max:200'],
            'product_ids.*' => ['integer', 'distinct', Rule::exists('products', 'id')->whereNull('deleted_at')],
        ];
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('market'))) {
            $this->merge(['market' => strtoupper($this->input('market'))]);
        }
    }
}
