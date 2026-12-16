<?php

namespace App\Http\Requests\Api\V1\Admin;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Returned pieces of a delivered order; restock says whether they are sold again (FR-ORD-07).
 */
class StoreReturnRequest extends FormRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'reason' => ['required', 'string', 'max:500'],
            'items' => ['required', 'array', 'min:1', 'max:200'],
            'items.*.order_item_id' => ['required', 'integer'],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:10000'],
            'items.*.restock' => ['required', 'boolean'],
        ];
    }

    /**
     * @return list<array{order_item_id: int, quantity: int, restock: bool}>
     */
    public function lines(): array
    {
        return array_map(fn (array $line): array => [
            'order_item_id' => (int) $line['order_item_id'],
            'quantity' => (int) $line['quantity'],
            'restock' => filter_var($line['restock'], FILTER_VALIDATE_BOOLEAN),
        ], array_values($this->validated('items')));
    }
}
