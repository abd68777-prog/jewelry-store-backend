<?php

namespace App\Services\Inventory;

use App\Enums\MovementType;
use App\Events\LowStockReached;
use App\Exceptions\ApiException;
use App\Exceptions\InsufficientStockException;
use App\Models\Market;
use App\Models\ProductVariant;
use App\Models\StockLevel;
use App\Models\StockMovement;
use App\Models\User;
use App\Services\StoreSettings;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The only writer of stock (FR-INV-01..09). Every change locks the stock rows (SELECT ... FOR UPDATE, in id order
 * to avoid deadlocks), validates against BR-06/07, updates the row and appends a movement, in one transaction,
 * so the last piece can never be sold twice (FR-INV-06).
 *
 * Order-related methods take $lines as [variant_id => quantity].
 */
class StockService
{
    public function __construct(private readonly StoreSettings $settings) {}

    /**
     * Goods received into a market (manual "inbound").
     */
    public function receive(ProductVariant $variant, Market $market, int $quantity, string $reason, ?User $user): StockMovement
    {
        $this->assertPositive($quantity);

        return $this->mutateOne($variant, $market, MovementType::Inbound, $quantity, 0, $reason, $user);
    }

    /**
     * Manual correction by a signed quantity; the result can be neither negative nor below the reserved quantity
     * (FR-INV-04, BR-07).
     */
    public function adjust(ProductVariant $variant, Market $market, int $delta, string $reason, ?User $user): StockMovement
    {
        if ($delta === 0) {
            throw new ApiException('invalid_quantity', __('The quantity must not be zero.'), 422);
        }

        return $this->mutateOne($variant, $market, MovementType::Adjustment, $delta, 0, $reason, $user);
    }

    /**
     * Move stock between markets as two adjustment movements with the same reason (FR-INV-07).
     *
     * @return array{0: StockMovement, 1: StockMovement}
     */
    public function transfer(ProductVariant $variant, Market $from, Market $to, int $quantity, string $reason, ?User $user): array
    {
        $this->assertPositive($quantity);

        if ($from->is($to)) {
            throw new ApiException('invalid_transfer', __('Choose two different markets.'), 422);
        }

        return DB::transaction(function () use ($variant, $from, $to, $quantity, $reason, $user): array {
            $levels = $this->lockLevels([$variant->id], $from)->merge($this->lockLevels([$variant->id], $to))->keyBy('market_id');

            return [
                $this->apply($levels[$from->id], MovementType::Adjustment, -$quantity, 0, $reason, $user, null),
                $this->apply($levels[$to->id], MovementType::Adjustment, $quantity, 0, $reason, $user, null),
            ];
        });
    }

    /**
     * Hold quantities for an order: Sham Cash receipt upload, or the 30-minute Stripe session (§6.1, open point 2).
     * All-or-nothing: if any line is short, nothing is reserved and every shortage is reported.
     *
     * @param  array<int, int>  $lines
     * @return Collection<int, StockMovement>
     */
    public function reserve(array $lines, Market $market, ?int $orderId = null): Collection
    {
        return DB::transaction(function () use ($lines, $market, $orderId): Collection {
            $levels = $this->lockLevels(array_keys($lines), $market)->keyBy('product_variant_id');
            $this->assertAvailable($lines, $levels);

            return collect($lines)->map(fn (int $quantity, int $variantId) => $this->apply(
                $levels[$variantId], MovementType::Reservation, 0, $quantity, null, null, $orderId,
            ))->values();
        });
    }

    /**
     * Give back held quantities: receipt rejected, order cancelled or Stripe session expired.
     *
     * @param  array<int, int>  $lines
     * @return Collection<int, StockMovement>
     */
    public function release(array $lines, Market $market, ?int $orderId = null): Collection
    {
        return DB::transaction(function () use ($lines, $market, $orderId): Collection {
            $levels = $this->lockLevels(array_keys($lines), $market)->keyBy('product_variant_id');

            return collect($lines)->map(function (int $quantity, int $variantId) use ($levels, $orderId): StockMovement {
                $level = $levels[$variantId];

                return $this->apply($level, MovementType::Release, 0, -min($quantity, $level->reserved), null, null, $orderId);
            })->values();
        });
    }

    /**
     * Turn a reservation into a final deduction when the order is confirmed (§6.1).
     *
     * @param  array<int, int>  $lines
     * @return Collection<int, StockMovement>
     */
    public function commitReservation(array $lines, Market $market, ?int $orderId = null): Collection
    {
        return DB::transaction(function () use ($lines, $market, $orderId): Collection {
            $levels = $this->lockLevels(array_keys($lines), $market)->keyBy('product_variant_id');

            foreach ($lines as $variantId => $quantity) {
                if ($levels[$variantId]->reserved < $quantity) {
                    throw new ApiException('reservation_missing', __('The reserved quantity for this order is missing.'), 409);
                }
            }

            return collect($lines)->map(fn (int $quantity, int $variantId) => $this->apply(
                $levels[$variantId], MovementType::Sale, -$quantity, -$quantity, null, null, $orderId,
            ))->values();
        });
    }

    /**
     * Deduct without a prior reservation, e.g. a paid Stripe order whose session reservation had already expired.
     *
     * @param  array<int, int>  $lines
     * @return Collection<int, StockMovement>
     */
    public function sell(array $lines, Market $market, ?int $orderId = null): Collection
    {
        return DB::transaction(function () use ($lines, $market, $orderId): Collection {
            $levels = $this->lockLevels(array_keys($lines), $market)->keyBy('product_variant_id');
            $this->assertAvailable($lines, $levels);

            return collect($lines)->map(fn (int $quantity, int $variantId) => $this->apply(
                $levels[$variantId], MovementType::Sale, -$quantity, 0, null, null, $orderId,
            ))->values();
        });
    }

