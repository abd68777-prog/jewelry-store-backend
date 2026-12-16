<?php

namespace Tests\Feature;

use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\StockState;
use App\Models\Market;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Payment;
use App\Models\ProductVariant;
use App\Models\StockLevel;
use App\Services\Orders\OrderStateMachine;
use App\Services\Payments\StripeCheckout;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\FakesStripe;
use Tests\TestCase;

/**
 * Orders in the dashboard (FR-ORD-01..06, FR-PAY-09).
 */
class OrderAdminTest extends TestCase
{
    use FakesStripe, RefreshDatabase;

    private Market $gcc;

    private ProductVariant $variant;

    protected function setUp(): void
    {
        parent::setUp();

        $this->fakeStripe();
        $this->gcc = Market::factory()->create();
        $this->variant = ProductVariant::factory()->create();
        StockLevel::factory()->for($this->variant, 'variant')->for($this->gcc)->create(['quantity' => 5]);
    }

    public function test_the_list_is_filtered_and_searched(): void
    {
        $gulf = $this->order(['customer_name' => 'Lina Haddad', 'customer_phone' => '+971501234567']);
        $syria = Market::factory()->syria()->create();
        $syrian = Order::factory()->shamCash()->for($syria)->create([
            'customer_name' => 'سامر', 'customer_phone' => '+963944111222', 'status' => OrderStatus::PendingReceiptReview, 'created_at' => now()->subDays(10),
        ])->refresh();
        $this->actingAsStaff(['orders' => 'view']);

        $this->assertSame([$syrian->number, $gulf->number], $this->numbers([]));
        $this->assertSame([$syrian->number], $this->numbers(['market' => 'SY']));
        $this->assertSame([$syrian->number], $this->numbers(['status' => 'pending_receipt_review']));
        $this->assertSame([$gulf->number], $this->numbers(['payment_method' => 'stripe']));
        $this->assertSame([], $this->numbers(['payment_status' => 'paid']));
        $this->assertSame([$gulf->number], $this->numbers(['from' => now()->subDay()->toDateString(), 'to' => now()->toDateString()]));
        $this->assertSame([$gulf->number], $this->numbers(['q' => $gulf->number]));
        $this->assertSame([$gulf->number], $this->numbers(['q' => 'lina']));
        $this->assertSame([$syrian->number], $this->numbers(['q' => 'سامر']));
        $this->assertSame([$gulf->number], $this->numbers(['q' => '050 123 4567']));

        $this->getJson(route('v1.admin.orders.index', ['q' => $gulf->number]))->assertJsonPath('data.0.item_count', 2);
        $this->getJson(route('v1.admin.orders.index', ['status' => 'unknown']))->assertUnprocessable();
    }

    public function test_the_details_show_payment_history_and_next_statuses(): void
    {
        $order = $this->confirmedOrder();
        Payment::factory()->for($order)->create(['status' => PaymentStatus::Paid, 'stripe_payment_intent_id' => 'pi_123', 'paid_at' => now()]);
        $this->actingAsStaff(['orders' => 'view']);

        $this->getJson(route('v1.admin.orders.show', $order))
            ->assertOk()
            ->assertJsonPath('data.number', $order->number)
            ->assertJsonPath('data.allowed_statuses', ['processing', 'cancelled'])
            ->assertJsonPath('data.items.0.quantity', 2)
            ->assertJsonPath('data.payments.0.stripe_url', 'https://dashboard.stripe.com/test/payments/pi_123')
            ->assertJsonPath('data.status_history.0.to', 'confirmed')
            ->assertJsonPath('data.status_history.0.user', null);

        $this->getJson(route('v1.admin.orders.show', 'GCC-1'))->assertNotFound();
    }

    public function test_an_order_moves_to_delivered_with_its_tracking_and_history(): void
    {
        $order = $this->confirmedOrder();
        $staff = $this->actingAsStaff(['orders' => 'update_status']);

        $this->changeStatus($order, ['status' => 'processing'])->assertOk();
        $this->patchJson(route('v1.admin.orders.tracking.update', $order), ['tracking_number' => 'X'])->assertConflict()->assertJsonPath('code', 'order_not_shipped');

        $this->changeStatus($order, ['status' => 'shipped', 'tracking_carrier' => 'Aramex', 'tracking_number' => 'A-1', 'tracking_url' => 'https://aramex.example/A-1'])
            ->assertOk()
            ->assertJsonPath('data.tracking', ['carrier' => 'Aramex', 'number' => 'A-1', 'url' => 'https://aramex.example/A-1']);
        $this->patchJson(route('v1.admin.orders.tracking.update', $order), ['tracking_number' => 'A-2'])
            ->assertOk()
            ->assertJsonPath('data.tracking.number', 'A-2')
            ->assertJsonPath('data.tracking.carrier', 'Aramex');
        $this->changeStatus($order, ['status' => 'delivered'])
            ->assertOk()
            ->assertJsonPath('data.allowed_statuses', [])
            ->assertJsonPath('data.status_history.3.user.id', $staff->id);

        $this->assertStock(3, 0);
    }

    /**
     * @return array<string, array{array<string, string>, string}>
     */
    public static function invalidChanges(): array
    {
        return [
            'confirming by hand' => [['status' => 'confirmed'], 'status'],
            'rejecting outside the receipt review' => [['status' => 'rejected'], 'status'],
            'returning without a return' => [['status' => 'returned'], 'status'],
            'cancelling without a reason' => [['status' => 'cancelled'], 'reason'],
            'script as the tracking link' => [['status' => 'shipped', 'tracking_url' => 'javascript:alert(1)'], 'tracking_url'],
        ];
    }

