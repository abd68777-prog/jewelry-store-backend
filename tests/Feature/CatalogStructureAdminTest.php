<?php

namespace Tests\Feature;

use App\Enums\OptionType;
use App\Models\Category;
use App\Models\Collection;
use App\Models\OptionValue;
use App\Models\Product;
use App\Models\ProductVariant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Categories (FR-CAT-01), collections (FR-CAT-02), metal/size values (FR-CAT-05, FR-SET-04) and slugs (FR-CAT-17).
 */
class CatalogStructureAdminTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_category_gets_readable_slugs_in_both_languages(): void
    {
        $this->actingAsStaff(['catalog' => 'edit']);

        $this->postJson(route('v1.admin.categories.store'), ['name_ar' => 'خواتم ذهبيّة', 'name_en' => 'Gold Rings'])
            ->assertCreated()
            ->assertJsonPath('data.slug_ar', 'خواتم-ذهبية')
            ->assertJsonPath('data.slug_en', 'gold-rings');

        $this->postJson(route('v1.admin.categories.store'), ['name_ar' => 'خواتم ذهبية', 'name_en' => 'Gold rings'])
            ->assertCreated()
            ->assertJsonPath('data.slug_ar', 'خواتم-ذهبية-2')
            ->assertJsonPath('data.slug_en', 'gold-rings-2');
    }

    public function test_the_tree_lists_subcategories_under_their_parent(): void
    {
        $this->actingAsStaff(['catalog' => 'view']);
        $rings = Category::factory()->create(['sort_order' => 2]);
        $necklaces = Category::factory()->create(['sort_order' => 1]);
        Category::factory()->childOf($rings)->create();

        $this->getJson(route('v1.admin.categories.index'))
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.id', $necklaces->id)
            ->assertJsonPath('data.1.id', $rings->id)
            ->assertJsonCount(1, 'data.1.children');
    }

    public function test_categories_are_limited_to_two_levels(): void
    {
        $this->actingAsAdmin();
        $parent = Category::factory()->create();
        $child = Category::factory()->childOf($parent)->create();

        $this->postJson(route('v1.admin.categories.store'), ['name_ar' => 'أ', 'name_en' => 'A', 'parent_id' => $child->id])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('parent_id');

        $other = Category::factory()->create();
        $this->patchJson(route('v1.admin.categories.update', $parent), ['parent_id' => $other->id])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('parent_id');
    }

    public function test_a_category_with_products_cannot_be_deleted(): void
    {
        $this->actingAsAdmin();
        $category = Category::factory()->create();
        Product::factory()->for($category)->create();

        $this->deleteJson(route('v1.admin.categories.destroy', $category))
            ->assertConflict()
            ->assertJsonPath('code', 'category_in_use');

        $empty = Category::factory()->create();
        $this->deleteJson(route('v1.admin.categories.destroy', $empty))->assertNoContent();
    }

    public function test_view_only_staff_cannot_change_the_catalog(): void
    {
        $this->actingAsStaff(['catalog' => 'view']);

        $this->postJson(route('v1.admin.categories.store'), ['name_ar' => 'أ', 'name_en' => 'A'])
            ->assertForbidden();
    }

    public function test_collection_products_follow_the_given_order(): void
    {
        $this->actingAsStaff(['catalog' => 'edit']);
        $collection = Collection::factory()->create();
        [$first, $second, $third] = Product::factory()->count(3)->create();

        $this->putJson(route('v1.admin.collections.products.sync', $collection), ['product_ids' => [$third->id, $first->id, $second->id]])
            ->assertOk()
            ->assertJsonPath('data.product_ids', [$third->id, $first->id, $second->id])
            ->assertJsonPath('data.products_count', 3);

        $this->putJson(route('v1.admin.collections.products.sync', $collection), ['product_ids' => [$second->id]])
            ->assertOk()
            ->assertJsonPath('data.product_ids', [$second->id]);
    }

    public function test_a_collection_can_be_shown_on_the_home_page(): void
    {
        $this->actingAsAdmin();

        $this->postJson(route('v1.admin.collections.store'), ['name_ar' => 'صيف', 'name_en' => 'Summer', 'show_on_home' => true])
            ->assertCreated()
            ->assertJsonPath('data.show_on_home', true)
            ->assertJsonPath('data.slug_en', 'summer');
    }

    public function test_only_the_admin_manages_metal_and_size_values(): void
    {
        $this->actingAsStaff(['catalog' => 'edit']);
        $this->postJson(route('v1.admin.option-values.store'), ['type' => 'size', 'code' => '16', 'name_ar' => '16', 'name_en' => '16'])
            ->assertForbidden();

        $this->getJson(route('v1.admin.option-values.index'))->assertOk();

        $this->actingAsAdmin();
        $this->postJson(route('v1.admin.option-values.store'), ['type' => 'size', 'code' => '16', 'name_ar' => '16', 'name_en' => '16'])
            ->assertCreated()
            ->assertJsonPath('data.type', 'size');

        $this->postJson(route('v1.admin.option-values.store'), ['type' => 'size', 'code' => '16', 'name_ar' => '16', 'name_en' => '16'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('code');
    }

    public function test_a_value_used_by_a_variant_cannot_be_deleted(): void
    {
        $this->actingAsAdmin();
        $gold = OptionValue::factory()->create(['type' => OptionType::Metal]);
        ProductVariant::factory()->create(['metal_id' => $gold->id]);

        $this->deleteJson(route('v1.admin.option-values.destroy', $gold))
            ->assertConflict()
            ->assertJsonPath('code', 'option_value_in_use');
    }
}
