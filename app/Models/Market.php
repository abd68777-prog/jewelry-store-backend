<?php

namespace App\Models;

use App\Enums\MarketCode;
use App\Enums\PaymentMethod;
use Database\Factories\MarketFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * An independent selling scope with its own stock, payment method and shipping (SRS §2.1).
 */
#[Fillable([
    'code',
    'name_ar',
    'name_en',
    'payment_method',
    'free_shipping_threshold_cents',
    'whatsapp_number',
    'is_default',
    'wholesale_enabled',
])]
class Market extends Model
{
    /** @use HasFactory<MarketFactory> */
    use HasFactory;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'wholesale_enabled' => 'boolean',
            'code' => MarketCode::class,
            'payment_method' => PaymentMethod::class,
            'free_shipping_threshold_cents' => 'integer',
            'is_default' => 'boolean',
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
     * Products visible in this market (FR-CAT-14).
     *
     * @return BelongsToMany<Product, $this>
     */
    public function products(): BelongsToMany
    {
        return $this->belongsToMany(Product::class);
    }
}
