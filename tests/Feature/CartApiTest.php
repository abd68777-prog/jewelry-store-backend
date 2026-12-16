<?php

namespace Tests\Feature;

use App\Models\Cart;
use App\Models\Coupon;
use App\Models\CouponRedemption;
use App\Models\Currency;
use App\Models\Market;
use App\Models\OptionValue;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Region;
use App\Models\StockLevel;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Cart, wholesale eligibility, coupons and the checkout quote (FR-CART-01..06, FR-MKT-04, FR-WHS-09..10,
 * FR-DSC-01..04, TS-03, TS-14, TS-15, TS-23).
 */
class CartApiTest extends TestCase
{
    use RefreshDatabase;

    private const SIGNED_IN = ['Authorization' => 'Bearer token'];

    private Market $gcc;

    private Market $syria;

    protected function setUp(): void
    {
        parent::setUp();

        $this->gcc = Market::factory()->create(['free_shipping_threshold_cents' => 50000]);
        $this->syria = Market::factory()->syria()->create();
        Region::factory()->for($this->gcc)->for(Currency::factory()->aed())->create(['code' => 'AE', 'sort_order' => 0, 'shipping_fee_cents' => 1000]);
        Region::factory()->for($this->gcc)->for(Currency::factory()->kwd())->create(['code' => 'KW', 'sort_order' => 1, 'shipping_fee_cents' => 1500]);
        Region::factory()->for($this->syria)->for(Currency::factory()->syp())->create(['code' => 'SY-DI', 'shipping_fee_cents' => 500]);
    }

    public function test_a_guest_cart_is_created_with_a_token_and_merges_the_same_variant(): void
    {
        $variant = $this->variant(['GCC' => 5]);

        $token = $this->addItem($variant, 1)
            ->assertOk()
            ->assertJsonPath('data.item_count', 1)
            ->assertJsonPath('data.currency.code', 'AED')
            ->assertJsonPath('data.items.0.unit_price', 36725)
            ->json('data.token');

        $this->assertTrue(Str::isUuid($token));

        $this->addItem($variant, 2, $token)
            ->assertJsonCount(1, 'data.items')
            ->assertJsonPath('data.items.0.quantity', 3)
            ->assertJsonPath('data.items.0.available', 5)
            ->assertJsonPath('data.summary.subtotal', 110175)
            ->assertJsonPath('data.summary.shipping', null)
            ->assertJsonPath('data.summary.total', 110175);
    }

    public function test_quantities_above_the_available_stock_are_refused_with_the_maximum(): void
    {
        $variant = $this->variant(['GCC' => 2]);
        $token = $this->addItem($variant, 1)->json('data.token');

        $this->addItem($variant, 2, $token)
            ->assertUnprocessable()
            ->assertJsonPath('code', 'quantity_unavailable')
            ->assertJsonPath('available', 2)
            ->assertJsonPath('in_cart', 1);

        $this->addItem($this->variant(['GCC' => 0]), 1, $token)
            ->assertUnprocessable()
            ->assertJsonPath('code', 'out_of_stock');
    }

    public function test_an_item_hidden_in_the_market_cannot_be_added(): void
    {
        $this->addItem($this->variant(['SY' => 3]), 1)
            ->assertUnprocessable()
            ->assertJsonPath('code', 'variant_unavailable');
    }

    public function test_lines_are_updated_and_removed_only_through_their_own_cart(): void
    {
        $response = $this->addItem($this->variant(['GCC' => 5]), 1);
        $headers = ['X-Cart-Token' => $response->json('data.token')];
        $itemId = $response->json('data.items.0.id');

        $this->patchJson(route('v1.store.cart.items.update', $itemId), ['quantity' => 4], $headers)
            ->assertOk()
            ->assertJsonPath('data.items.0.quantity', 4);

        $this->patchJson(route('v1.store.cart.items.update', $itemId), ['quantity' => 6], $headers)
            ->assertJsonPath('code', 'quantity_unavailable');

        $otherToken = $this->addItem($this->variant(['GCC' => 1]), 1)->json('data.token');
        $this->deleteJson(route('v1.store.cart.items.destroy', $itemId), [], ['X-Cart-Token' => $otherToken])->assertNotFound();

        $this->deleteJson(route('v1.store.cart.items.destroy', $itemId), [], $headers)
            ->assertOk()
            ->assertJsonCount(0, 'data.items');
    }

