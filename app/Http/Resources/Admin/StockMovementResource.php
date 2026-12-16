<?php

namespace App\Http\Resources\Admin;

use App\Models\StockMovement;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One row of the movement log (FR-INV-08).
 *
 * @mixin StockMovement
 */
class StockMovementResource extends JsonResource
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
            'created_at' => $this->created_at,
            'product' => $this->whenLoaded('variant', fn () => [
                'id' => $this->variant->product->id,
                'sku' => $this->variant->product->sku,
                'name_ar' => $this->variant->product->name_ar,
                'name_en' => $this->variant->product->name_en,
            ]),
            'variant' => $this->whenLoaded('variant', fn () => [
                'id' => $this->variant->id,
                'sku' => $this->variant->sku,
                'metal' => $this->variant->metal?->only(['code', 'name_ar', 'name_en']),
                'size' => $this->variant->size?->only(['code', 'name_ar', 'name_en']),
            ]),
            'market' => $this->whenLoaded('market', fn () => $this->market->code),
            'type' => $this->type,
            'quantity' => $this->quantity,
            'quantity_after' => $this->quantity_after,
            'reserved_after' => $this->reserved_after,
            'reason' => $this->reason,
            'user' => $this->whenLoaded('user', fn () => $this->user?->only(['id', 'name'])),
            'order_id' => $this->order_id,
        ];
    }
}
