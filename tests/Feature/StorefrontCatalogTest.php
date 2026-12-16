<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Collection;
use App\Models\Currency;
use App\Models\Market;
use App\Models\OptionValue;
use App\Models\Product;
use App\Models\ProductImage;
use App\Models\ProductVariant;
use App\Models\Region;
use App\Models\StockLevel;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Storefront catalog: market visibility and stock, display currency, filters, search, product page and
 * wholesale visibility (FR-MKT-05, FR-CUR-04..05, FR-SF-05..18, #24).
 */
class StorefrontCatalogTest extends TestCase
{
    use RefreshDatabase;

    private Market $gcc;

    private Market $syria;

    private Category $rings;

    protected function setUp(): void
    {
        parent::setUp();

        $this->gcc = Market::factory()->create();
        $this->syria = Market::factory()->syria()->create();
        Region::factory()->for($this->gcc)->for(Currency::factory()->aed())->create(['code' => 'AE', 'sort_order' => 0]);
        Region::factory()->for($this->gcc)->for(Currency::factory()->kwd())->create(['code' => 'KW', 'sort_order' => 1]);
        Region::factory()->for($this->syria)->for(Currency::factory()->syp())->create(['code' => 'SY-DI']);
        $this->rings = Category::factory()->create(['slug_en' => 'rings', 'slug_ar' => 'خواتم']);
    }

    public function test_the_listing_shows_only_published_products_visible_in_the_market(): void
    {
        $visible = $this->product(stock: [5]);
        $soldOut = $this->product(stock: [0]);
        $this->product(stock: [5], markets: ['SY']);
        $this->product(stock: [5], status: 'draft');

        $response = $this->getJson(route('v1.store.products.index'), ['X-Market' => 'GCC'])->assertOk();

        $this->assertEqualsCanonicalizing([$visible->id, $soldOut->id], $response->json('data.*.id'));
        $this->assertSame(
            [$visible->id => false, $soldOut->id => true],
            collect($response->json('data'))->pluck('sold_out', 'id')->sortKeys()->all(),
        );
        $response->assertJsonPath('meta.per_page', 24);
    }

    public function test_prices_follow_the_selected_country_currency(): void
    {
        $this->product(['price_cents' => 10000, 'compare_at_price_cents' => 12500], stock: [1]);

        $this->getJson(route('v1.store.products.index'), ['X-Market' => 'GCC'])
            ->assertJsonPath('data.0.price', ['amount' => 36725, 'currency' => 'AED', 'decimals' => 2])
            ->assertJsonPath('data.0.badges.discount_percent', 20);

        $this->getJson(route('v1.store.products.index'), ['X-Market' => 'GCC', 'X-Region' => 'kw'])
            ->assertJsonPath('data.0.price', ['amount' => 30700, 'currency' => 'KWD', 'decimals' => 3]);

        $this->getJson(route('v1.store.products.index'), ['X-Market' => 'GCC', 'X-Region' => 'SY-DI'])
            ->assertStatus(400)
            ->assertJsonPath('code', 'invalid_region');
    }

    public function test_the_listing_filters_by_category_metal_size_price_and_stock(): void
    {
        $gold = OptionValue::factory()->create(['code' => 'gold']);
        $size16 = OptionValue::factory()->size()->create(['code' => '16']);
        $child = Category::factory()->childOf($this->rings)->create();
        $other = Category::factory()->create();

        $goldRing = $this->product(['price_cents' => 10000], stock: [3], category: $child, metal: $gold, size: $size16);
        $cheap = $this->product(['price_cents' => 2000], stock: [0]);
        $this->product(['price_cents' => 50000], stock: [1], category: $other);

        $this->assertListing(['category' => 'rings'], [$cheap->id, $goldRing->id]);
        $this->assertListing(['category' => 'خواتم', 'metal' => 'gold'], [$goldRing->id]);
        $this->assertListing(['size' => '16,18'], [$goldRing->id]);
        $this->assertListing(['price_min' => '300', 'price_max' => '400'], [$goldRing->id]);
        $this->assertListing(['category' => 'rings', 'in_stock' => 1], [$goldRing->id]);
        $this->assertListing(['category' => 'rings', 'sort' => 'price_asc'], [$cheap->id, $goldRing->id]);
    }

    public function test_a_collection_keeps_the_admin_order_by_default(): void
    {
        $collection = Collection::factory()->create(['slug_en' => 'summer']);
        $first = $this->product(stock: [1]);
        $second = $this->product(stock: [1]);
        $collection->products()->attach([$second->id => ['sort_order' => 0], $first->id => ['sort_order' => 1]]);
        $this->product(stock: [1]);

        $this->assertListing(['collection' => 'summer'], [$second->id, $first->id]);
    }

    public function test_search_normalizes_arabic_and_matches_skus(): void
    {
        $bangle = $this->product(['name_ar' => 'إسوارة ذهبيّة'], stock: [1]);
        $ring = $this->product(['sku' => 'RG-77'], stock: [1]);

        $this->assertListing(['q' => 'اسواره'], [$bangle->id]);
        $this->assertListing(['q' => 'rg-77'], [$ring->id]);

        $this->getJson(route('v1.store.search.suggestions', ['q' => 'ذهبية']))
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $bangle->id);

        $this->getJson(route('v1.store.search.suggestions', ['q' => 'ذ']))->assertJsonValidationErrors('q');
    }

    public function test_suggestions_are_limited_to_six(): void
    {
        foreach (range(1, 8) as $index) {
            $this->product(['name_en' => "Pearl item {$index}"], stock: [1]);
        }

        $this->getJson(route('v1.store.search.suggestions', ['q' => 'pearl']))->assertJsonCount(6, 'data');
    }

    public function test_no_results_suggest_categories(): void
    {
        $this->getJson(route('v1.store.products.index', ['q' => 'nothing-matches']))
            ->assertOk()
            ->assertJsonCount(0, 'data')
            ->assertJsonPath('meta.suggested_categories.0.slug_en', 'rings');
    }

    public function test_the_product_page_shows_options_and_stock_of_the_visitors_market(): void
    {
        $gold = OptionValue::factory()->create(['code' => 'gold', 'sort_order' => 1]);
        $rose = OptionValue::factory()->create(['code' => 'rose', 'sort_order' => 2]);
        $parent = Category::factory()->create(['slug_en' => 'jewelry']);
        $this->rings->update(['parent_id' => $parent->id]);

        $product = $this->product(['slug_ar' => 'خاتم-ماسي', 'slug_en' => 'diamond-ring'], stock: [2, 9], metal: $gold, markets: ['GCC', 'SY']);
        $roseVariant = ProductVariant::factory()->for($product)->create(['metal_id' => $rose->id]);
        StockLevel::factory()->for($roseVariant, 'variant')->for($this->gcc)->create(['quantity' => 0]);
        ProductImage::factory()->for($product)->create(['metal_id' => $rose->id]);
        $similar = $this->product(stock: [1]);
        $this->product(stock: [0]);

        $this->getJson(route('v1.store.products.show', 'خاتم-ماسي'), ['X-Market' => 'GCC'])
            ->assertOk()
            ->assertJsonPath('data.slug_en', 'diamond-ring')
            ->assertJsonPath('data.breadcrumbs.*.slug_en', ['jewelry', 'rings'])
            ->assertJsonPath('data.options.metals.*.code', ['gold', 'rose'])
            ->assertJsonPath('data.options.metals.*.available', [true, false])
            ->assertJsonPath('data.variants.0.available', 2)
            ->assertJsonPath('data.variants.0.low_stock', true)
            ->assertJsonPath('data.images.0.metal_id', $rose->id)
            ->assertJsonPath('data.sold_out', false)
            ->assertJsonPath('data.similar.*.id', [$similar->id])
            ->assertJsonMissingPath('data.wholesale');

        $this->getJson(route('v1.store.products.show', 'diamond-ring'), ['X-Market' => 'SY'])
            ->assertJsonPath('data.variants.0.available', 9)
            ->assertJsonPath('data.variants.0.low_stock', false)
            ->assertJsonPath('data.price.currency', 'SYP');
    }

    public function test_a_product_hidden_in_the_market_says_so(): void
    {
        $product = $this->product(stock: [1], markets: ['SY']);
        $draft = $this->product(stock: [1], status: 'draft');

        $this->getJson(route('v1.store.products.show', $product->slug_en), ['X-Market' => 'GCC'])
            ->assertNotFound()
            ->assertJsonPath('code', 'product_unavailable_in_market')
            ->assertJsonPath('markets', ['SY']);

        $this->getJson(route('v1.store.products.show', $draft->slug_en))
            ->assertNotFound()
            ->assertJsonPath('code', 'not_found');
    }

    public function test_only_approved_traders_in_a_wholesale_market_see_wholesale_prices(): void
    {
        $product = $this->product(['price_cents' => 10000, 'wholesale_price_cents' => 7000], stock: [10]);
        $customer = User::factory()->create();
        $trader = User::factory()->trader()->create();

        $this->actingAs($customer, 'clerk');
        $this->getJson(route('v1.store.products.index'), ['Authorization' => 'Bearer token'])
            ->assertJsonMissingPath('data.0.wholesale');

        $this->actingAs($trader, 'clerk');
        $this->getJson(route('v1.store.products.index'), ['Authorization' => 'Bearer token'])
            ->assertJsonPath('data.0.wholesale.price.amount', 25708)
            ->assertJsonPath('data.0.wholesale.min_quantity', 6);
        $this->getJson(route('v1.store.products.show', $product->slug_en), ['Authorization' => 'Bearer token'])
            ->assertJsonPath('data.wholesale.price.currency', 'AED')
            ->assertJsonPath('data.variants.0.wholesale_price.amount', 25708);

        $this->gcc->update(['wholesale_enabled' => false]);
        $this->getJson(route('v1.store.products.index'), ['Authorization' => 'Bearer token'])
            ->assertJsonMissingPath('data.0.wholesale');
    }

    public function test_the_home_page_lists_categories_collections_featured_and_newest(): void
    {
        Collection::factory()->create(['show_on_home' => true]);
        Collection::factory()->create(['show_on_home' => false]);
        $featured = $this->product(['is_featured' => true], stock: [1]);
        $this->product(stock: [1]);

        $this->getJson(route('v1.store.home'))
            ->assertOk()
            ->assertJsonCount(1, 'data.categories')
            ->assertJsonCount(1, 'data.collections')
            ->assertJsonPath('data.featured.*.id', [$featured->id])
            ->assertJsonCount(2, 'data.newest');
    }

    public function test_the_category_page_has_its_parent_and_subcategories(): void
    {
        $child = Category::factory()->childOf($this->rings)->create();
        Category::factory()->childOf($this->rings)->inactive()->create();

        $this->getJson(route('v1.store.categories.show', 'rings'))
            ->assertOk()
            ->assertJsonPath('data.parent', null)
            ->assertJsonPath('data.children.*.id', [$child->id]);

        $this->getJson(route('v1.store.categories.show', $child->slug_en))
            ->assertJsonPath('data.parent.slug_en', 'rings');
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @param  list<int>  $stock  quantity per market, in the order of $markets
     * @param  list<string>  $markets
     */
    private function product(
        array $attributes = [],
        array $stock = [0],
        array $markets = ['GCC'],
        string $status = 'published',
        ?Category $category = null,
        ?OptionValue $metal = null,
        ?OptionValue $size = null,
    ): Product {
        $product = Product::factory()->for($category ?? $this->rings)->create($attributes);
        $product->forceFill(['status' => $status])->save();
        $marketModels = Market::query()->whereIn('code', $markets)->orderBy('id')->get();
        $product->markets()->attach($marketModels);

        $variant = ProductVariant::factory()->for($product)->create(['metal_id' => $metal?->id, 'size_id' => $size?->id]);

        foreach ($marketModels as $index => $market) {
            StockLevel::factory()->for($variant, 'variant')->for($market)->create(['quantity' => $stock[$index] ?? 0]);
        }

        return $product;
    }

    /**
     * @param  array<string, mixed>  $query
     * @param  list<int>  $expectedIds
     */
    private function assertListing(array $query, array $expectedIds): void
    {
        $ids = $this->getJson(route('v1.store.products.index', $query), ['X-Market' => 'GCC'])->assertOk()->json('data.*.id');

        $this->assertSame($expectedIds, $ids, 'Query: '.json_encode($query, JSON_UNESCAPED_UNICODE));
    }
}
