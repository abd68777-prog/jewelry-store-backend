<?php

namespace App\Http\Resources\Admin;

use App\Models\ProductVariant;
use App\Models\StockLevel;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin ProductVariant
 */
class ProductVariantResource extends JsonResource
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
            'sku' => $this->sku,
            'metal' => new OptionValueResource($this->whenLoaded('metal')),
            'size' => new OptionValueResource($this->whenLoaded('size')),
            'wholesale_price_cents' => $this->wholesale_price_cents,
            'is_active' => $this->is_active,
            'sort_order' => $this->sort_order,
            'stock' => $this->whenLoaded('stockLevels', fn () => $this->stockLevels->map(fn (StockLevel $level) => [
                'market' => $level->market->code,
                'quantity' => $level->quantity,
                'reserved' => $level->reserved,
                'available' => $level->available(),
            ])->values()),
        ];
    }
}
