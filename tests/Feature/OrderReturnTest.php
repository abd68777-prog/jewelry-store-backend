<?php

namespace Tests\Feature;

use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\StockState;
use App\Models\Market;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderReturn;
use App\Models\ProductVariant;
use App\Models\StockLevel;
use App\Models\StockMovement;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Pieces a customer sent back (FR-ORD-07).
 */
class OrderReturnTest extends TestCase
{
    use RefreshDatabase;

    private Order $order;

    private OrderItem $item;

    private StockLevel $level;

    protected function setUp(): void
    {
        parent::setUp();

        $market = Market::factory()->create();
        $variant = ProductVariant::factory()->create();
        $this->level = StockLevel::factory()->for($variant, 'variant')->for($market)->create(['quantity' => 5]);
        $this->order = Order::factory()->for($market)->create([
            'status' => OrderStatus::Delivered,
            'payment_status' => PaymentStatus::Paid,
            'stock_state' => StockState::Deducted,
            'subtotal' => 30000,
            'discount' => 3000,
            'shipping' => 2000,
            'total' => 29000,
        ])->refresh();
        $this->item = OrderItem::factory()->for($this->order)->for($variant, 'variant')
            ->create(['product_id' => $variant->product_id, 'quantity' => 3, 'unit_price' => 10000]);
    }

    public function test_a_partial_return_restocks_only_intact_pieces_and_keeps_the_order_delivered(): void
    {
        $staff = $this->actingAsStaff(['orders' => 'update_status']);

        $this->recordReturn([$this->line(1, restock: true), $this->line(1, restock: false)])
            ->assertCreated()
            ->assertJsonPath('data.status', 'delivered')
            ->assertJsonPath('data.items.0.returned_quantity', 2)
            ->assertJsonPath('data.returns.0.reason', 'Wrong size')
            ->assertJsonPath('data.returns.0.user.id', $staff->id)
            ->assertJsonPath('data.returns.0.items.0.restocked', true)
            ->assertJsonPath('data.returns.0.items.1.restocked', false)
            ->assertJsonPath('data.returns.0.suggested_refund', 18000)
            ->assertJsonPath('data.payment_status', 'paid');

        $this->assertSame(6, $this->level->refresh()->quantity);
        $movement = StockMovement::query()->sole();
        $this->assertSame([$this->order->id, 1], [$movement->order_id, $movement->quantity]);
    }

    public function test_the_order_is_returned_once_every_piece_is_back(): void
    {
        $this->actingAsStaff(['orders' => 'update_status']);

        $this->recordReturn([$this->line(2)])->assertCreated()->assertJsonPath('data.status', 'delivered');
        $this->recordReturn([$this->line(1)])
            ->assertCreated()
            ->assertJsonPath('data.status', 'returned')
            ->assertJsonPath('data.status_history.0.to', 'returned');

        $this->assertSame(8, $this->level->refresh()->quantity);
        $this->recordReturn([$this->line(1)])->assertConflict()->assertJsonPath('code', 'order_not_returnable');
    }

    public function test_more_pieces_than_the_customer_has_are_refused(): void
    {
        $this->actingAsStaff(['orders' => 'update_status']);
        $this->recordReturn([$this->line(2)])->assertCreated();

        $this->recordReturn([$this->line(1), $this->line(1, restock: false)])
            ->assertUnprocessable()
            ->assertJsonPath('code', 'invalid_return_quantity')
            ->assertJsonPath('remaining', 1);

        $otherItem = OrderItem::factory()->for(Order::factory()->shamCash()->for(Market::factory()->syria()))->create();
        $this->recordReturn([['order_item_id' => $otherItem->id, 'quantity' => 1, 'restock' => true]])
            ->assertUnprocessable()
            ->assertJsonPath('code', 'invalid_return_quantity');

        $this->assertSame(1, OrderReturn::query()->count());
        $this->assertSame(7, $this->level->refresh()->quantity);
    }

    public function test_only_delivered_orders_are_returned_and_only_by_staff_who_change_orders(): void
    {
        $this->actingAsStaff(['orders' => 'view']);
        $this->recordReturn([$this->line(1)])->assertForbidden();

        $this->actingAsStaff(['orders' => 'update_status']);
        $this->postJson(route('v1.admin.orders.returns.store', $this->order), ['items' => []])->assertUnprocessable();

        $this->order->update(['status' => OrderStatus::Shipped]);
        $this->recordReturn([$this->line(1)])->assertConflict()->assertJsonPath('code', 'order_not_returnable');

        $this->assertSame(0, OrderReturn::query()->count());
    }

    /**
     * @return array{order_item_id: int, quantity: int, restock: bool}
     */
    private function line(int $quantity, bool $restock = true): array
    {
        return ['order_item_id' => $this->item->id, 'quantity' => $quantity, 'restock' => $restock];
    }

    /**
     * @param  list<array{order_item_id: int, quantity: int, restock: bool}>  $items
     */
    private function recordReturn(array $items): TestResponse
    {
        return $this->postJson(route('v1.admin.orders.returns.store', $this->order), ['reason' => 'Wrong size', 'items' => $items]);
    }
}
