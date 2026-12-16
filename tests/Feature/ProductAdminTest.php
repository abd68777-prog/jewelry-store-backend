<?php

namespace Tests\Feature;

use App\Enums\ProductStatus;
use App\Models\AuditLog;
use App\Models\Category;
use App\Models\Market;
use App\Models\OptionValue;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\StockLevel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Dashboard products: fields, variants, SKUs, visibility, statuses, search text, duplicate and bulk actions
 * (FR-CAT-03..19).
 */
class ProductAdminTest extends TestCase
{
    use RefreshDatabase;

    private Market $gcc;

    private Market $syria;

    protected function setUp(): void
    {
        parent::setUp();

        $this->gcc = Market::factory()->create();
        $this->syria = Market::factory()->syria()->create();
    }

    public function test_creating_a_product_generates_every_metal_and_size_combination(): void
    {
        $this->actingAsStaff(['catalog' => 'edit']);
        $gold = OptionValue::factory()->create(['code' => 'gold', 'sort_order' => 1]);
        $silver = OptionValue::factory()->create(['code' => 'silver', 'sort_order' => 2]);
        $size16 = OptionValue::factory()->size()->create(['code' => '16', 'sort_order' => 1]);
        $size18 = OptionValue::factory()->size()->create(['code' => '18', 'sort_order' => 2]);

        $response = $this->postJson(route('v1.admin.products.store'), $this->payload([
            'metal_ids' => [$gold->id, $silver->id],
            'size_ids' => [$size16->id, $size18->id],
            'markets' => ['gcc'],
            'specs' => [['name_ar' => 'العيار', 'name_en' => 'Karat', 'value_ar' => '18', 'value_en' => '18K']],
        ]));

        $response->assertCreated()
            ->assertJsonPath('data.sku', 'RING-001')
            ->assertJsonPath('data.status', 'draft')
            ->assertJsonPath('data.markets', ['GCC'])
            ->assertJsonPath('data.specs.0.value_en', '18K')
            ->assertJsonCount(4, 'data.variants')
            ->assertJsonPath('data.variants.*.sku', ['RING-001-GOLD-16', 'RING-001-GOLD-18', 'RING-001-SILVER-16', 'RING-001-SILVER-18']);

        $this->assertSame(8, StockLevel::count(), 'One stock row per variant per market (FR-INV-01).');
    }

    public function test_a_product_without_sizes_has_metal_only_variants(): void
    {
        $this->actingAsAdmin();
        $gold = OptionValue::factory()->create(['code' => 'gold']);

        $this->postJson(route('v1.admin.products.store'), $this->payload(['metal_ids' => [$gold->id]]))
            ->assertCreated()
            ->assertJsonCount(1, 'data.variants')
            ->assertJsonPath('data.variants.0.sku', 'RING-001-GOLD')
            ->assertJsonPath('data.variants.0.size', null);
    }

    public function test_generating_again_adds_only_missing_combinations_and_restores_removed_ones(): void
    {
        $this->actingAsAdmin();
        $gold = OptionValue::factory()->create(['code' => 'gold']);
        $rose = OptionValue::factory()->create(['code' => 'rose']);
        $product = Product::factory()->create(['sku' => 'NK-1']);
        $this->postJson(route('v1.admin.products.variants.generate', $product), ['metal_ids' => [$gold->id], 'size_ids' => []])
            ->assertCreated();

        $goldVariant = $product->variants()->sole();
        $this->deleteJson(route('v1.admin.products.variants.destroy', [$product, $goldVariant]))->assertNoContent();
        $this->assertSoftDeleted($goldVariant);

        $this->postJson(route('v1.admin.products.variants.generate', $product), ['metal_ids' => [$gold->id, $rose->id], 'size_ids' => []])
            ->assertCreated()
            ->assertJsonPath('meta.created', 2)
            ->assertJsonCount(2, 'data');

        $this->assertNotSoftDeleted($goldVariant);
        $this->assertSame('NK-1-GOLD', $goldVariant->refresh()->sku);
    }

