<?php

namespace App\Http\Resources;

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
            'code' => $this->code,
            'type' => $this->type,
            'name_ar' => $this->name_ar,
            'name_en' => $this->name_en,
            'phone_code' => $this->phone_code,
            'delivery_estimate_ar' => $this->delivery_estimate_ar,
            'delivery_estimate_en' => $this->delivery_estimate_en,
            'currency' => new CurrencyResource($this->whenLoaded('currency')),
        ];
    }
}