    public function test_opening_the_cart_matches_it_with_current_stock(): void
    {
        $reduced = $this->variant(['GCC' => 5]);
        $soldOut = $this->variant(['GCC' => 2]);
        $token = $this->addItem($reduced, 4)->json('data.token');
        $this->addItem($soldOut, 2, $token);

        StockLevel::where('product_variant_id', $reduced->id)->update(['quantity' => 2]);
        StockLevel::where('product_variant_id', $soldOut->id)->update(['quantity' => 0]);

        $this->getJson(route('v1.store.cart.show'), ['X-Cart-Token' => $token])
            ->assertOk()
            ->assertJsonCount(1, 'data.items')
            ->assertJsonPath('data.items.0.quantity', 2)
            ->assertJsonPath('meta.notices', [
                ['type' => 'reduced', 'variant_id' => $reduced->id, 'sku' => $reduced->sku, 'from' => 4, 'to' => 2],
                ['type' => 'removed', 'reason' => 'out_of_stock', 'variant_id' => $soldOut->id, 'sku' => $soldOut->sku],
            ]);
    }

    public function test_switching_market_removes_lines_unavailable_there(): void
    {
        $everywhere = $this->variant(['GCC' => 3, 'SY' => 3]);
        $token = $this->addItem($everywhere, 1)->json('data.token');
        $this->addItem($this->variant(['GCC' => 3]), 1, $token);

        $this->getJson(route('v1.store.cart.show'), ['X-Cart-Token' => $token, 'X-Market' => 'SY'])
            ->assertOk()
            ->assertJsonPath('data.market', 'SY')
            ->assertJsonPath('data.currency.code', 'SYP')
            ->assertJsonPath('data.items.*.variant_id', [$everywhere->id])
            ->assertJsonPath('meta.notices.0.type', 'market_changed')
            ->assertJsonPath('meta.notices.1.reason', 'unavailable');
    }

    public function test_signing_in_merges_the_guest_cart_into_the_account_cart(): void
    {
        $variant = $this->variant(['GCC' => 10]);
        $user = User::factory()->create();
        $accountCart = Cart::factory()->for($this->gcc)->create(['user_id' => $user->id]);
        $accountCart->items()->create(['product_variant_id' => $variant->id, 'quantity' => 2]);

        $token = $this->addItem($variant, 3)->json('data.token');
        $this->addItem($this->variant(['GCC' => 10]), 1, $token);

        $this->actingAs($user, 'clerk');
        $this->getJson(route('v1.store.cart.show'), ['X-Cart-Token' => $token, ...self::SIGNED_IN])
            ->assertOk()
            ->assertJsonPath('data.token', null)
            ->assertJsonPath('data.items.*.quantity', [5, 1])
            ->assertJsonPath('meta.notices.0.type', 'merged');

        $this->assertSame(1, Cart::count());
    }

    public function test_a_guest_cart_is_adopted_when_the_account_has_none(): void
    {
        $token = $this->addItem($this->variant(['GCC' => 1]), 1)->json('data.token');
        $user = User::factory()->create();

        $this->actingAs($user, 'clerk');
        $this->getJson(route('v1.store.cart.show'), ['X-Cart-Token' => $token, ...self::SIGNED_IN])
            ->assertJsonCount(1, 'data.items');

        $this->assertSame($user->id, Cart::sole()->user_id);

        // Once attached to the account, the old guest token no longer opens the cart.
        $this->app['auth']->forgetGuards();
        $this->getJson(route('v1.store.cart.show'), ['X-Cart-Token' => $token])->assertJsonCount(0, 'data.items');
    }

