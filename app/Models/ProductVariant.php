<?php

namespace App\Models;

use Database\Factories\ProductVariantFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * One purchasable metal x size combination of a product (FR-CAT-05..07).
 */
#[Fillable(['metal_id', 'size_id', 'sku', 'wholesale_price_cents', 'is_active', 'sort_order'])]
class ProductVariant extends Model
{
    /** @use HasFactory<ProductVariantFactory> */
    use HasFactory, SoftDeletes;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'wholesale_price_cents' => 'integer',
            'is_active' => 'boolean',
            'sort_order' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        static::saved(function (ProductVariant $variant): void {
            if ($variant->wasChanged('sku') || $variant->wasRecentlyCreated) {
                $variant->product->refreshSearchText();
            }
        });
    }

    /**
     * @return BelongsTo<Product, $this>
     */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class)->withTrashed();
    }

    /**
     * @return BelongsTo<OptionValue, $this>
     */
    public function metal(): BelongsTo
    {
        return $this->belongsTo(OptionValue::class, 'metal_id');
    }

    /**
     * @return BelongsTo<OptionValue, $this>
     */
    public function size(): BelongsTo
    {
        return $this->belongsTo(OptionValue::class, 'size_id');
    }

    /**
     * @return HasMany<StockLevel, $this>
     */
    public function stockLevels(): HasMany
    {
        return $this->hasMany(StockLevel::class);
    }
}
