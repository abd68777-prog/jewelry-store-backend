<?php

namespace App\Models;

use Database\Factories\StockLevelFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Stock of one variant in one market (FR-INV-01). Change it only through App\Services\StockService,
 * which locks the row and writes the movement ledger.
 */
#[Fillable(['product_variant_id', 'market_id'])]
class StockLevel extends Model
{
    /** @use HasFactory<StockLevelFactory> */
    use HasFactory;

    /**
     * @var array<string, int>
     */
    protected $attributes = [
        'quantity' => 0,
        'reserved' => 0,
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'quantity' => 'integer',
            'reserved' => 'integer',
            'low_stock_notified_at' => 'datetime',
        ];
    }

    /**
     * Available = on hand - reserved (BR-06).
     */
    public function available(): int
    {
        return max(0, $this->quantity - $this->reserved);
    }

    /**
     * @return BelongsTo<ProductVariant, $this>
     */
    public function variant(): BelongsTo
    {
        return $this->belongsTo(ProductVariant::class, 'product_variant_id')->withTrashed();
    }

    /**
     * @return BelongsTo<Market, $this>
     */
    public function market(): BelongsTo
    {
        return $this->belongsTo(Market::class);
    }
}
