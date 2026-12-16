<?php

namespace Tests\Feature;

use App\Models\Address;
use App\Models\Currency;
use App\Models\Market;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Region;
use App\Models\StockLevel;
use App\Models\WishlistItem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Saved addresses with a default per market (FR-ACC-03, FR-CHK-02..04) and the wishlist (FR-CART-07).
 */
class AddressAndWishlistApiTest extends TestCase
{
    use RefreshDatabase;

    private const SIGNED_IN = ['Authorization' => 'Bearer token'];

    private Market $gcc;

    protected function setUp(): void
    {
        parent::setUp();

        $this->gcc = Market::factory()->create();
        $syria = Market::factory()->syria()->create();
        Region::factory()->for($this->gcc)->for(Currency::factory()->aed())->create(['code' => 'AE']);
        Region::factory()->for($syria)->for(Currency::factory()->syp())->create(['code' => 'SY-DI']);
    }

    public function test_an_address_stores_its_market_and_an_e164_phone(): void
    {
        $this->actingAsCustomer();

        $this->postJson(route('v1.store.addresses.store'), $this->gccAddress())
            ->assertCreated()
            ->assertJsonPath('data.market', 'GCC')
            ->assertJsonPath('data.region.code', 'AE')
            ->assertJsonPath('data.phone', '+971501234567')
            ->assertJsonPath('data.is_default', true);
    }

    public function test_the_phone_must_match_the_country(): void
    {
        $this->actingAsCustomer();

        $this->postJson(route('v1.store.addresses.store'), $this->gccAddress(['phone' => '0944123456']))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('phone');
    }

    public function test_gcc_addresses_need_a_street_and_syrian_ones_a_detailed_address(): void
    {
        $this->actingAsCustomer();

        $this->postJson(route('v1.store.addresses.store'), $this->gccAddress(['street' => null]))
            ->assertJsonValidationErrors('street');

        $this->postJson(route('v1.store.addresses.store'), $this->syrianAddress(['address_details' => null]))
            ->assertJsonValidationErrors('address_details')
            ->assertJsonMissingValidationErrors('street');
    }

    public function test_each_market_has_one_default_address(): void
    {
        $this->actingAsCustomer();
        $first = $this->postJson(route('v1.store.addresses.store'), $this->gccAddress())->json('data.id');
        $second = $this->postJson(route('v1.store.addresses.store'), $this->gccAddress(['is_default' => true]))->json('data.id');
        $syrian = $this->postJson(route('v1.store.addresses.store'), $this->syrianAddress())->json('data.id');

        $this->assertSame([$second, $syrian], Address::where('is_default', true)->orderBy('id')->pluck('id')->all());

        $this->deleteJson(route('v1.store.addresses.destroy', $second))->assertNoContent();
        $this->assertTrue(Address::findOrFail($first)->is_default);
    }

    public function test_an_address_can_be_partly_updated(): void
    {
        $this->actingAsCustomer();
        $id = $this->postJson(route('v1.store.addresses.store'), $this->gccAddress())->json('data.id');

        $this->patchJson(route('v1.store.addresses.update', $id), ['city' => 'Sharjah', 'phone' => '0559876543'])
            ->assertOk()
            ->assertJsonPath('data.city', 'Sharjah')
            ->assertJsonPath('data.phone', '+971559876543')
            ->assertJsonPath('data.street', 'Al Sufouh Rd');
    }

    public function test_moving_an_address_to_another_market_keeps_one_default_per_market(): void
    {
        $this->actingAsCustomer();
        $moved = $this->postJson(route('v1.store.addresses.store'), $this->gccAddress())->json('data.id');
        $staying = $this->postJson(route('v1.store.addresses.store'), $this->gccAddress())->json('data.id');
        $syrian = $this->postJson(route('v1.store.addresses.store'), $this->syrianAddress())->json('data.id');

        $this->patchJson(route('v1.store.addresses.update', $moved), $this->syrianAddress())->assertOk();

        $this->assertSame([$staying, $syrian], Address::where('is_default', true)->orderBy('id')->pluck('id')->all());
    }

