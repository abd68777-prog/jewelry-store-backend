<?php

namespace App\Http\Resources\Admin;

use App\Models\StockLevel;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A variant's stock in one market, for the low-stock page (FR-INV-10).
 *
 * @mixin StockLevel
 */
class StockLevelResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $product = $this->variant->product;

        return [
            'id' => $this->id,
            'market' => $this->market->code,
            'product' => ['id' => $product->id, 'sku' => $product->sku, 'name_ar' => $product->name_ar, 'name_en' => $product->name_en],
            'variant' => [
                'id' => $this->variant->id,
                'sku' => $this->variant->sku,
                'metal' => $this->variant->metal?->only(['code', 'name_ar', 'name_en']),
                'size' => $this->variant->size?->only(['code', 'name_ar', 'name_en']),
            ],
            'quantity' => $this->quantity,
            'reserved' => $this->reserved,
            'available' => $this->available(),
            'threshold' => $this->threshold,
            'state' => $this->available() === 0 ? 'out_of_stock' : 'low_stock',
        ];
    }
}