    /**
     * @param  array<string, string>  $data
     */
    #[DataProvider('invalidChanges')]
    public function test_invalid_changes_are_refused(array $data, string $field): void
    {
        $order = $this->order();
        $this->actingAsAdmin();

        $this->changeStatus($order, $data)->assertUnprocessable()->assertJsonValidationErrors($field);

        $this->assertSame(OrderStatus::PendingPayment, $order->refresh()->status);
    }

    public function test_a_skipped_status_is_refused(): void
    {
        $order = $this->confirmedOrder();
        $this->actingAsAdmin();

        $this->changeStatus($order, ['status' => 'delivered'])
            ->assertConflict()
            ->assertJsonPath('code', 'invalid_transition')
            ->assertJsonPath('status', 'confirmed');
    }

    public function test_cancelling_a_paid_order_returns_the_pieces_and_keeps_the_payment(): void
    {
        $order = $this->confirmedOrder();
        $this->assertStock(3, 0);
        $this->actingAsAdmin();

        $this->changeStatus($order, ['status' => 'cancelled', 'reason' => 'Customer asked by phone.'])
            ->assertOk()
            ->assertJsonPath('data.status', 'cancelled')
            ->assertJsonPath('data.payment_status', 'paid')
            ->assertJsonPath('data.status_history.1.reason', 'Customer asked by phone.');

        $this->assertStock(5, 0);
    }

    public function test_cancelling_an_unpaid_order_closes_its_payment_page(): void
    {
        $order = $this->orderWithPaymentPage();
        $this->actingAsAdmin();

        $this->stripe->isDown = true;
        $this->changeStatus($order, ['status' => 'cancelled', 'reason' => 'Duplicate'])->assertServiceUnavailable();
        $this->assertSame(OrderStatus::PendingPayment, $order->refresh()->status);

        $this->stripe->isDown = false;
        $this->changeStatus($order, ['status' => 'cancelled', 'reason' => 'Duplicate'])->assertOk();
        $this->assertSame(['expired'], array_column($this->stripe->sessions, 'status'));
        $this->assertStock(5, 0);
    }

    public function test_an_order_paid_at_the_same_moment_is_confirmed_instead_of_cancelled(): void
    {
        $order = $this->orderWithPaymentPage();
        $this->stripe->pay('cs_test_1');
        $this->actingAsAdmin();

        $this->changeStatus($order, ['status' => 'cancelled', 'reason' => 'Duplicate'])
            ->assertConflict()
            ->assertJsonPath('code', 'payment_processing')
            ->assertJsonPath('number', $order->number);

        $this->assertSame(OrderStatus::Confirmed, $order->refresh()->status);
    }

    public function test_notes_are_kept_with_their_author(): void
    {
        $order = $this->order();
        $staff = $this->actingAsStaff(['orders' => 'update_status']);

        $this->postJson(route('v1.admin.orders.notes.store', $order), ['body' => ''])->assertUnprocessable();
        $this->postJson(route('v1.admin.orders.notes.store', $order), ['body' => 'Wrap as a gift'])
            ->assertCreated()
            ->assertJsonPath('data.notes.0.body', 'Wrap as a gift')
            ->assertJsonPath('data.notes.0.user.id', $staff->id);
    }

    public function test_viewing_does_not_allow_changing(): void
    {
        $order = $this->confirmedOrder();

        $this->actingAsStaff(['orders' => 'view']);
        $this->getJson(route('v1.admin.orders.show', $order))->assertOk();
        $this->changeStatus($order, ['status' => 'processing'])->assertForbidden();
        $this->patchJson(route('v1.admin.orders.tracking.update', $order), [])->assertForbidden();
        $this->postJson(route('v1.admin.orders.notes.store', $order), ['body' => 'x'])->assertForbidden();

        $this->actingAsStaff(['catalog' => 'edit']);
        $this->getJson(route('v1.admin.orders.index'))->assertForbidden();
        $this->getJson(route('v1.admin.orders.show', $order))->assertForbidden();
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function order(array $attributes = []): Order
    {
        $order = Order::factory()->for($this->gcc)->create(['payment_method' => PaymentMethod::Stripe, 'subtotal' => 73450, 'total' => 73450, ...$attributes]);
        OrderItem::factory()->for($order)->for($this->variant, 'variant')->create(['product_id' => $this->variant->product_id, 'quantity' => 2]);

        return $order->refresh();
    }

    private function confirmedOrder(): Order
    {
        return app(OrderStateMachine::class)->transition($this->order(), OrderStatus::Confirmed, attributes: ['payment_status' => PaymentStatus::Paid]);
    }

    private function orderWithPaymentPage(): Order
    {
        $order = $this->order();
        app(OrderStateMachine::class)->reserve($order);
        $this->assertSame(StockState::Reserved, $order->stock_state);
        app(StripeCheckout::class)->open($order);

        return $order;
    }

    /**
     * @param  array<string, string>  $data
     */
    private function changeStatus(Order $order, array $data): TestResponse
    {
        return $this->patchJson(route('v1.admin.orders.status.update', $order), $data);
    }

    /**
     * @param  array<string, string>  $filters
     * @return list<string>
     */
    private function numbers(array $filters): array
    {
        return $this->getJson(route('v1.admin.orders.index', $filters))->assertOk()->json('data.*.number');
    }

    private function assertStock(int $quantity, int $reserved): void
    {
        $level = StockLevel::where('market_id', $this->gcc->id)->sole();

        $this->assertSame([$quantity, $reserved], [$level->quantity, $level->reserved]);
    }
}
