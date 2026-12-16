<?php

namespace App\Http\Resources;

use App\Models\Order;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * An order in the customer's list (FR-ACC-01). The total is in the minor unit of the order's currency.
 *
 * @mixin Order
 */
class OrderSummaryResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'number' => $this->number,
            'market' => $this->market->code,
            'status' => $this->status,
            'payment_status' => $this->payment_status,
            'item_count' => (int) $this->items_sum_quantity,
            'total' => $this->total,
            'currency' => ['code' => $this->currency, 'decimals' => $this->currency_decimals],
            'created_at' => $this->created_at,
        ];
    }
}
