<?php

namespace App\Http\Resources\Admin;

use App\Models\Coupon;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Coupon
 */
class CouponResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'code' => $this->code,
            'type' => $this->type,
            'value' => $this->value,
            'market' => $this->market?->code,
            'starts_at' => $this->starts_at,
            'ends_at' => $this->ends_at,
            'usage_limit' => $this->usage_limit,
            'used_count' => $this->used_count,
            'per_customer_limit' => $this->per_customer_limit,
            'min_subtotal_cents' => $this->min_subtotal_cents,
            'applies_to_wholesale' => $this->applies_to_wholesale,
            'is_active' => $this->is_active,
            'description' => $this->description,
            'category_ids' => $this->whenLoaded('categories', fn () => $this->categories->modelKeys()),
            'total_discount_cents' => $this->when($this->resource->hasAttribute('redemptions_sum_discount_cents'), fn (): int => (int) $this->redemptions_sum_discount_cents),
            'order_ids' => $this->whenLoaded('redemptions', fn () => $this->redemptions->pluck('order_id')->filter()->values()),
        ];
    }
}
