<?php

namespace Tests\Feature;

use App\Models\Market;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\StockLevel;
use App\Services\Inventory\StockService;
use App\Services\Spreadsheet;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Dashboard inventory endpoints (FR-INV-02..11).
 */
class InventoryAdminTest extends TestCase
{
    use RefreshDatabase;

    private Market $gcc;

    private Market $syria;

    protected function setUp(): void
    {
        parent::setUp();

        $this->gcc = Market::factory()->create();
        $this->syria = Market::factory()->syria()->create();
    }

    public function test_a_manual_change_needs_a_type_quantity_and_reason(): void
    {
        $user = $this->actingAsStaff(['inventory' => 'adjust']);
        $variant = ProductVariant::factory()->create();

        $this->postJson(route('v1.admin.inventory.adjust'), ['variant_id' => $variant->id, 'market' => 'gcc', 'type' => 'inbound', 'quantity' => 4])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('reason');

        $this->postJson(route('v1.admin.inventory.adjust'), ['variant_id' => $variant->id, 'market' => 'gcc', 'type' => 'inbound', 'quantity' => -4, 'reason' => 'x'])
            ->assertJsonValidationErrors('quantity');

        $this->postJson(route('v1.admin.inventory.adjust'), ['variant_id' => $variant->id, 'market' => 'gcc', 'type' => 'inbound', 'quantity' => 4, 'reason' => 'Supplier delivery'])
            ->assertCreated()
            ->assertJsonPath('data.type', 'inbound')
            ->assertJsonPath('data.quantity_after', 4)
            ->assertJsonPath('data.market', 'GCC')
            ->assertJsonPath('data.user.id', $user->id);
    }

    public function test_an_adjustment_that_would_go_negative_is_rejected(): void
    {
        $this->actingAsStaff(['inventory' => 'adjust']);
        $variant = ProductVariant::factory()->create();

        $this->postJson(route('v1.admin.inventory.adjust'), ['variant_id' => $variant->id, 'market' => 'SY', 'type' => 'adjustment', 'quantity' => -1, 'reason' => 'Lost'])
            ->assertConflict()
            ->assertJsonPath('code', 'insufficient_stock');
    }

    public function test_view_only_staff_cannot_change_stock(): void
    {
        $this->actingAsStaff(['inventory' => 'view']);
        $variant = ProductVariant::factory()->create();

        $this->postJson(route('v1.admin.inventory.adjust'), ['variant_id' => $variant->id, 'market' => 'GCC', 'type' => 'inbound', 'quantity' => 1, 'reason' => 'x'])
            ->assertForbidden();

        $this->getJson(route('v1.admin.inventory.movements'))->assertOk();
    }

    public function test_a_transfer_moves_stock_between_markets(): void
    {
        $this->actingAsAdmin();
        $variant = $this->variantWithStock($this->gcc, 5);

        $this->postJson(route('v1.admin.inventory.transfer'), ['variant_id' => $variant->id, 'from' => 'GCC', 'to' => 'SY', 'quantity' => 3, 'reason' => 'Rebalance'])
            ->assertCreated()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.quantity', -3)
            ->assertJsonPath('data.1.market', 'SY');

        $this->postJson(route('v1.admin.inventory.transfer'), ['variant_id' => $variant->id, 'from' => 'GCC', 'to' => 'GCC', 'quantity' => 1, 'reason' => 'x'])
            ->assertJsonValidationErrors('to');
    }

    public function test_the_movement_log_filters_by_market_type_and_product(): void
    {
        $this->actingAsStaff(['inventory' => 'view']);
        $ring = $this->variantWithStock($this->gcc, 5);
        $this->variantWithStock($this->syria, 2);
        $orderId = Order::factory()->for($this->gcc)->create()->id;
        app(StockService::class)->sell([$ring->id => 1], $this->gcc, $orderId);

        $this->getJson(route('v1.admin.inventory.movements', ['market' => 'GCC']))->assertJsonCount(2, 'data');
        $this->getJson(route('v1.admin.inventory.movements', ['type' => 'sale']))
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.order_id', $orderId)
            ->assertJsonPath('data.0.quantity', -1)
            ->assertJsonPath('data.0.variant.sku', $ring->sku);
        $this->getJson(route('v1.admin.inventory.movements', ['product_id' => $ring->product_id]))->assertJsonCount(2, 'data');
        $this->getJson(route('v1.admin.inventory.movements', ['from' => now()->addDay()->toDateString()]))->assertJsonCount(0, 'data');
    }

    public function test_the_low_stock_page_lists_low_and_sold_out_variants_per_market(): void
    {
        $this->actingAsStaff(['inventory' => 'view']);
        $healthy = $this->variantWithStock($this->gcc, 10);
        $low = $this->variantWithStock($this->gcc, 2);
        $soldOut = $this->variantWithStock($this->gcc, 0);
        $customThreshold = $this->variantWithStock($this->gcc, 6, threshold: 8);
        $archived = $this->variantWithStock($this->gcc, 0);
        $archived->product->forceFill(['status' => 'archived'])->save();

        $response = $this->getJson(route('v1.admin.inventory.low-stock', ['market' => 'GCC']))->assertOk();

        $this->assertSame([$soldOut->id, $low->id, $customThreshold->id], $response->json('data.*.variant.id'));
        $response->assertJsonPath('data.0.state', 'out_of_stock')
            ->assertJsonPath('data.1.state', 'low_stock')
            ->assertJsonPath('data.2.threshold', 8);
        $this->assertNotContains($healthy->id, $response->json('data.*.variant.id'));
    }

    public function test_the_stock_report_downloads_as_excel_or_csv(): void
    {
        $this->actingAsStaff(['inventory' => 'view']);
        $variant = $this->variantWithStock($this->gcc, 7);
        app(StockService::class)->reserve([$variant->id => 2], $this->gcc);

        $xlsx = $this->get(route('v1.admin.inventory.export'), ['Accept-Language' => 'en'])->assertOk();
        $rows = iterator_to_array(app(Spreadsheet::class)->rows($xlsx->getFile()->getPathname(), 'xlsx'), false);

        $this->assertSame(['Product', 'SKU', 'Metal', 'Size', 'GCC Quantity', 'GCC Reserved', 'GCC Available', 'SY Quantity', 'SY Reserved', 'SY Available'], $rows[0]);
        $this->assertSame([$variant->sku, '', '', '7', '2', '5', '0', '0', '0'], array_slice($rows[1], 1));

        $csv = $this->get(route('v1.admin.inventory.export', ['format' => 'csv']), ['Accept-Language' => 'en'])->assertOk();
        $this->assertStringStartsWith("\u{FEFF}Product,SKU", file_get_contents($csv->getFile()->getPathname()));
    }

    private function variantWithStock(Market $market, int $quantity, ?int $threshold = null): ProductVariant
    {
        $variant = ProductVariant::factory()->for(Product::factory()->state(['low_stock_threshold' => $threshold]))->create();

        foreach ([$this->gcc, $this->syria] as $each) {
            StockLevel::factory()->for($variant, 'variant')->for($each)->create(['quantity' => 0]);
        }

        if ($quantity > 0) {
            app(StockService::class)->receive($variant, $market, $quantity, 'Initial', null);
        }

        return $variant;
    }
}
