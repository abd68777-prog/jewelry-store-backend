<?php

namespace Tests\Feature;

use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Models\Address;
use App\Models\Cart;
use App\Models\Coupon;
use App\Models\Currency;
use App\Models\Market;
use App\Models\OptionValue;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Region;
use App\Models\StockLevel;
use App\Models\StripeEvent;
use App\Models\User;
use App\Services\StoreSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\FakesStripe;
use Tests\TestCase;

/**
 * Paying with Stripe (UC-03, FR-PAY-01..09, BR-12): the payment page, the webhook and orders nobody paid.
 */
class StripePaymentTest extends TestCase
{
    use FakesStripe, RefreshDatabase;

    private const COMPLETED = 'checkout.session.completed';

    private const EXPIRED = 'checkout.session.expired';

    private Market $gcc;

    private User $customer;

    private ProductVariant $variant;

    private Cart $cart;

    private Address $address;

    protected function setUp(): void
    {
        parent::setUp();

        $this->fakeStripe();
        $this->gcc = Market::factory()->create();
        $region = Region::factory()->for($this->gcc)->for(Currency::factory()->aed())->create(['code' => 'AE', 'shipping_fee_cents' => 1000]);
        $this->customer = $this->actingAsCustomer();
        $this->address = Address::factory()->for($this->customer)->for($region)->create();

        $product = Product::factory()->published()->create(['price_cents' => 10000, 'name_en' => 'Gold ring']);
        $product->markets()->attach($this->gcc);
        $this->variant = ProductVariant::factory()->for($product)->create(['metal_id' => OptionValue::factory()->create(['name_en' => 'Gold'])->id]);
        StockLevel::factory()->for($this->variant, 'variant')->for($this->gcc)->create(['quantity' => 5]);
        $this->cart = Cart::factory()->for($this->customer)->for($this->gcc)->create();
        $this->cart->items()->create(['product_variant_id' => $this->variant->id, 'quantity' => 2]);
    }

    public function test_an_order_gets_a_payment_page_in_its_own_currency(): void
    {
        $this->place()->assertCreated()->assertJsonPath('data.payment_url', 'https://checkout.stripe.test/cs_test_1');

        $order = Order::sole();
        [$sent] = $this->stripe->sent('/v1/checkout/sessions');

        $this->assertSame(['en', $order->number, $this->customer->email], [$sent['locale'], $sent['client_reference_id'], $sent['customer_email']]);
        $this->assertSame([2, 'aed', 36725, 'Gold ring', 'Gold'], [
            $sent['line_items'][0]['quantity'],
            $sent['line_items'][0]['price_data']['currency'],
            $sent['line_items'][0]['price_data']['unit_amount'],
            $sent['line_items'][0]['price_data']['product_data']['name'],
            $sent['line_items'][0]['price_data']['product_data']['description'],
        ]);
        $this->assertStringEndsWith($order->number, $sent['success_url']);
        $this->assertArrayNotHasKey('payment_method_types', $sent);
        $this->assertSame($order->total, $this->stripe->sessions['cs_test_1']['amount_total']);
        $this->assertSame($this->stripe->sessions['cs_test_1']['expires_at'], $order->expires_at->getTimestamp());
    }

    public function test_the_discount_is_taken_off_the_stripe_total(): void
    {
        $this->cart->coupon()->associate(Coupon::factory()->create(['type' => 'percentage', 'value' => 10]))->save();

        $this->place(total: 69778)->assertCreated();

        $this->assertSame([7345], array_column($this->stripe->sent('/v1/coupons'), 'amount_off'));
        $this->assertSame(69778, $this->stripe->sessions['cs_test_1']['amount_total']);
    }

    public function test_the_keys_of_the_dashboard_settings_are_used_first(): void
    {
        config(['services.stripe.secret' => null]);
        $this->place($key = (string) Str::uuid())->assertServiceUnavailable()->assertJsonPath('code', 'payment_unavailable');

        app(StoreSettings::class)->update(['stripe.secret_key' => 'sk_test_settings']);
        $this->place($key)->assertOk()->assertJsonPath('data.payment_url', 'https://checkout.stripe.test/cs_test_1');
    }

    public function test_retrying_after_a_stripe_failure_opens_the_page_of_the_same_order(): void
    {
        $key = (string) Str::uuid();
        $this->stripe->isDown = true;
        $this->place($key)->assertServiceUnavailable()->assertJsonPath('code', 'payment_unavailable');

        $this->stripe->isDown = false;
        $this->place($key)->assertOk()->assertJsonPath('data.payment_url', 'https://checkout.stripe.test/cs_test_1');
        $this->place($key)->assertOk()->assertJsonPath('data.payment_url', 'https://checkout.stripe.test/cs_test_1');

        $this->assertSame(1, Order::count());
        $this->assertCount(1, $this->stripe->sessions);
    }

    public function test_a_paid_session_confirms_the_order_once(): void
    {
        $this->place()->assertCreated();
        $this->cart->items()->sole()->update(['quantity' => 3]);
        $session = $this->stripe->pay('cs_test_1');

        $this->sendStripeEvent(self::COMPLETED, $session)->assertNoContent();
        $this->sendStripeEvent(self::COMPLETED, $session)->assertNoContent();
        $this->sendStripeEvent('checkout.session.async_payment_succeeded', $session, 'evt_2')->assertNoContent();

        $order = Order::sole();
        $this->assertSame([OrderStatus::Confirmed, PaymentStatus::Paid], [$order->status, $order->payment_status]);
        $this->assertSame('pi_cs_test_1', $order->payments()->sole()->stripe_payment_intent_id);
        $this->assertStock(3, 0);
        $this->assertSame(1, $this->cart->items()->sole()->quantity, 'The piece added during the payment must stay in the cart.');
        $this->assertSame(2, StripeEvent::count());
    }

