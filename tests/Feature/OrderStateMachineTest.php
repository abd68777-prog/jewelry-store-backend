<?php

namespace Tests\Feature;

use App\Enums\OrderStatus;
use App\Enums\StockState;
use App\Exceptions\ApiException;
use App\Exceptions\InsufficientStockException;
use App\Models\Coupon;
use App\Models\CouponRedemption;
use App\Models\Market;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\ProductVariant;
use App\Models\StockLevel;
use App\Models\StockMovement;
use App\Models\User;
use App\Services\Orders\OrderStateMachine;
use Illuminate\Foundation\Testing\RefreshDatabase;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Order numbers, statuses and their effect on stock and coupon use (SRS §6.1, BR-12, BR-13, BR-17, FR-DSC-04).
 */
class OrderStateMachineTest extends TestCase
{
    use RefreshDatabase;

    private OrderStateMachine $orders;

    private Market $gcc;

    private Market $syria;

    private ProductVariant $variant;

    protected function setUp(): void
    {
        parent::setUp();

        $this->orders = app(OrderStateMachine::class);
        $this->gcc = Market::factory()->create();
        $this->syria = Market::factory()->syria()->create();
        $this->variant = ProductVariant::factory()->create();
        StockLevel::factory()->for($this->variant, 'variant')->for($this->gcc)->create(['quantity' => 5]);
        StockLevel::factory()->for($this->variant, 'variant')->for($this->syria)->create(['quantity' => 5]);
    }

    public function test_order_numbers_start_with_the_market_code_and_are_unique(): void
    {
        $gulf = $this->order($this->gcc);
        $syrian = $this->order($this->syria);

        $this->assertSame('GCC-'.(10000 + $gulf->id), $gulf->refresh()->number);
        $this->assertSame('SY-'.(10000 + $syrian->id), $syrian->refresh()->number);
    }

    public function test_a_paid_stripe_order_turns_its_reservation_into_a_sale(): void
    {
        $order = $this->order($this->gcc);

        $this->orders->reserve($order);
        $this->assertStock($this->gcc, 5, 2);

        $this->orders->transition($order, OrderStatus::Confirmed);

        $this->assertStock($this->gcc, 3, 0);
        $this->assertStock($this->syria, 5, 0);
        $this->assertNotNull($order->refresh()->confirmed_at);
        $this->assertSame(StockState::Deducted, $order->stock_state);
        $this->assertSame(2, StockMovement::where('order_id', $order->id)->count());
    }

    public function test_a_second_confirmation_is_refused_and_deducts_nothing(): void
    {
        $order = $this->order($this->gcc);
        $staleCopy = Order::find($order->id);

        $this->orders->transition($order, OrderStatus::Confirmed);

        try {
            $this->orders->transition($staleCopy, OrderStatus::Confirmed);
            $this->fail('The second confirmation was accepted.');
        } catch (ApiException $exception) {
            $this->assertSame(['invalid_transition', 409], [$exception->errorCode, $exception->status]);
            $this->assertSame([OrderStatus::Processing, OrderStatus::Cancelled], $exception->extra['allowed']);
        }

        $this->assertStock($this->gcc, 3, 0);
    }

    public function test_a_sham_cash_order_holds_stock_from_the_receipt_until_the_decision(): void
    {
        $order = $this->order($this->syria);
        $reviewer = User::factory()->create();

        $this->orders->transition($order, OrderStatus::PendingReceiptReview);
        $this->assertStock($this->syria, 5, 2);

        $this->orders->transition($order, OrderStatus::Rejected, $reviewer, 'The amount did not arrive.');
        $this->assertStock($this->syria, 5, 0);

        $log = $order->statusLogs()->get()->last();
        $this->assertSame([OrderStatus::PendingReceiptReview, OrderStatus::Rejected], [$log->from_status, $log->to_status]);
        $this->assertSame([$reviewer->id, 'The amount did not arrive.'], [$log->user_id, $log->reason]);
    }

