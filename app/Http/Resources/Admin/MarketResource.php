<?php

namespace App\Http\Resources\Admin;

use App\Models\Market;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Market
 */
class MarketResource extends JsonResource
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
            'name_ar' => $this->name_ar,
            'name_en' => $this->name_en,
            'payment_method' => $this->payment_method,
            'free_shipping_threshold_cents' => $this->free_shipping_threshold_cents,
            'whatsapp_number' => $this->whatsapp_number,
            'is_default' => $this->is_default,
        ];
    }
}
