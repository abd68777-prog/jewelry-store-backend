<?php

namespace App\Models;

use App\Enums\MarketingRounding;
use Database\Factories\CurrencyFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A display and payment currency. Prices are stored in USD cents and converted with
 * rate_per_usd (BR-19, BR-20). rounding_multiple is expressed in the currency's minor units.
 */
#[Fillable([
    'code',
    'name_ar',
    'name_en',
    'symbol_ar',
    'symbol_en',
    'decimals',
    'rate_per_usd',
    'rounding_multiple',
    'marketing_rounding',
    'rate_updated_at',
    'rate_updated_by',
    'auto_update_rate',
])]
class Currency extends Model
{
    /** @use HasFactory<CurrencyFactory> */
    use HasFactory;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'auto_update_rate' => 'boolean',
            'decimals' => 'integer',
            'rate_per_usd' => 'decimal:8',
            'rounding_multiple' => 'integer',
            'marketing_rounding' => MarketingRounding::class,
            'rate_updated_at' => 'datetime',
        ];
    }

    /**
     * @return HasMany<Region, $this>
     */
    public function regions(): HasMany
    {
        return $this->hasMany(Region::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function rateUpdatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'rate_updated_by');
    }
}