    /**
     * @return array<string, array{string, OrderStatus}>
     */
    public static function wrongPaymentFlows(): array
    {
        return [
            'Sham Cash without a receipt review' => ['SY', OrderStatus::Confirmed],
            'Stripe with a receipt' => ['GCC', OrderStatus::PendingReceiptReview],
            'unpaid order shipped' => ['GCC', OrderStatus::Shipped],
        ];
    }

    #[DataProvider('wrongPaymentFlows')]
    public function test_statuses_of_the_other_payment_method_are_refused(string $market, OrderStatus $next): void
    {
        $order = $this->order($market === 'SY' ? $this->syria : $this->gcc);

        $this->assertThrows(fn () => $this->orders->transition($order, $next), ApiException::class);
        $this->assertSame(OrderStatus::PendingPayment, $order->refresh()->status);
    }

    public function test_cancelling_a_confirmed_order_returns_the_pieces_and_the_coupon_use(): void
    {
        $coupon = Coupon::factory()->create();
        $order = $this->order($this->gcc, ['coupon_id' => $coupon->id, 'coupon_code' => $coupon->code, 'discount_usd_cents' => 1500]);

        $this->orders->transition($order, OrderStatus::Confirmed);
        $this->assertSame(1500, CouponRedemption::query()->counted()->where('order_id', $order->id)->sole()->discount_cents);
        $this->assertSame(1, $coupon->refresh()->used_count);

        $this->orders->transition($order, OrderStatus::Cancelled, User::factory()->create(), 'Customer request');

        $this->assertStock($this->gcc, 5, 0);
        $this->assertSame(0, CouponRedemption::query()->counted()->count());
        $this->assertSame(0, $coupon->refresh()->used_count);
    }

    public function test_an_unpaid_order_that_expires_releases_its_reservation(): void
    {
        $order = $this->order($this->gcc);
        $this->orders->reserve($order);

        $this->orders->transition($order, OrderStatus::Cancelled, reason: 'Payment time ended');

        $this->assertStock($this->gcc, 5, 0);
        $this->assertSame([], $order->allowedTransitions());
    }

    public function test_a_shortage_leaves_the_order_and_stock_unchanged(): void
    {
        $order = $this->order($this->gcc, quantity: 6);

        $this->assertThrows(fn () => $this->orders->transition($order, OrderStatus::Confirmed), InsufficientStockException::class);

        $this->assertSame(OrderStatus::PendingPayment, $order->refresh()->status);
        $this->assertSame(0, $order->statusLogs()->count());
        $this->assertStock($this->gcc, 5, 0);
    }

    public function test_tracking_is_saved_with_the_shipped_status(): void
    {
        $order = $this->order($this->gcc);
        $this->orders->transition($order, OrderStatus::Confirmed);
        $this->orders->transition($order, OrderStatus::Processing);
        $this->orders->transition($order, OrderStatus::Shipped, attributes: ['tracking_carrier' => 'Aramex', 'tracking_number' => 'A-1']);

        $this->assertSame([OrderStatus::Shipped, 'A-1'], [$order->refresh()->status, $order->tracking_number]);
        $this->assertSame(3, $order->statusLogs()->count());
    }

    public function test_the_status_history_is_append_only(): void
    {
        $order = $this->order($this->gcc);
        $this->orders->transition($order, OrderStatus::Cancelled);

        $this->expectException(LogicException::class);
        $order->statusLogs()->first()->delete();
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function order(Market $market, array $attributes = [], int $quantity = 2): Order
    {
        $factory = $market->is($this->syria) ? Order::factory()->shamCash() : Order::factory();
        $order = $factory->for($market)->create($attributes);
        OrderItem::factory()->for($order)->for($this->variant, 'variant')->create(['quantity' => $quantity]);

        return $order;
    }

    private function assertStock(Market $market, int $quantity, int $reserved): void
    {
        $level = StockLevel::where('product_variant_id', $this->variant->id)->where('market_id', $market->id)->sole();

        $this->assertSame([$quantity, $reserved], [$level->quantity, $level->reserved]);
    }
}