    public function test_an_event_with_a_wrong_signature_changes_nothing(): void
    {
        $this->place()->assertCreated();

        $this->sendStripeEvent(self::COMPLETED, $this->stripe->pay('cs_test_1'), secret: 'whsec_other')
            ->assertBadRequest()
            ->assertJsonPath('code', 'invalid_signature');

        config(['services.stripe.webhook_secret' => null]);
        $this->sendStripeEvent(self::COMPLETED, $this->stripe->pay('cs_test_1'), secret: '')->assertBadRequest();

        $this->assertSame(OrderStatus::PendingPayment, Order::sole()->status);
    }

    public function test_a_different_amount_is_recorded_but_does_not_confirm_the_order(): void
    {
        $this->place()->assertCreated();

        $this->sendStripeEvent(self::COMPLETED, ['amount_total' => 100] + $this->stripe->pay('cs_test_1'))->assertNoContent();

        $order = Order::sole();
        $this->assertSame([OrderStatus::PendingPayment, PaymentStatus::Paid], [$order->status, $order->payment_status]);
        $this->assertSame(100, $order->payments()->sole()->amount);
        $this->assertSame(1, $order->notes()->count());
    }

    public function test_an_expired_session_cancels_the_order_and_keeps_the_cart(): void
    {
        $this->place()->assertCreated();

        $this->sendStripeEvent(self::EXPIRED, ['status' => 'expired'] + $this->stripe->sessions['cs_test_1'])->assertNoContent();

        $this->assertSame(OrderStatus::Cancelled, Order::sole()->status);
        $this->assertStock(5, 0);
        $this->assertSame(2, $this->cart->items()->sole()->quantity);
    }

    public function test_a_delayed_payment_waits_then_fails_or_succeeds(): void
    {
        $this->place()->assertCreated();
        $session = $this->stripe->pay('cs_test_1', 'unpaid');

        $this->sendStripeEvent(self::COMPLETED, $session)->assertNoContent();
        $this->assertSame([OrderStatus::PendingPayment, null], [Order::sole()->status, Order::sole()->expires_at]);

        $this->sendStripeEvent('checkout.session.async_payment_failed', $session, 'evt_2')->assertNoContent();
        $this->assertSame([OrderStatus::Cancelled, PaymentStatus::Failed], [Order::sole()->status, Order::sole()->payment_status]);
        $this->assertStock(5, 0);
    }

    public function test_money_for_a_cancelled_order_is_recorded_with_a_note(): void
    {
        $this->place()->assertCreated();
        $open = $this->stripe->sessions['cs_test_1'];
        $this->sendStripeEvent(self::EXPIRED, $open);

        $this->sendStripeEvent(self::COMPLETED, $this->stripe->pay('cs_test_1'), 'evt_2')->assertNoContent();

        $order = Order::sole();
        $this->assertSame([OrderStatus::Cancelled, PaymentStatus::Paid, 1], [$order->status, $order->payment_status, $order->notes()->count()]);
        $this->assertStock(5, 0);
    }

    public function test_a_new_order_closes_the_previous_payment_page(): void
    {
        $this->place()->assertCreated();
        $this->place()->assertCreated()->assertJsonPath('data.payment_url', 'https://checkout.stripe.test/cs_test_2');

        $this->assertSame(['expired', 'open'], array_column($this->stripe->sessions, 'status'));
        $this->assertSame([OrderStatus::Cancelled, OrderStatus::PendingPayment], Order::query()->orderBy('id')->pluck('status')->all());
        $this->assertStock(5, 2);
    }

    public function test_a_new_order_is_refused_when_the_previous_one_was_just_paid(): void
    {
        $this->place()->assertCreated();
        $this->stripe->pay('cs_test_1');

        $this->place()->assertConflict()->assertJsonPath('code', 'payment_processing')->assertJsonPath('number', Order::sole()->number);

        $this->assertSame(OrderStatus::Confirmed, Order::sole()->status);
    }

    public function test_overdue_orders_are_cancelled_only_after_asking_stripe(): void
    {
        $this->place()->assertCreated();
        $this->artisan('orders:cancel-unpaid')->assertSuccessful();
        $this->assertSame(OrderStatus::PendingPayment, Order::sole()->status);

        $this->travel(34)->minutes();
        $this->stripe->isDown = true;
        $this->artisan('orders:cancel-unpaid')->assertSuccessful();
        $this->assertSame(OrderStatus::PendingPayment, Order::sole()->status);

        $this->stripe->isDown = false;
        $this->artisan('orders:cancel-unpaid')->assertSuccessful();
        $this->assertSame(OrderStatus::Cancelled, Order::sole()->status);
        $this->assertStock(5, 0);
    }

    public function test_an_overdue_order_that_was_paid_is_confirmed_without_the_webhook(): void
    {
        $this->place()->assertCreated();
        $this->stripe->pay('cs_test_1');

        $this->travel(34)->minutes();
        $this->artisan('orders:cancel-unpaid')->assertSuccessful();

        $this->assertSame(OrderStatus::Confirmed, Order::sole()->status);
        $this->assertStock(3, 0);
    }

    private function place(?string $key = null, int $total = 77123): TestResponse
    {
        return $this->withToken('token')->postJson(
            route('v1.store.checkout.store'),
            ['address_id' => $this->address->id, 'accept_terms' => true, 'expected_total' => $total],
            ['Idempotency-Key' => $key ?? (string) Str::uuid(), 'Accept-Language' => 'en'],
        );
    }

    private function assertStock(int $quantity, int $reserved): void
    {
        $level = StockLevel::sole();

        $this->assertSame([$quantity, $reserved], [$level->quantity, $level->reserved]);
    }
}
