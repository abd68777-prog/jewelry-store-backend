<?php

namespace App\Http\Requests\Api\V1\Admin;

use App\Enums\MarketCode;
use App\Enums\MovementType;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Manual stock change: type, quantity and a mandatory reason (FR-INV-04). Inbound takes a positive quantity;
 * adjustment takes a signed, non-zero quantity.
 */
class AdjustStockRequest extends FormRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'variant_id' => ['required', 'integer', Rule::exists('product_variants', 'id')->whereNull('deleted_at')],
            'market' => ['required', Rule::enum(MarketCode::class)],
            'type' => ['required', Rule::in([MovementType::Inbound->value, MovementType::Adjustment->value])],
            'quantity' => ['required', 'integer', 'between:-100000,100000', 'not_in:0', Rule::when($this->input('type') === MovementType::Inbound->value, 'min:1')],
            'reason' => ['required', 'string', 'max:500'],
        ];
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('market'))) {
            $this->merge(['market' => strtoupper($this->input('market'))]);
        }
    }
}
