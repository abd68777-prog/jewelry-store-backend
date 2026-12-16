<?php

namespace App\Http\Resources\Admin;

use App\Models\Region;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Region
 */
class RegionResource extends JsonResource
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
            'market' => $this->whenLoaded('market', fn () => $this->market->code),
            'type' => $this->type,
            'code' => $this->code,
            'name_ar' => $this->name_ar,
            'name_en' => $this->name_en,
            'phone_code' => $this->phone_code,
            'currency' => $this->whenLoaded('currency', fn () => $this->currency->code),
            'shipping_fee_cents' => $this->shipping_fee_cents,
            'delivery_estimate_ar' => $this->delivery_estimate_ar,
            'delivery_estimate_en' => $this->delivery_estimate_en,
            'is_active' => $this->is_active,
            'sort_order' => $this->sort_order,
        ];
    }
}
