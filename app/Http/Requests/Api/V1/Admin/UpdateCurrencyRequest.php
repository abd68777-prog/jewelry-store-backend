<?php

namespace App\Http\Requests\Api\V1\Admin;

use App\Enums\MarketingRounding;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateCurrencyRequest extends FormRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'rate_per_usd' => ['sometimes', 'required', 'numeric', 'gt:0', 'max:1000000000', 'decimal:0,8'],
            'rounding_multiple' => ['sometimes', 'required', 'integer', 'min:1', 'max:1000000'],
            'marketing_rounding' => ['sometimes', 'required', Rule::enum(MarketingRounding::class)],
        ];
    }
}