    public function test_traders_get_wholesale_prices_once_all_variants_of_a_product_reach_the_minimum(): void
    {
        $product = $this->product(['wholesale_price_cents' => 7000, 'wholesale_min_quantity' => 6]);
        $gold = $this->variant(['GCC' => 10], $product);
        $silver = $this->variant(['GCC' => 10], $product);
        $plain = $this->variant(['GCC' => 10]);
        $this->actingAs(User::factory()->trader()->create(), 'clerk');

        $this->addItem($gold, 3, headers: self::SIGNED_IN);
        $this->addItem($plain, 6, headers: self::SIGNED_IN);
        $this->addItem($silver, 2, headers: self::SIGNED_IN)
            ->assertJsonPath('data.items.0.price_type', 'retail')
            ->assertJsonPath('data.items.0.wholesale_hint', ['min_quantity' => 6, 'missing_quantity' => 1])
            ->assertJsonPath('data.items.1.wholesale_hint', null);

        $this->addItem($silver, 1, headers: self::SIGNED_IN)
            ->assertJsonPath('data.items.0.price_type', 'wholesale')
            ->assertJsonPath('data.items.0.unit_price', 25708)
            ->assertJsonPath('data.items.1.price_type', 'retail')
            ->assertJsonPath('data.items.2.price_type', 'wholesale');
    }

    public function test_retail_customers_never_get_wholesale_prices(): void
    {
        $variant = $this->variant(['GCC' => 10], $this->product(['wholesale_price_cents' => 7000, 'wholesale_min_quantity' => 2]));
        $this->actingAsCustomer();

        $this->addItem($variant, 5, headers: self::SIGNED_IN)
            ->assertJsonPath('data.items.0.price_type', 'retail')
            ->assertJsonPath('data.items.0.wholesale_hint', null);
    }

    public function test_a_percentage_coupon_discounts_the_items_subtotal(): void
    {
        Coupon::factory()->create(['code' => 'SAVE10', 'value' => 10]);
        $token = $this->addItem($this->variant(['GCC' => 5]), 1)->json('data.token');

        $this->applyCoupon(' save10 ', ['X-Cart-Token' => $token])
            ->assertOk()
            ->assertJsonPath('data.coupon.code', 'SAVE10')
            ->assertJsonPath('data.summary.discount', 3673)
            ->assertJsonPath('data.summary.total', 33052);

        $this->deleteJson(route('v1.store.cart.coupon.destroy'), [], ['X-Cart-Token' => $token])
            ->assertJsonPath('data.coupon', null)
            ->assertJsonPath('data.summary.discount', 0);
    }

    public function test_kwd_discounts_keep_the_third_decimal_at_zero(): void
    {
        Coupon::factory()->create(['code' => 'KW15', 'value' => 15]);
        $variant = $this->variant(['GCC' => 5], $this->product(['price_cents' => 1234]));
        $token = $this->addItem($variant, 1, headers: ['X-Region' => 'KW'])->json('data.token');

        $this->applyCoupon('KW15', ['X-Cart-Token' => $token, 'X-Region' => 'KW'])
            ->assertOk()
            ->assertJsonPath('data.summary.subtotal', 3790)
            ->assertJsonPath('data.summary.discount', 570);
    }

