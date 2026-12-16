<?php

namespace Tests\Feature;

use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\RefundStatus;
use App\Enums\StockState;
use App\Models\Market;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Payment;
use App\Models\ProductVariant;
use App\Models\StockLevel;
use App\Models\User;
use App\Services\Orders\OrderStateMachine;
use App\Services\Payments\StripeCheckout;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\FakesStripe;
use Tests\TestCase;

/**
 * "My orders" and cancelling by the customer (FR-ACC-01..02, FR-PAY-07, FR-ORD-09).
 */
class CustomerOrdersTest extends TestCase
{
    use FakesStripe, RefreshDatabase;

    private Market $gcc;

    private User $customer;

    private StockLevel $level;

    protected function setUp(): void
    {
        parent::setUp();

        $this->fakeStripe();
        $this->gcc = Market::factory()->create();
        $this->level = StockLevel::factory()->for(ProductVariant::factory(), 'variant')->for($this->gcc)->create(['quantity' => 5]);
        $this->customer = $this->actingAsCustomer();
    }

    public function test_the_list_shows_only_the_customers_orders_newest_first(): void
    {
        $first = $this->order();
        $second = $this->order();
        Order::factory()->for($this->gcc)->create();

        $this->getJson(route('v1.store.orders.index'))
            ->assertOk()
            ->assertJsonPath('data.*.number', [$second->number, $first->number])
            ->assertJsonPath('data.0.item_count', 2)
            ->assertJsonPath('data.0.total', 73450)
            ->assertJsonPath('data.0.currency.code', 'AED')
            ->assertJsonPath('meta.total', 2);
    }

    public function test_the_details_show_the_progress_without_internal_data(): void
    {
        $order = $this->confirmedOrder();
        $staff = User::factory()->create(['name' => 'Hidden Employee']);
        $stateMachine = app(OrderStateMachine::class);
        $stateMachine->transition($order, OrderStatus::Processing, $staff, 'Secret reason');
        $stateMachine->transition($order, OrderStatus::Shipped, $staff, attributes: ['tracking_carrier' => 'Aramex', 'tracking_number' => 'A-1']);
        $order->notes()->create(['body' => 'Secret note', 'user_id' => $staff->id]);
        $order->refunds()->create(['payment_id' => $order->payments()->value('id'), 'amount' => 500, 'currency' => 'AED', 'status' => RefundStatus::Succeeded, 'reason' => 'Secret refund']);

        $response = $this->getJson(route('v1.store.orders.show', $order->number))
            ->assertOk()
            ->assertJsonPath('data.status_history.*.status', ['confirmed', 'processing', 'shipped'])
            ->assertJsonPath('data.status_reason', null)
            ->assertJsonPath('data.tracking', ['carrier' => 'Aramex', 'number' => 'A-1', 'url' => null])
            ->assertJsonPath('data.refunded', 500)
            ->assertJsonPath('data.items.0.returned_quantity', 0)
            ->assertJsonPath('data.can_cancel', false)
            ->assertJsonPath('data.cancellation', null);

        $this->assertStringNotContainsString('Secret', $response->getContent());
        $this->assertStringNotContainsString('Hidden Employee', $response->getContent());
    }

    public function test_an_unpaid_order_is_cancelled_at_once_and_its_payment_page_closed(): void
    {
        $order = $this->orderWithPaymentPage();

        $this->withHeader('Accept-Language', 'ar')->cancel($order)
            ->assertOk()
            ->assertJsonPath('data.status', 'cancelled')
            ->assertJsonPath('data.status_reason', 'ألغاه الزبون.')
            ->assertJsonPath('data.can_cancel', false)
            ->assertJsonPath('data.cancellation', null)
            ->assertJsonPath('data.payment_url', null);

        $this->assertSame([5, 0], [$this->level->refresh()->quantity, $this->level->reserved]);
        $this->assertSame('expired', collect($this->stripe->sessions)->sole()['status']);
    }

    public function test_an_order_paid_at_the_same_moment_is_confirmed_instead_of_cancelled(): void
    {
        $order = $this->orderWithPaymentPage();
        $this->stripe->pay($order->payments()->sole()->stripe_session_id);

        $this->cancel($order)->assertConflict()->assertJsonPath('code', 'payment_processing');

        $this->assertSame(OrderStatus::Confirmed, $order->refresh()->status);
        $this->assertNull($order->cancellation_requested_at);
    }

