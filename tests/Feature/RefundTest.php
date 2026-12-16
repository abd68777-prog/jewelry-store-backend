<?php

namespace Tests\Feature;

use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\RefundStatus;
use App\Models\Market;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Refund;
use App\Models\StripeEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\FakesStripe;
use Tests\TestCase;

/**
 * Refunds reported by Stripe and refunds made by hand through Sham Cash (FR-PAY-10..11, BR-23).
 */
class RefundTest extends TestCase
{
    use FakesStripe, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->fakeStripe();
    }

    public function test_stripe_refunds_update_the_payment_status(): void
    {
        $order = $this->stripeOrder();

        $this->refundEvent('refund.created', 're_1', 10000, 'succeeded', 'evt_1')->assertNoContent();
        $this->assertSame(PaymentStatus::PartiallyRefunded, $order->refresh()->payment_status);

        $this->refundEvent('refund.created', 're_2', 26725, 'succeeded', 'evt_2')->assertNoContent();
        $this->assertSame(PaymentStatus::Refunded, $order->refresh()->payment_status);
        $this->assertSame(OrderStatus::Delivered, $order->status);

        $this->actingAsStaff(['orders' => 'view']);
        $this->getJson(route('v1.admin.orders.show', $order))
            ->assertOk()
            ->assertJsonPath('data.refunded', 36725)
            ->assertJsonPath('data.refundable', 0)
            ->assertJsonPath('data.refunds.0.stripe_refund_id', 're_1')
            ->assertJsonPath('data.refunds.0.user', null);
    }

    public function test_repeated_and_late_refund_events_count_once(): void
    {
        $order = $this->stripeOrder();

        $this->refundEvent('refund.updated', 're_1', 10000, 'succeeded', 'evt_2');
        $this->refundEvent('refund.updated', 're_1', 10000, 'succeeded', 'evt_2');
        $this->refundEvent('refund.updated', 're_1', 10000, 'succeeded', 'evt_3');
        $this->refundEvent('refund.created', 're_1', 10000, 'pending', 'evt_1')->assertNoContent();

        $refund = Refund::query()->sole();
        $this->assertSame([10000, RefundStatus::Succeeded], [$refund->amount, $refund->status]);
        $this->assertSame(PaymentStatus::PartiallyRefunded, $order->refresh()->payment_status);
    }

    public function test_a_failed_refund_is_taken_back_and_leaves_a_note(): void
    {
        $order = $this->stripeOrder();

        $this->refundEvent('refund.created', 're_1', 36725, 'pending', 'evt_1');
        $this->assertSame(PaymentStatus::Paid, $order->refresh()->payment_status);
        $this->refundEvent('refund.updated', 're_1', 36725, 'succeeded', 'evt_2');
        $this->assertSame(PaymentStatus::Refunded, $order->refresh()->payment_status);
        $this->refundEvent('refund.failed', 're_1', 36725, 'failed', 'evt_3');

        $this->assertSame(PaymentStatus::Paid, $order->refresh()->payment_status);
        $this->assertSame(RefundStatus::Failed, Refund::query()->sole()->status);
        $this->assertStringContainsString('refund failed', $order->notes()->sole()->body);
    }

    public function test_refunds_of_other_payments_are_ignored(): void
    {
        $this->stripeOrder();

        $this->refundEvent('refund.created', 're_1', 100, 'succeeded', 'evt_1', 'pi_other')->assertNoContent();

        $this->assertSame(0, Refund::query()->count());
        $this->assertNull(StripeEvent::query()->sole()->order_id);
    }

    public function test_staff_record_sham_cash_refunds_up_to_the_paid_amount(): void
    {
        $order = $this->shamCashOrder(PaymentStatus::Paid);
        $staff = $this->actingAsStaff(['orders' => 'update_status']);

        $this->recordRefund($order, 10000)
            ->assertCreated()
            ->assertJsonPath('data.payment_status', 'partially_refunded')
            ->assertJsonPath('data.refundable', 26725)
            ->assertJsonPath('data.refunds.0.user.id', $staff->id);
        $this->recordRefund($order, 26726)
            ->assertUnprocessable()
            ->assertJsonPath('code', 'refund_exceeds_payment')
            ->assertJsonPath('refundable', 26725);
        $this->recordRefund($order, 26725)->assertCreated()->assertJsonPath('data.payment_status', 'refunded');

        $this->assertDatabaseHas('audit_logs', ['action' => 'refund.recorded', 'user_id' => $staff->id]);
    }

    public function test_refunds_that_cannot_be_recorded_by_hand(): void
    {
        $stripeOrder = $this->stripeOrder();
        $unpaidOrder = $this->shamCashOrder(PaymentStatus::Unpaid);

        $this->actingAsStaff(['orders' => 'view']);
        $this->recordRefund($unpaidOrder, 100)->assertForbidden();

        $this->actingAsStaff(['orders' => 'update_status']);
        $this->recordRefund($stripeOrder, 100)->assertConflict()->assertJsonPath('code', 'refund_in_stripe');
        $this->recordRefund($unpaidOrder, 100)->assertUnprocessable()->assertJsonPath('code', 'refund_exceeds_payment');
        $this->recordRefund($unpaidOrder, 0)->assertUnprocessable()->assertJsonValidationErrors('amount');

        $this->assertSame(0, Refund::query()->count());
    }

    private function stripeOrder(): Order
    {
        $order = Order::factory()->create(['status' => OrderStatus::Delivered, 'payment_status' => PaymentStatus::Paid]);
        Payment::factory()->for($order)->create(['status' => PaymentStatus::Paid, 'stripe_payment_intent_id' => 'pi_1', 'paid_at' => now()]);

        return $order->refresh();
    }

    private function shamCashOrder(PaymentStatus $paymentStatus): Order
    {
        $order = Order::factory()->shamCash()->for(Market::factory()->syria())->create(['status' => OrderStatus::Confirmed, 'payment_status' => $paymentStatus]);
        Payment::factory()->for($order)->create(['method' => PaymentMethod::ShamCash, 'status' => $paymentStatus]);

        return $order->refresh();
    }

    private function refundEvent(string $type, string $refundId, int $amount, string $status, string $eventId, string $paymentIntentId = 'pi_1'): TestResponse
    {
        return $this->sendStripeEvent($type, [
            'id' => $refundId,
            'object' => 'refund',
            'amount' => $amount,
            'currency' => 'aed',
            'payment_intent' => $paymentIntentId,
            'reason' => 'requested_by_customer',
            'status' => $status,
        ], $eventId);
    }

    private function recordRefund(Order $order, int $amount): TestResponse
    {
        return $this->postJson(route('v1.admin.orders.refunds.store', $order), ['amount' => $amount, 'reason' => 'Returned ring']);
    }
}
