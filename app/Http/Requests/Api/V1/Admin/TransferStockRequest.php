<?php

namespace App\Http\Requests\Api\V1\Admin;

use App\Enums\MarketCode;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Move pieces of a variant from one market's stock to the other (FR-INV-07).
 */
class TransferStockRequest extends FormRequest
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
            'from' => ['required', Rule::enum(MarketCode::class)],
            'to' => ['required', Rule::enum(MarketCode::class), 'different:from'],
            'quantity' => ['required', 'integer', 'min:1', 'max:100000'],
            'reason' => ['required', 'string', 'max:500'],
        ];
    }

    protected function prepareForValidation(): void
    {
        foreach (['from', 'to'] as $key) {
            if (is_string($this->input($key))) {
                $this->merge([$key => strtoupper($this->input($key))]);
            }
        }
    }
}