    /**
     * Put returned pieces back into stock (returns, or cancelling a confirmed order).
     *
     * @param  array<int, int>  $lines
     * @return Collection<int, StockMovement>
     */
    public function restock(array $lines, Market $market, ?int $orderId, ?string $reason, ?User $user): Collection
    {
        return DB::transaction(function () use ($lines, $market, $orderId, $reason, $user): Collection {
            $levels = $this->lockLevels(array_keys($lines), $market)->keyBy('product_variant_id');

            return collect($lines)->map(fn (int $quantity, int $variantId) => $this->apply(
                $levels[$variantId], MovementType::Return, $quantity, 0, $reason, $user, $orderId,
            ))->values();
        });
    }

    /**
     * Available quantity per variant in the market, without locking (for display and cart checks).
     *
     * @param  list<int>  $variantIds
     * @return array<int, int>
     */
    public function available(array $variantIds, Market $market): array
    {
        return StockLevel::query()
            ->where('market_id', $market->id)
            ->whereIn('product_variant_id', $variantIds)
            ->get()
            ->mapWithKeys(fn (StockLevel $level) => [$level->product_variant_id => $level->available()])
            ->all() + array_fill_keys($variantIds, 0);
    }

    public function thresholdFor(StockLevel $level): int
    {
        return $level->variant->product->low_stock_threshold ?? (int) $this->settings->get('inventory.low_stock_threshold');
    }

    private function mutateOne(ProductVariant $variant, Market $market, MovementType $type, int $quantityDelta, int $reservedDelta, string $reason, ?User $user): StockMovement
    {
        return DB::transaction(function () use ($variant, $market, $type, $quantityDelta, $reservedDelta, $reason, $user): StockMovement {
            $level = $this->lockLevels([$variant->id], $market)->sole();

            return $this->apply($level, $type, $quantityDelta, $reservedDelta, $reason, $user, null);
        });
    }

    /**
     * Lock (creating when missing) the stock rows of the variants in the market, in id order.
     *
     * @param  list<int>  $variantIds
     * @return Collection<int, StockLevel>
     */
    private function lockLevels(array $variantIds, Market $market): Collection
    {
        foreach ($variantIds as $variantId) {
            StockLevel::firstOrCreate(['product_variant_id' => $variantId, 'market_id' => $market->id]);
        }

        return StockLevel::query()
            ->with('variant.product')
            ->where('market_id', $market->id)
            ->whereIn('product_variant_id', $variantIds)
            ->orderBy('id')
            ->lockForUpdate()
            ->get();
    }

    /**
     * @param  array<int, int>  $lines
     * @param  Collection<int, StockLevel>  $levels  keyed by variant id
     */
    private function assertAvailable(array $lines, Collection $levels): void
    {
        $shortages = [];

        foreach ($lines as $variantId => $quantity) {
            $this->assertPositive($quantity);
            $level = $levels[$variantId];

            if ($level->available() < $quantity || $level->variant->trashed() || ! $level->variant->is_active) {
                $shortages[] = [
                    'variant_id' => $variantId,
                    'sku' => $level->variant->sku,
                    'requested' => $quantity,
                    'available' => $level->variant->is_active && ! $level->variant->trashed() ? $level->available() : 0,
                ];
            }
        }

        if ($shortages !== []) {
            throw new InsufficientStockException($shortages);
        }
    }

    private function apply(StockLevel $level, MovementType $type, int $quantityDelta, int $reservedDelta, ?string $reason, ?User $user, ?int $orderId): StockMovement
    {
        $quantity = $level->quantity + $quantityDelta;
        $reserved = $level->reserved + $reservedDelta;

        if ($quantity < 0 || $reserved < 0 || $reserved > $quantity) {
            throw new ApiException('insufficient_stock', __('This change would make the stock of :sku negative or lower than its reserved quantity.', ['sku' => $level->variant->sku]), 409);
        }

        $availableBefore = $level->available();
        $level->forceFill(['quantity' => $quantity, 'reserved' => $reserved]);
        $this->trackThreshold($level, $availableBefore);
        $level->save();

        return StockMovement::create([
            'stock_level_id' => $level->id,
            'product_variant_id' => $level->product_variant_id,
            'market_id' => $level->market_id,
            'type' => $type,
            'quantity' => $type->affectsReservedQuantity() ? $reservedDelta : $quantityDelta,
            'quantity_after' => $quantity,
            'reserved_after' => $reserved,
            'reason' => $reason,
            'user_id' => $user?->id,
            'order_id' => $orderId,
        ]);
    }

    /**
     * One alert when available stock crosses down to the threshold; re-armed once it is back above (FR-INV-09).
     */
    private function trackThreshold(StockLevel $level, int $availableBefore): void
    {
        $threshold = $this->thresholdFor($level);
        $isLow = $level->available() <= $threshold;

        if ($isLow && $level->available() < $availableBefore && $level->low_stock_notified_at === null) {
            $level->low_stock_notified_at = now();
            LowStockReached::dispatch($level, $threshold);
        } elseif (! $isLow && $level->low_stock_notified_at !== null) {
            $level->low_stock_notified_at = null;
        }
    }

    private function assertPositive(int $quantity): void
    {
        if ($quantity <= 0) {
            throw new ApiException('invalid_quantity', __('The quantity must be greater than zero.'), 422);
        }
    }
}