    public function test_changing_the_region_requires_fields_and_a_phone_valid_there(): void
    {
        $this->actingAsCustomer();
        $id = $this->postJson(route('v1.store.addresses.store'), $this->gccAddress())->json('data.id');

        $this->patchJson(route('v1.store.addresses.update', $id), ['region' => 'SY-DI'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['phone', 'address_details']);
    }

    public function test_customers_only_see_and_change_their_own_addresses(): void
    {
        $other = Address::factory()->create(['region_id' => Region::where('code', 'AE')->sole()->id]);
        $this->actingAsCustomer();

        $this->getJson(route('v1.store.addresses.index'))->assertOk()->assertJsonCount(0, 'data');
        $this->patchJson(route('v1.store.addresses.update', $other), ['city' => 'x'])->assertNotFound();
        $this->deleteJson(route('v1.store.addresses.destroy', $other))->assertNotFound();
        $this->assertModelExists($other);
    }

    public function test_the_quote_uses_only_the_customers_saved_address(): void
    {
        $this->actingAsCustomer();
        $addressId = $this->postJson(route('v1.store.addresses.store'), $this->gccAddress())->json('data.id');
        $foreign = Address::factory()->create(['region_id' => Region::where('code', 'AE')->sole()->id]);
        $this->postJson(route('v1.store.cart.items.store'), ['variant_id' => $this->variantInStock()->id], self::SIGNED_IN)->assertOk();

        $this->postJson(route('v1.store.checkout.quote'), ['address_id' => $addressId], self::SIGNED_IN)
            ->assertOk()
            ->assertJsonPath('meta.region', 'AE');

        $this->postJson(route('v1.store.checkout.quote'), ['address_id' => $foreign->id], self::SIGNED_IN)->assertNotFound();
    }

    public function test_guests_must_sign_in_to_use_the_wishlist(): void
    {
        $this->getJson(route('v1.store.wishlist.index'))->assertUnauthorized();
    }

    public function test_a_wishlisted_piece_can_be_moved_to_the_cart(): void
    {
        $this->actingAsCustomer();
        $variant = $this->variantInStock();

        $this->postJson(route('v1.store.wishlist.store'), ['product_id' => $variant->product_id])->assertCreated();
        $this->postJson(route('v1.store.wishlist.store'), ['product_id' => $variant->product_id, 'variant_id' => $variant->id])->assertOk();

        $this->getJson(route('v1.store.wishlist.index'))
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $variant->product_id);

        $this->postJson(route('v1.store.wishlist.move-to-cart', $variant->product_id), ['quantity' => 2], self::SIGNED_IN)
            ->assertOk()
            ->assertJsonPath('data.items.0.variant_id', $variant->id)
            ->assertJsonPath('data.items.0.quantity', 2);

        $this->assertSame(0, WishlistItem::count());
    }

    public function test_a_piece_stays_in_the_wishlist_when_it_cannot_be_added(): void
    {
        $user = $this->actingAsCustomer();
        $variant = $this->variantInStock();
        WishlistItem::factory()->for($user)->create(['product_id' => $variant->product_id]);

        $this->postJson(route('v1.store.wishlist.move-to-cart', $variant->product_id))
            ->assertUnprocessable()
            ->assertJsonPath('code', 'variant_required');

        $this->postJson(route('v1.store.wishlist.move-to-cart', $variant->product_id), ['variant_id' => $variant->id, 'quantity' => 50])
            ->assertJsonPath('code', 'quantity_unavailable');

        $this->assertSame(1, WishlistItem::count());
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function gccAddress(array $overrides = []): array
    {
        return [
            'region' => 'ae',
            'recipient_name' => 'Mona',
            'phone' => '050 123 4567',
            'city' => 'Dubai',
            'area' => 'Marina',
            'street' => 'Al Sufouh Rd',
            'building' => 'Tower 2, 1204',
            ...$overrides,
        ];
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function syrianAddress(array $overrides = []): array
    {
        return [
            'region' => 'SY-DI',
            'recipient_name' => 'سامر',
            'phone' => '0944123456',
            'city' => 'دمشق',
            'area' => 'المزة',
            'address_details' => 'جانب الجامع',
            ...$overrides,
        ];
    }

    private function variantInStock(): ProductVariant
    {
        $variant = ProductVariant::factory()->for(Product::factory()->published()->visibleIn($this->gcc))->create();
        StockLevel::factory()->for($variant, 'variant')->for($this->gcc)->create(['quantity' => 5]);

        return $variant;
    }
}