    public function test_a_confirmed_order_waits_for_staff_who_approve_the_request(): void
    {
        $order = $this->confirmedOrder();
        $other = $this->confirmedOrder();

        $this->cancel($order, 'Wrong size')
            ->assertOk()
            ->assertJsonPath('data.status', 'confirmed')
            ->assertJsonPath('data.can_cancel', false)
            ->assertJsonPath('data.cancellation.status', 'pending')
            ->assertJsonPath('data.cancellation.reason', 'Wrong size');
        $this->cancel($order)->assertConflict()->assertJsonPath('code', 'order_not_cancellable');

        $this->actingAsStaff(['orders' => 'update_status']);
        $this->getJson(route('v1.admin.orders.index', ['awaiting_cancellation' => 1]))
            ->assertOk()
            ->assertJsonPath('data.*.number', [$order->number])
            ->assertJsonPath('data.0.awaiting_cancellation', true);
        $this->getJson(route('v1.admin.orders.index', ['awaiting_cancellation' => 0]))->assertJsonPath('data.*.number', [$other->number, $order->number]);
        $this->getJson(route('v1.admin.orders.show', $order))->assertJsonPath('data.allowed_statuses', ['cancelled']);
        $this->changeStatus($order, 'processing')->assertConflict()->assertJsonPath('code', 'invalid_transition');
        $this->changeStatus($order, 'cancelled')
            ->assertOk()
            ->assertJsonPath('data.status', 'cancelled')
            ->assertJsonPath('data.cancellation.status', 'approved');

        $this->assertSame(3, $this->level->refresh()->quantity);
        $this->actingAs($this->customer, 'clerk');
        $this->getJson(route('v1.store.orders.show', $order->number))->assertJsonPath('data.status_reason', 'As requested');
    }

    public function test_staff_decline_a_request_and_the_order_goes_on(): void
    {
        $order = $this->confirmedOrder();
        $this->cancel($order)->assertOk();

        $this->actingAsStaff(['orders' => 'view']);
        $this->decline($order)->assertForbidden();

        $staff = $this->actingAsStaff(['orders' => 'update_status']);
        $this->postJson(route('v1.admin.orders.cancellation.decline', $order))->assertUnprocessable();
        $this->decline($order)
            ->assertOk()
            ->assertJsonPath('data.cancellation.status', 'declined')
            ->assertJsonPath('data.allowed_statuses', ['processing', 'cancelled']);
        $this->decline($order)->assertConflict()->assertJsonPath('code', 'no_cancellation_request');
        $this->assertDatabaseHas('audit_logs', ['action' => 'order.cancellation_declined', 'user_id' => $staff->id]);

        $this->actingAs($this->customer, 'clerk');
        $this->getJson(route('v1.store.orders.show', $order->number))
            ->assertJsonPath('data.cancellation.decline_reason', 'Already engraved')
            ->assertJsonPath('data.can_cancel', false);
        $this->cancel($order)->assertConflict()->assertJsonPath('code', 'order_not_cancellable');

        $this->actingAsStaff(['orders' => 'update_status']);
        $this->changeStatus($order, 'processing')->assertOk();
    }

    /**
     * @return array<string, array{OrderStatus}>
     */
    public static function lateStatuses(): array
    {
        return [
            'receipt under review' => [OrderStatus::PendingReceiptReview],
            'processing' => [OrderStatus::Processing],
            'shipped' => [OrderStatus::Shipped],
            'delivered' => [OrderStatus::Delivered],
            'cancelled' => [OrderStatus::Cancelled],
        ];
    }

    #[DataProvider('lateStatuses')]
    public function test_orders_that_can_no_longer_be_cancelled(OrderStatus $status): void
    {
        $order = $this->order();
        $order->update(['status' => $status]);

        $this->cancel($order)->assertConflict()->assertJsonPath('code', 'order_not_cancellable')->assertJsonPath('status', $status->value);

        $this->assertNull($order->refresh()->cancellation_requested_at);
    }

    public function test_another_customers_order_is_not_found(): void
    {
        $order = $this->confirmedOrder();
        $this->actingAsCustomer();

        $this->getJson(route('v1.store.orders.show', $order->number))->assertNotFound();
        $this->cancel($order)->assertNotFound();
    }

    private function order(): Order
    {
        $order = Order::factory()->for($this->customer)->for($this->gcc)->create(['subtotal' => 73450, 'total' => 73450]);
        OrderItem::factory()->for($order)->create([
            'product_variant_id' => $this->level->product_variant_id,
            'quantity' => 2,
        ]);

        return $order->refresh();
    }

    private function confirmedOrder(): Order
    {
        $order = app(OrderStateMachine::class)->transition($this->order(), OrderStatus::Confirmed, attributes: ['payment_status' => PaymentStatus::Paid]);
        Payment::factory()->for($order)->create(['status' => PaymentStatus::Paid, 'amount' => 73450, 'paid_at' => now()]);

        return $order;
    }

    private function orderWithPaymentPage(): Order
    {
        $order = $this->order();
        app(OrderStateMachine::class)->reserve($order);
        $this->assertSame(StockState::Reserved, $order->stock_state);
        app(StripeCheckout::class)->open($order);

        return $order;
    }

    private function cancel(Order $order, ?string $reason = null): TestResponse
    {
        return $this->postJson(route('v1.store.orders.cancel', $order->number), ['reason' => $reason]);
    }

    private function decline(Order $order): TestResponse
    {
        return $this->postJson(route('v1.admin.orders.cancellation.decline', $order), ['reason' => 'Already engraved']);
    }

    private function changeStatus(Order $order, string $status): TestResponse
    {
        return $this->patchJson(route('v1.admin.orders.status.update', $order), ['status' => $status, 'reason' => 'As requested']);
    }
}
