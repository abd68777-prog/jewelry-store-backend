<?php

namespace Tests\Feature;

use App\Enums\MovementType;
use App\Events\LowStockReached;
use App\Exceptions\ApiException;
use App\Exceptions\InsufficientStockException;
use App\Models\Market;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\StockLevel;
use App\Models\StockMovement;
use App\Services\Inventory\StockService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use LogicException;
use Tests\TestCase;

/**
 * Stock rules: available = quantity - reserved, all-or-nothing reservations, the movement ledger and the
 * one-time low-stock alert (BR-06..08, FR-INV-01..09, §6.1).
 */
class StockServiceTest extends TestCase
{
    use RefreshDatabase;

    private StockService $stock;

    private Market $gcc;

    private Market $syria;

    protected function setUp(): void
    {
        parent::setUp();

        $this->stock = app(StockService::class);
        $this->gcc = Market::factory()->create();
        $this->syria = Market::factory()->syria()->create();
    }

    public function test_reserving_then_confirming_turns_the_hold_into_a_sale(): void
    {
        $variant = $this->variantWithStock($this->syria, 5);

        $orderId = Order::factory()->shamCash()->for($this->syria)->create()->id;
        $this->stock->reserve([$variant->id => 2], $this->syria, $orderId);
        $this->assertLevel($variant, $this->syria, quantity: 5, reserved: 2);
        $this->assertSame([$variant->id => 3], $this->stock->available([$variant->id], $this->syria));

        $this->stock->commitReservation([$variant->id => 2], $this->syria, $orderId);
        $this->assertLevel($variant, $this->syria, quantity: 3, reserved: 0);

        $this->assertSame(
            [[MovementType::Inbound, 5, 5, 0], [MovementType::Reservation, 2, 5, 2], [MovementType::Sale, -2, 3, 0]],
            StockMovement::orderBy('id')->get()->map(fn (StockMovement $movement) => [$movement->type, $movement->quantity, $movement->quantity_after, $movement->reserved_after])->all(),
        );
        $this->assertSame(2, StockMovement::where('order_id', $orderId)->count());
    }

    public function test_a_reservation_is_all_or_nothing_and_lists_every_shortage(): void
    {
        $plenty = $this->variantWithStock($this->gcc, 10);
        $last = $this->variantWithStock($this->gcc, 1);
        $none = $this->variantWithStock($this->gcc, 0);

        try {
            $this->stock->reserve([$plenty->id => 2, $last->id => 2, $none->id => 1], $this->gcc);
            $this->fail('Expected InsufficientStockException.');
        } catch (InsufficientStockException $exception) {
            $this->assertSame([
                ['variant_id' => $last->id, 'sku' => $last->sku, 'requested' => 2, 'available' => 1],
                ['variant_id' => $none->id, 'sku' => $none->sku, 'requested' => 1, 'available' => 0],
            ], $exception->shortages);
        }

        $this->assertLevel($plenty, $this->gcc, quantity: 10, reserved: 0);
    }

    public function test_stock_is_per_market(): void
    {
        $variant = $this->variantWithStock($this->gcc, 3);

        $this->expectException(InsufficientStockException::class);
        $this->stock->sell([$variant->id => 1], $this->syria);
    }

    public function test_an_inactive_or_deleted_variant_cannot_be_sold(): void
    {
        $variant = $this->variantWithStock($this->gcc, 3);
        $variant->update(['is_active' => false]);

        $this->expectException(InsufficientStockException::class);
        $this->stock->reserve([$variant->id => 1], $this->gcc);
    }

    public function test_releasing_gives_the_held_quantity_back(): void
    {
        $variant = $this->variantWithStock($this->syria, 4);
        $this->stock->reserve([$variant->id => 3], $this->syria);

        $this->stock->release([$variant->id => 3], $this->syria);

        $this->assertLevel($variant, $this->syria, quantity: 4, reserved: 0);
    }

