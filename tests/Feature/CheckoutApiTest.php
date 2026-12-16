<?php

namespace Tests\Feature;

use App\Enums\OrderStatus;
use App\Enums\StockState;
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
use App\Models\User;
use App\Services\Orders\OrderStateMachine;
use App\Services\StoreSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\FakesStripe;
use Tests\TestCase;

/**
 * Placing orders (UC-03, UC-04, FR-CHK-01..08, BR-02, BR-04, BR-07, BR-22).
 */
class CheckoutApiTest extends TestCase
{
    use FakesStripe, RefreshDatabase;

    private Market $gcc;

    private Market $syria;

    private Region $emirates;

    private Region $damascus;

    private User $customer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->gcc = Market::factory()->create();
        $this->syria = Market::factory()->syria()->create();
        $this->emirates = Region::factory()->for($this->gcc)->for(Currency::factory()->aed())->create(['code' => 'AE', 'shipping_fee_cents' => 1000]);
        $this->damascus = Region::factory()->for($this->syria)->for(Currency::factory()->syp())->create(['code' => 'SY-DI', 'shipping_fee_cents' => 500]);
        $this->customer = $this->actingAsCustomer();
        $this->fakeStripe();
    }

    public function test_a_gulf_order_freezes_prices_holds_stock_and_keeps_the_cart(): void
    {
        $variant = $this->cartWith($this->gcc, stock: 5, quantity: 2);

        $response = $this->place($this->gcc, ['expected_total' => 77123])
            ->assertCreated()
            ->assertJsonPath('data.status', 'pending_payment')
            ->assertJsonPath('data.currency.code', 'AED')
            ->assertJsonPath('data.summary', ['subtotal' => 73450, 'discount' => 0, 'shipping' => 3673, 'total' => 77123])
            ->assertJsonPath('data.items.0.unit_price', 36725)
            ->assertJsonPath('data.address.city', 'Dubai');

        $variant->product->update(['price_cents' => 99900, 'name_en' => 'Renamed']);
        $order = Order::where('number', $response->json('data.number'))->sole();

        $this->assertSame([21000, 20000, 1000], [$order->total_usd_cents, $order->subtotal_usd_cents, $order->shipping_usd_cents]);
        $this->assertSame(10000, $order->items->sole()->unit_price_usd_cents);
        $this->assertNotSame('Renamed', $order->items->sole()->name_en);
        $this->assertEqualsWithDelta(31, now()->diffInMinutes($order->expires_at), 1);
        $this->assertStock($variant, $this->gcc, 5, 2);
        $this->assertSame(1, Cart::sole()->items()->count());
        $this->assertSame(OrderStatus::PendingPayment, $order->statusLogs->sole()->to_status);
    }

    public function test_a_syrian_order_empties_the_cart_and_holds_nothing_before_the_receipt(): void
    {
        app(StoreSettings::class)->update(['sham_cash.account_number' => '1234567890']);
        $variant = $this->cartWith($this->syria, stock: 3, quantity: 1);
        $total = $this->quotedTotal($this->syria);

        $this->place($this->syria, ['expected_total' => $total])
            ->assertCreated()
            ->assertJsonPath('data.payment_method', 'sham_cash')
            ->assertJsonPath('data.currency.code', 'SYP');

        $order = Order::sole();
        $this->assertSame(StockState::None, $order->stock_state);
        $this->assertEqualsWithDelta(48, now()->diffInHours($order->expires_at), 1);
        $this->assertStock($variant, $this->syria, 3, 0);
        $this->assertSame(0, Cart::sole()->items()->count());
    }

    public function test_a_syrian_order_is_refused_until_the_store_sets_its_account(): void
    {
        $this->cartWith($this->syria, stock: 3, quantity: 1);

        $this->place($this->syria, ['expected_total' => $this->quotedTotal($this->syria)])
            ->assertServiceUnavailable()
            ->assertJsonPath('code', 'payment_unavailable');

        $this->assertSame(0, Order::count());
        $this->assertSame(1, Cart::sole()->items()->count());
    }

    public function test_the_same_idempotency_key_returns_the_same_order(): void
    {
        $variant = $this->cartWith($this->gcc, stock: 5, quantity: 2);
        $key = (string) Str::uuid();

        $number = $this->place($this->gcc, ['expected_total' => 77123], $key)->assertCreated()->json('data.number');
        $this->place($this->gcc, ['expected_total' => 77123], $key)->assertOk()->assertJsonPath('data.number', $number);

        $this->assertSame(1, Order::count());
        $this->assertStock($variant, $this->gcc, 5, 2);
    }

    public function test_keys_of_different_customers_do_not_clash(): void
    {
        $key = (string) Str::uuid();
        $this->cartWith($this->gcc, stock: 5, quantity: 2);
        $this->place($this->gcc, ['expected_total' => 77123], $key)->assertCreated();

        $this->customer = $this->actingAsCustomer();
        $this->cartWith($this->gcc, stock: 5, quantity: 2);
        $this->place($this->gcc, ['expected_total' => 77123], $key)->assertCreated();

        $this->assertSame(2, Order::count());
    }

    public function test_an_order_needs_an_idempotency_key(): void
    {
        $this->cartWith($this->gcc, stock: 5, quantity: 2);

        $this->place($this->gcc, ['expected_total' => 77123], '')->assertBadRequest()->assertJsonPath('code', 'idempotency_key_required');
    }

    public function test_ordering_again_replaces_the_unpaid_order_and_can_reuse_the_last_pieces(): void
    {
        $variant = $this->cartWith($this->gcc, stock: 2, quantity: 2);
        $this->place($this->gcc, ['expected_total' => 77123])->assertCreated();
        $first = Order::sole();

        $this->getJson(route('v1.store.cart.show'))->assertOk()->assertJsonPath('data.item_count', 2)->assertJsonPath('meta.notices', []);
        $this->place($this->gcc, ['expected_total' => 77123])->assertCreated();

        $this->assertSame(OrderStatus::Cancelled, $first->refresh()->status);
        $this->assertSame(2, Order::count());
        $this->assertStock($variant, $this->gcc, 2, 2);
    }

    public function test_pieces_held_by_another_customer_stop_the_order(): void
    {
        $variant = $this->cartWith($this->gcc, stock: 2, quantity: 2);
        $this->place($this->gcc, ['expected_total' => 77123])->assertCreated();

        $this->customer = $this->actingAsCustomer();
        Cart::factory()->for($this->customer)->for($this->gcc)->create()->items()->create(['product_variant_id' => $variant->id, 'quantity' => 1]);

        $this->place($this->gcc, ['expected_total' => 40398])
            ->assertConflict()
            ->assertJsonPath('code', 'cart_changed')
            ->assertJsonPath('notices.0.type', 'removed');

        $this->assertSame(1, Order::count());
    }

    public function test_a_changed_price_stops_the_order_and_returns_the_new_total(): void
    {
        $variant = $this->cartWith($this->gcc, stock: 5, quantity: 2);
        $variant->product->update(['price_cents' => 20000]);

        $this->place($this->gcc, ['expected_total' => 77123])
            ->assertConflict()
            ->assertJsonPath('code', 'total_changed')
            ->assertJsonPath('total', 150573);

        $this->assertSame(0, Order::count());
    }

    public function test_a_coupon_is_stored_and_one_that_expired_is_refused(): void
    {
        $this->cartWith($this->gcc, stock: 5, quantity: 2);
        $coupon = Coupon::factory()->create(['type' => 'percentage', 'value' => 10]);
        Cart::sole()->coupon()->associate($coupon)->save();

        $this->place($this->gcc, ['expected_total' => 69778])->assertCreated()->assertJsonPath('data.coupon_code', $coupon->code);
        $this->assertSame([2000, $coupon->id], [Order::sole()->discount_usd_cents, Order::sole()->coupon_id]);

        $coupon->update(['ends_at' => now()->subMinute()]);
        $this->place($this->gcc, ['expected_total' => 69778])->assertUnprocessable()->assertJsonPath('code', 'coupon_expired');
    }

    public function test_a_new_address_is_validated_and_saved_only_on_request(): void
    {
        $this->cartWith($this->gcc, stock: 5, quantity: 2);
        $address = ['region' => 'ae', 'recipient_name' => 'Layla', 'phone' => '0501234567', 'city' => 'Dubai', 'area' => 'Marina', 'street' => 'Street 1'];

        $this->place($this->gcc, ['address_id' => null, 'address' => [...$address, 'street' => null], 'expected_total' => 77123])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('address.street');

        $this->place($this->gcc, ['address_id' => null, 'address' => $address, 'expected_total' => 77123])
            ->assertCreated()
            ->assertJsonPath('data.address.phone', '+971501234567');
        $this->assertSame(0, $this->customer->addresses()->count());

        $this->place($this->gcc, ['address_id' => null, 'address' => $address, 'save_address' => true, 'expected_total' => 77123])->assertCreated();
        $this->assertTrue($this->customer->addresses()->sole()->is_default);
    }

    public function test_the_address_must_belong_to_the_customer_and_the_market(): void
    {
        $this->cartWith($this->gcc, stock: 5, quantity: 2);
        $someoneElse = Address::factory()->for($this->emirates)->create();
        $syrian = Address::factory()->for($this->customer)->for($this->damascus)->create();

        $this->place($this->gcc, ['address_id' => $someoneElse->id, 'expected_total' => 77123])->assertNotFound();
        $this->place($this->gcc, ['address_id' => $syrian->id, 'expected_total' => 77123])->assertUnprocessable()->assertJsonPath('code', 'region_not_served');
        $this->assertSame(0, Order::count());
    }

    public function test_terms_a_verified_email_and_items_are_required(): void
    {
        $this->place($this->gcc, ['expected_total' => 0])->assertUnprocessable()->assertJsonPath('code', 'cart_empty');

        $this->cartWith($this->gcc, stock: 5, quantity: 2);
        $this->place($this->gcc, ['accept_terms' => false, 'expected_total' => 77123])->assertJsonValidationErrors('accept_terms');

        $this->customer->update(['email_verified_at' => null]);
        $this->place($this->gcc, ['expected_total' => 77123])->assertForbidden()->assertJsonPath('code', 'email_not_verified');
    }

    public function test_a_guest_cannot_order(): void
    {
        $this->app['auth']->forgetGuards();

        $this->postJson(route('v1.store.checkout.store'))->assertUnauthorized();
    }

    public function test_the_cart_frees_the_held_pieces_after_the_unpaid_order_is_cancelled(): void
    {
        $variant = $this->cartWith($this->gcc, stock: 2, quantity: 2);
        $this->place($this->gcc, ['expected_total' => 77123])->assertCreated();

        app(OrderStateMachine::class)->transition(Order::sole(), OrderStatus::Cancelled);

        $this->assertStock($variant, $this->gcc, 2, 0);
        $this->getJson(route('v1.store.cart.show'))->assertJsonPath('data.items.0.available', 2);
    }

    private function cartWith(Market $market, int $stock, int $quantity): ProductVariant
    {
        $product = Product::factory()->published()->create(['price_cents' => 10000]);
        $product->markets()->attach($market);
        $variant = ProductVariant::factory()->for($product)->create(['metal_id' => OptionValue::factory()->create()->id]);
        StockLevel::factory()->for($variant, 'variant')->for($market)->create(['quantity' => $stock]);
        Cart::factory()->for($this->customer)->for($market)->create()->items()->create(['product_variant_id' => $variant->id, 'quantity' => $quantity]);

        return $variant;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function place(Market $market, array $data, ?string $key = null): TestResponse
    {
        $region = $market->is($this->gcc) ? $this->emirates : $this->damascus;
        $address = $this->customer->addresses()->where('market_id', $market->id)->first();

        if (! array_key_exists('address_id', $data)) {
            $address ??= Address::factory()->for($this->customer)->for($region)->create(['city' => 'Dubai']);
            $data['address_id'] = $address->id;
        }

        return $this->withToken('token')->postJson(
            route('v1.store.checkout.store'),
            array_filter(['accept_terms' => true, ...$data], fn (mixed $value): bool => $value !== null),
            ['X-Market' => $market->code->value, 'Idempotency-Key' => $key ?? (string) Str::uuid()],
        );
    }

    private function quotedTotal(Market $market): int
    {
        return $this->withToken('token')
            ->postJson(route('v1.store.checkout.quote'), ['region' => 'SY-DI'], ['X-Market' => $market->code->value])
            ->assertOk()
            ->json('data.summary.total');
    }

    private function assertStock(ProductVariant $variant, Market $market, int $quantity, int $reserved): void
    {
        $level = StockLevel::where('product_variant_id', $variant->id)->where('market_id', $market->id)->sole();

        $this->assertSame([$quantity, $reserved], [$level->quantity, $level->reserved]);
    }
}
