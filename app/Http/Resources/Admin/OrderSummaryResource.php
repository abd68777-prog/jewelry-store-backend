<?php

namespace App\Http\Resources\Admin;

use App\Enums\CancellationStatus;
use App\Models\Order;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * An order in the dashboard list. The total is in the minor unit of the order's currency.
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
            'awaiting_cancellation' => $this->cancellationStatus() === CancellationStatus::Pending,
            'payment_status' => $this->payment_status,
            'payment_method' => $this->payment_method,
            'customer_name' => $this->customer_name,
            'customer_phone' => $this->customer_phone,
            'item_count' => (int) $this->items_sum_quantity,
            'total' => $this->total,
            'currency' => ['code' => $this->currency, 'decimals' => $this->currency_decimals],
            'total_usd_cents' => $this->total_usd_cents,
            'created_at' => $this->created_at,
        ];
    }
}