    public function test_invalid_coupons_are_refused_with_their_reason(): void
    {
        $token = $this->addItem($this->variant(['GCC' => 5]), 1)->json('data.token');
        Coupon::factory()->create(['code' => 'OFF', 'is_active' => false]);
        Coupon::factory()->create(['code' => 'SOON', 'starts_at' => now()->addDay()]);
        Coupon::factory()->create(['code' => 'OLD', 'ends_at' => now()->subDay()]);
        Coupon::factory()->create(['code' => 'SYONLY', 'market_id' => $this->syria->id]);
        Coupon::factory()->create(['code' => 'USEDUP', 'usage_limit' => 5])->forceFill(['used_count' => 5])->save();
        Coupon::factory()->create(['code' => 'BIGBASKET', 'min_subtotal_cents' => 20000]);
        Coupon::factory()->create(['code' => 'ONCE', 'per_customer_limit' => 1]);

        $reasons = [
            'NOPE' => 'coupon_not_found',
            'OFF' => 'coupon_inactive',
            'SOON' => 'coupon_not_started',
            'OLD' => 'coupon_expired',
            'SYONLY' => 'coupon_wrong_market',
            'USEDUP' => 'coupon_exhausted',
            'BIGBASKET' => 'coupon_min_subtotal',
            'ONCE' => 'coupon_requires_account',
        ];

        foreach ($reasons as $code => $reason) {
            $this->applyCoupon($code, ['X-Cart-Token' => $token])
                ->assertUnprocessable()
                ->assertJsonPath('code', $reason);
        }

        $this->assertNull(Cart::sole()->coupon_id);
    }

    public function test_a_customer_limit_counts_confirmed_redemptions(): void
    {
        $user = $this->actingAsCustomer();
        $coupon = Coupon::factory()->create(['code' => 'ONCE', 'per_customer_limit' => 1]);
        CouponRedemption::create(['coupon_id' => $coupon->id, 'user_id' => $user->id, 'discount_cents' => 100]);
        $this->addItem($this->variant(['GCC' => 5]), 1, headers: self::SIGNED_IN);

        $this->applyCoupon('ONCE', self::SIGNED_IN)->assertJsonPath('code', 'coupon_customer_limit');

        CouponRedemption::query()->update(['released_at' => now()]);
        $this->applyCoupon('ONCE', self::SIGNED_IN)->assertOk();
    }

    public function test_coupons_skip_wholesale_lines_unless_allowed(): void
    {
        $variant = $this->variant(['GCC' => 10], $this->product(['wholesale_price_cents' => 7000, 'wholesale_min_quantity' => 2]));
        Coupon::factory()->create(['code' => 'RETAIL']);
        Coupon::factory()->create(['code' => 'ALL', 'applies_to_wholesale' => true]);
        $this->actingAs(User::factory()->trader()->create(), 'clerk');
        $this->addItem($variant, 2, headers: self::SIGNED_IN);

        $this->applyCoupon('RETAIL', self::SIGNED_IN)->assertJsonPath('code', 'coupon_not_applicable');
        $this->applyCoupon('ALL', self::SIGNED_IN)
            ->assertOk()
            ->assertJsonPath('data.summary.discount', 5142);
    }

    public function test_a_category_coupon_discounts_only_lines_of_that_category(): void
    {
        $included = $this->variant(['GCC' => 5]);
        $coupon = Coupon::factory()->create(['code' => 'RINGS', 'value' => 10]);
        $coupon->categories()->attach($included->product->category_id);
        $token = $this->addItem($included, 1)->json('data.token');
        $this->addItem($this->variant(['GCC' => 5]), 1, $token);

        $this->applyCoupon('RINGS', ['X-Cart-Token' => $token])
            ->assertOk()
            ->assertJsonPath('data.summary.subtotal', 73450)
            ->assertJsonPath('data.summary.discount', 3673);
    }

    public function test_a_fixed_coupon_never_makes_the_total_negative(): void
    {
        Coupon::factory()->fixed(50000)->create(['code' => 'HUGE']);
        $token = $this->addItem($this->variant(['GCC' => 5]), 1)->json('data.token');

        $this->applyCoupon('HUGE', ['X-Cart-Token' => $token])
            ->assertJsonPath('data.summary.discount', 36725)
            ->assertJsonPath('data.summary.total', 0);
    }