    public function test_a_duplicate_variant_sku_is_rejected(): void
    {
        $this->actingAsAdmin();
        $variant = ProductVariant::factory()->create(['sku' => 'A-1']);
        $other = ProductVariant::factory()->create(['sku' => 'B-1']);

        $this->patchJson(route('v1.admin.products.variants.update', [$other->product, $other]), ['sku' => 'a-1'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('sku');

        $this->patchJson(route('v1.admin.products.variants.update', [$other->product, $other]), ['sku' => 'b-1-custom'])
            ->assertOk()
            ->assertJsonPath('data.sku', 'B-1-CUSTOM');

        $this->assertSame('A-1', $variant->refresh()->sku);
    }

    public function test_a_variant_cannot_be_edited_through_another_product(): void
    {
        $this->actingAsAdmin();
        $variant = ProductVariant::factory()->create();
        $otherProduct = Product::factory()->create();

        $this->patchJson(route('v1.admin.products.variants.update', [$otherProduct, $variant]), ['is_active' => false])
            ->assertNotFound();
    }

    public function test_product_skus_must_be_unique(): void
    {
        $this->actingAsAdmin();
        Product::factory()->create(['sku' => 'RING-001']);

        $this->postJson(route('v1.admin.products.store'), $this->payload())
            ->assertUnprocessable()
            ->assertJsonValidationErrors('sku');
    }

    public function test_prices_must_be_consistent(): void
    {
        $this->actingAsAdmin();

        $this->postJson(route('v1.admin.products.store'), $this->payload(['compare_at_price_cents' => 10000, 'wholesale_price_cents' => 30000]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['compare_at_price_cents', 'wholesale_price_cents']);

        $product = Product::factory()->create(['price_cents' => 10000, 'compare_at_price_cents' => 15000]);
        $this->patchJson(route('v1.admin.products.update', $product), ['price_cents' => 16000])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('compare_at_price_cents');
    }

    public function test_discount_percent_is_derived_from_the_compare_at_price(): void
    {
        $this->actingAsStaff(['catalog' => 'view']);
        $product = Product::factory()->create(['price_cents' => 7500, 'compare_at_price_cents' => 10000]);

        $this->getJson(route('v1.admin.products.show', $product))
            ->assertOk()
            ->assertJsonPath('data.discount_percent', 25);
    }

    public function test_publishing_requires_an_active_variant_and_a_market(): void
    {
        $this->actingAsAdmin();
        $product = Product::factory()->create();

        $this->patchJson(route('v1.admin.products.update', $product), ['status' => 'published'])
            ->assertUnprocessable()
            ->assertJsonPath('code', 'product_not_publishable');

        ProductVariant::factory()->for($product)->create();
        $this->patchJson(route('v1.admin.products.update', $product), ['status' => 'published', 'markets' => ['SY']])
            ->assertOk()
            ->assertJsonPath('data.status', 'published')
            ->assertJsonPath('data.is_new', true);

        $this->assertNotNull($product->refresh()->published_at);
    }

    public function test_search_text_is_normalized_and_includes_variant_skus(): void
    {
        $product = Product::factory()->create(['name_ar' => 'إسوارة ذهبيّة', 'name_en' => 'Gold Bangle', 'sku' => 'BG-7']);
        ProductVariant::factory()->for($product)->create(['sku' => 'BG-7-ROSE']);

        $this->assertSame('اسواره ذهبيه gold bangle bg-7 bg-7-rose', $product->refresh()->search_text);

        $product->update(['name_en' => 'Golden Bangle']);
        $this->assertStringContainsString('golden bangle', $product->refresh()->search_text);
        $this->assertStringContainsString('bg-7-rose', $product->search_text);
    }

    public function test_the_list_searches_by_normalized_name_or_variant_sku(): void
    {
        $this->actingAsStaff(['catalog' => 'view']);
        $bangle = Product::factory()->create(['name_ar' => 'أسوارة مرصّعة']);
        $ring = Product::factory()->create();
        ProductVariant::factory()->for($ring)->create(['sku' => 'XR-55-GOLD']);

        $this->getJson(route('v1.admin.products.index', ['q' => 'اسواره']))
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $bangle->id);

        $this->getJson(route('v1.admin.products.index', ['q' => 'xr-55']))
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $ring->id);
    }

    public function test_the_list_filters_by_status_visibility_category_and_stock(): void
    {
        $this->actingAsAdmin();
        $parent = Category::factory()->create();
        $child = Category::factory()->childOf($parent)->create();

        $inStock = Product::factory()->published()->for($child)->create();
        $inStock->markets()->attach($this->gcc);
        $this->stock($inStock, $this->gcc, quantity: 10);

        $lowStock = Product::factory()->create(['low_stock_threshold' => 3]);
        $this->stock($lowStock, $this->gcc, quantity: 5, reserved: 2);

        $outOfStock = Product::factory()->archived()->create();
        $this->stock($outOfStock, $this->gcc, quantity: 2, reserved: 2);

        $this->assertListIds(['status' => 'published'], [$inStock->id]);
        $this->assertListIds(['visibility' => 'visible', 'market' => 'GCC'], [$inStock->id]);
        $this->assertListIds(['visibility' => 'hidden', 'market' => 'GCC'], [$outOfStock->id, $lowStock->id]);
        $this->assertListIds(['category_id' => $parent->id], [$inStock->id]);
        $this->assertListIds(['stock' => 'low_stock'], [$lowStock->id]);
        $this->assertListIds(['stock' => 'out_of_stock'], [$outOfStock->id]);
        $this->assertListIds(['stock' => 'in_stock', 'market' => 'SY'], []);
        $this->assertListIds(['stock' => 'in_stock', 'sort' => 'oldest'], [$inStock->id, $lowStock->id]);
    }

    public function test_duplicating_creates_a_draft_copy_with_new_skus(): void
    {
        $this->actingAsAdmin();
        $gold = OptionValue::factory()->create(['code' => 'gold']);
        $product = Product::factory()->published()->create(['sku' => 'ER-9', 'name_en' => 'Pearl earrings']);
        $product->markets()->attach($this->gcc);
        $product->specs()->create(['name_ar' => 'الحجر', 'name_en' => 'Stone', 'value_ar' => 'لؤلؤ', 'value_en' => 'Pearl']);
        ProductVariant::factory()->for($product)->create(['metal_id' => $gold->id, 'sku' => 'ER-9-GOLD']);

        $this->postJson(route('v1.admin.products.duplicate', $product))
            ->assertCreated()
            ->assertJsonPath('data.sku', 'ER-9-COPY')
            ->assertJsonPath('data.status', 'draft')
            ->assertJsonPath('data.name_en', 'Pearl earrings (copy)')
            ->assertJsonPath('data.markets', ['GCC'])
            ->assertJsonPath('data.specs.0.value_en', 'Pearl')
            ->assertJsonPath('data.variants.0.sku', 'ER-9-COPY-GOLD');

        $this->assertSame('product.duplicated', AuditLog::latest('id')->first()->action);
    }

    public function test_bulk_actions_change_status_and_market_visibility(): void
    {
        $this->actingAsStaff(['catalog' => 'edit']);
        $products = Product::factory()->count(2)->published()->create();
        $products->each(fn (Product $product) => $product->markets()->attach([$this->gcc->id, $this->syria->id]));

        $this->postJson(route('v1.admin.products.bulk'), ['action' => 'hide', 'market' => 'sy', 'product_ids' => $products->modelKeys()])
            ->assertOk()
            ->assertJsonPath('data.updated', 2);

        $this->assertSame(0, $this->syria->products()->count());
        $this->assertSame(2, $this->gcc->products()->count());

        $this->postJson(route('v1.admin.products.bulk'), ['action' => 'archive', 'product_ids' => $products->modelKeys()])
            ->assertOk();

        $this->assertSame(2, Product::where('status', ProductStatus::Archived)->count());

        $this->postJson(route('v1.admin.products.bulk'), ['action' => 'show', 'product_ids' => $products->modelKeys()])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('market');
    }

    public function test_deleting_a_product_soft_deletes_it(): void
    {
        $this->actingAsAdmin();
        $product = Product::factory()->create();

        $this->deleteJson(route('v1.admin.products.destroy', $product))->assertNoContent();

        $this->assertSoftDeleted($product);
        $this->getJson(route('v1.admin.products.show', $product))->assertNotFound();
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function payload(array $overrides = []): array
    {
        return [
            'category_id' => Category::factory()->create()->id,
            'sku' => 'ring-001',
            'name_ar' => 'خاتم سوليتير',
            'name_en' => 'Solitaire ring',
            'price_cents' => 25000,
            ...$overrides,
        ];
    }

    private function stock(Product $product, Market $market, int $quantity, int $reserved = 0): void
    {
        $variant = ProductVariant::factory()->for($product)->create();
        StockLevel::factory()->for($variant, 'variant')->for($market)->create(['quantity' => $quantity, 'reserved' => $reserved]);
    }

    /**
     * @param  array<string, mixed>  $query
     * @param  list<int>  $expectedIds
     */
    private function assertListIds(array $query, array $expectedIds): void
    {
        $ids = $this->getJson(route('v1.admin.products.index', $query))->assertOk()->json('data.*.id');

        $this->assertSame($expectedIds, $ids, 'Filter: '.json_encode($query));
    }
}
