<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Category;
use App\Models\Coupon;
use App\Models\CouponRedemption;
use App\Models\Market;
use App\Models\Order;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Discount codes in the dashboard (FR-DSC-01..04), under the "shipping and discount codes" section of 6.2.
 */
class CouponAdminTest extends TestCase
{
    use RefreshDatabase;

    public function test_staff_with_shipping_edit_create_a_code(): void
    {
        Market::factory()->syria()->create();
        $category = Category::factory()->create();
        $this->actingAsStaff(['shipping' => 'edit']);

        $this->postJson(route('v1.admin.coupons.store'), [
            'code' => 'eid-25',
            'type' => 'percentage',
            'value' => 25,
            'market' => 'sy',
            'starts_at' => '2026-12-20',
            'ends_at' => '2026-12-31',
            'usage_limit' => 100,
            'category_ids' => [$category->id],
        ])
            ->assertCreated()
            ->assertJsonPath('data.code', 'EID-25')
            ->assertJsonPath('data.market', 'SY')
            ->assertJsonPath('data.category_ids', [$category->id]);

        $this->assertTrue(AuditLog::where('action', 'coupon.created')->exists());
    }

    public function test_view_only_staff_cannot_change_codes(): void
    {
        $this->actingAsStaff(['shipping' => 'view']);

        $this->getJson(route('v1.admin.coupons.index'))->assertOk();
        $this->postJson(route('v1.admin.coupons.store'), ['code' => 'X', 'type' => 'fixed', 'value' => 100])->assertForbidden();
    }

    public function test_invalid_codes_are_rejected(): void
    {
        $this->actingAsAdmin();
        Coupon::factory()->create(['code' => 'TAKEN']);

        $this->postJson(route('v1.admin.coupons.store'), ['code' => 'taken', 'type' => 'percentage', 'value' => 100])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('code');

        $this->postJson(route('v1.admin.coupons.store'), ['code' => 'BIG', 'type' => 'percentage', 'value' => 101])
            ->assertJsonValidationErrors('value');

        $this->postJson(route('v1.admin.coupons.store'), ['code' => 'FIX', 'type' => 'fixed', 'value' => 1500, 'starts_at' => '2027-01-02', 'ends_at' => '2027-01-01'])
            ->assertJsonValidationErrors('ends_at');
    }

    public function test_a_partial_update_is_checked_against_the_saved_start_date(): void
    {
        $this->actingAsAdmin();
        $coupon = Coupon::factory()->create(['starts_at' => '2027-02-01', 'ends_at' => '2027-03-01']);

        $this->patchJson(route('v1.admin.coupons.update', $coupon), ['ends_at' => '2027-01-01'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('ends_at');

        $this->patchJson(route('v1.admin.coupons.update', $coupon), ['ends_at' => '2027-04-01'])->assertOk();
    }

    public function test_a_used_code_shows_its_orders_and_cannot_be_deleted(): void
    {
        $this->actingAsAdmin();
        $coupon = Coupon::factory()->create();
        [$first, $second, $released] = Order::factory()->count(3)->for(Market::factory())->create()->modelKeys();
        CouponRedemption::create(['coupon_id' => $coupon->id, 'order_id' => $first, 'discount_cents' => 1200]);
        CouponRedemption::create(['coupon_id' => $coupon->id, 'order_id' => $second, 'discount_cents' => 800]);
        CouponRedemption::create(['coupon_id' => $coupon->id, 'order_id' => $released, 'discount_cents' => 999, 'released_at' => now()]);

        $this->getJson(route('v1.admin.coupons.show', $coupon))
            ->assertOk()
            ->assertJsonPath('data.total_discount_cents', 2000)
            ->assertJsonPath('data.order_ids', [$second, $first]);

        $this->deleteJson(route('v1.admin.coupons.destroy', $coupon))
            ->assertConflict()
            ->assertJsonPath('code', 'coupon_in_use');

        $this->patchJson(route('v1.admin.coupons.update', $coupon), ['is_active' => false])
            ->assertOk()
            ->assertJsonPath('data.is_active', false);
    }

    public function test_an_unused_code_can_be_deleted(): void
    {
        $this->actingAsAdmin();
        $coupon = Coupon::factory()->create();

        $this->deleteJson(route('v1.admin.coupons.destroy', $coupon))->assertNoContent();

        $this->assertModelMissing($coupon);
    }
}
