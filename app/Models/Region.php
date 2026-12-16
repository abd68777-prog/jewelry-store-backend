<?php

namespace App\Models;

use App\Enums\RegionType;
use Database\Factories\RegionFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A delivery destination of a market (a GCC country or a Syrian governorate) with its
 * currency and its shipping fee in USD cents (FR-SHP-01..02, FR-SHP-04).
 */
#[Fillable([
    'market_id',
    'currency_id',
    'type',
    'code',
    'name_ar',
    'name_en',
    'phone_code',
    'shipping_fee_cents',
    'delivery_estimate_ar',
    'delivery_estimate_en',
    'is_active',
    'sort_order',
])]
class Region extends Model
{
    /** @use HasFactory<RegionFactory> */
    use HasFactory;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'type' => RegionType::class,
            'shipping_fee_cents' => 'integer',
            'is_active' => 'boolean',
            'sort_order' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<Market, $this>
     */
    public function market(): BelongsTo
    {
        return $this->belongsTo(Market::class);
    }

    /**
     * @return BelongsTo<Currency, $this>
     */
    public function currency(): BelongsTo
    {
        return $this->belongsTo(Currency::class);
    }

    /**
     * @param  Builder<Region>  $query
     * @return Builder<Region>
     */
    #[Scope]
    protected function active(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }
}