    public function test_a_coupon_that_stops_being_valid_is_dropped_with_the_reason(): void
    {
        $coupon = Coupon::factory()->create(['code' => 'SAVE10']);
        $token = $this->addItem($this->variant(['GCC' => 5]), 1)->json('data.token');
        $this->applyCoupon('SAVE10', ['X-Cart-Token' => $token])->assertOk();

        $coupon->update(['is_active' => false]);

        $this->getJson(route('v1.store.cart.show'), ['X-Cart-Token' => $token])
            ->assertJsonPath('data.coupon', null)
            ->assertJsonPath('data.summary.discount', 0)
            ->assertJsonPath('meta.coupon_error.code', 'coupon_inactive');
        $this->assertNull(Cart::sole()->coupon_id);
    }

    public function test_the_quote_adds_shipping_in_the_destination_currency(): void
    {
        $token = $this->addItem($this->variant(['GCC' => 5]), 1)->json('data.token');

        $this->quote('ae', $token)
            ->assertOk()
            ->assertJsonPath('meta.region', 'AE')
            ->assertJsonPath('data.summary.shipping', 3673)
            ->assertJsonPath('data.summary.total', 40398)
            ->assertJsonPath('data.summary.free_shipping', ['threshold' => 183625, 'remaining' => 146900]);

        // 15 USD x 0.307 = 4.605 KWD, rounded to a third decimal of zero.
        $this->quote('KW', $token)
            ->assertJsonPath('data.currency.code', 'KWD')
            ->assertJsonPath('data.summary.shipping', 4610);

        $this->quote('SY-DI', $token)
            ->assertUnprocessable()
            ->assertJsonPath('code', 'region_not_served');
    }

    public function test_free_shipping_is_decided_by_the_subtotal_after_discount(): void
    {
        Coupon::factory()->create(['code' => 'SAVE10', 'value' => 10]);
        $token = $this->addItem($this->variant(['GCC' => 10], $this->product(['price_cents' => 26000])), 2)->json('data.token');

        $this->quote('AE', $token)
            ->assertJsonPath('data.summary.shipping', 0)
            ->assertJsonPath('data.summary.free_shipping.remaining', 0);

        $this->applyCoupon('SAVE10', ['X-Cart-Token' => $token])->assertOk();
        $this->quote('AE', $token)->assertJsonPath('data.summary.shipping', 3673);
    }

    public function test_quoting_an_empty_cart_is_refused(): void
    {
        $this->postJson(route('v1.store.checkout.quote'), ['region' => 'AE'])
            ->assertUnprocessable()
            ->assertJsonPath('code', 'cart_empty');
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function product(array $attributes = []): Product
    {
        return Product::factory()->published()->create(['price_cents' => 10000, ...$attributes]);
    }

    /**
     * @param  array<string, int>  $stockByMarket  market code => quantity; the product is visible in those markets
     */
    private function variant(array $stockByMarket, ?Product $product = null): ProductVariant
    {
        $product ??= $this->product();
        $variant = ProductVariant::factory()->for($product)->create(['metal_id' => OptionValue::factory()->create()->id]);

        foreach ($stockByMarket as $code => $quantity) {
            $market = $code === 'GCC' ? $this->gcc : $this->syria;
            $product->markets()->syncWithoutDetaching([$market->id]);
            StockLevel::factory()->for($variant, 'variant')->for($market)->create(['quantity' => $quantity]);
        }

        return $variant;
    }

    /**
     * @param  array<string, string>  $headers
     */
    private function addItem(ProductVariant $variant, int $quantity, ?string $token = null, array $headers = []): TestResponse
    {
        return $this->postJson(
            route('v1.store.cart.items.store'),
            ['variant_id' => $variant->id, 'quantity' => $quantity],
            array_filter(['X-Cart-Token' => $token, ...$headers]),
        );
    }

    /**
     * @param  array<string, string>  $headers
     */
    private function applyCoupon(string $code, array $headers): TestResponse
    {
        return $this->postJson(route('v1.store.cart.coupon.store'), ['code' => $code], $headers);
    }

    private function quote(string $region, string $token): TestResponse
    {
        return $this->postJson(route('v1.store.checkout.quote'), ['region' => $region], ['X-Cart-Token' => $token]);
    }
}
