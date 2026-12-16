<?php

namespace App\Http\Resources\Admin;

use App\Models\Currency;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Dashboard view of a currency, including its exchange rate and who last changed it (FR-CUR-02).
 *
 * @mixin Currency
 */
class CurrencyResource extends JsonResource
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
            'symbol_ar' => $this->symbol_ar,
            'symbol_en' => $this->symbol_en,
            'decimals' => $this->decimals,
            'rate_per_usd' => $this->rate_per_usd,
            'rounding_multiple' => $this->rounding_multiple,
            'marketing_rounding' => $this->marketing_rounding,
            'rate_updated_at' => $this->rate_updated_at,
            'rate_updated_by' => $this->whenLoaded('rateUpdatedBy', fn (): ?array => $this->rateUpdatedBy ? [
                'id' => $this->rateUpdatedBy->id,
                'name' => $this->rateUpdatedBy->name,
            ] : null),
        ];
    }
}
