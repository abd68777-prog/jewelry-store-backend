<?php

namespace App\Events;

use App\Models\StockLevel;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * Available stock of a variant in a market fell to or below its threshold (FR-INV-09). Fired once; it fires
 * again only after the stock has gone back above the threshold.
 */
class LowStockReached implements ShouldDispatchAfterCommit
{
    use Dispatchable, SerializesModels;

    public function __construct(public StockLevel $stockLevel, public int $threshold) {}
}