    public function test_an_adjustment_cannot_go_negative_or_below_the_reserved_quantity(): void
    {
        $variant = $this->variantWithStock($this->gcc, 3);
        $this->stock->reserve([$variant->id => 2], $this->gcc);

        try {
            $this->stock->adjust($variant, $this->gcc, -2, 'Damaged', null);
            $this->fail('Expected the adjustment to be rejected.');
        } catch (ApiException $exception) {
            $this->assertSame('insufficient_stock', $exception->errorCode);
        }

        $this->stock->adjust($variant, $this->gcc, -1, 'Damaged', null);
        $this->assertLevel($variant, $this->gcc, quantity: 2, reserved: 2);
    }

    public function test_a_transfer_is_two_adjustments_with_the_same_reason(): void
    {
        $variant = $this->variantWithStock($this->gcc, 5);

        $this->stock->transfer($variant, $this->gcc, $this->syria, 2, 'Moving to Damascus', null);

        $this->assertLevel($variant, $this->gcc, quantity: 3, reserved: 0);
        $this->assertLevel($variant, $this->syria, quantity: 2, reserved: 0);
        $this->assertSame(2, StockMovement::where('type', MovementType::Adjustment)->where('reason', 'Moving to Damascus')->count());
    }

    public function test_a_failed_transfer_changes_nothing(): void
    {
        $variant = $this->variantWithStock($this->gcc, 1);

        try {
            $this->stock->transfer($variant, $this->gcc, $this->syria, 2, 'Too many', null);
        } catch (ApiException) {
        }

        $this->assertLevel($variant, $this->gcc, quantity: 1, reserved: 0);
        $this->assertSame(0, (int) StockLevel::where('market_id', $this->syria->id)->sum('quantity'));
    }

    public function test_the_low_stock_alert_fires_once_until_stock_recovers(): void
    {
        Event::fake([LowStockReached::class]);
        $variant = $this->variantWithStock($this->gcc, 5, threshold: 2);

        $this->stock->sell([$variant->id => 2], $this->gcc);
        Event::assertNotDispatched(LowStockReached::class);

        $this->stock->sell([$variant->id => 1], $this->gcc);
        $this->stock->sell([$variant->id => 1], $this->gcc);
        Event::assertDispatchedTimes(LowStockReached::class, 1);

        $this->stock->receive($variant, $this->gcc, 5, 'Restock', null);
        $this->assertNull(StockLevel::where('product_variant_id', $variant->id)->where('market_id', $this->gcc->id)->value('low_stock_notified_at'));

        $this->stock->sell([$variant->id => 4], $this->gcc);
        Event::assertDispatchedTimes(LowStockReached::class, 2);
    }

    public function test_receiving_stock_that_is_still_low_does_not_alert(): void
    {
        Event::fake([LowStockReached::class]);
        $variant = $this->variantWithStock($this->gcc, 0);

        $this->stock->receive($variant, $this->gcc, 1, 'First piece', null);

        Event::assertNotDispatched(LowStockReached::class);
    }

    public function test_movements_are_append_only(): void
    {
        $this->variantWithStock($this->gcc, 1);

        $this->expectException(LogicException::class);
        StockMovement::first()->update(['quantity' => 99]);
    }

    private function variantWithStock(Market $market, int $quantity, ?int $threshold = null): ProductVariant
    {
        $variant = ProductVariant::factory()->for(Product::factory()->state(['low_stock_threshold' => $threshold]))->create();
        StockLevel::factory()->for($variant, 'variant')->for($market)->create(['quantity' => 0]);

        if ($quantity > 0) {
            $this->stock->receive($variant, $market, $quantity, 'Initial stock', null);
        }

        return $variant;
    }

    private function assertLevel(ProductVariant $variant, Market $market, int $quantity, int $reserved): void
    {
        $level = StockLevel::where('product_variant_id', $variant->id)->where('market_id', $market->id)->sole();

        $this->assertSame([$quantity, $reserved], [$level->quantity, $level->reserved]);
    }
}
