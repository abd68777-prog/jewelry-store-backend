<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Currency;
use App\Models\Market;
use App\Models\Region;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Exchange rates (FR-CUR-01..02), shipping fees (FR-SHP-01..04) and market settings in the dashboard.
 */
class ShippingAndCurrencyAdminTest extends TestCase
{
    use RefreshDatabase;

    public function test_changing_a_rate_records_when_and_by_whom(): void
    {
        $admin = $this->actingAsAdmin();
        $currency = Currency::factory()->kwd()->create();

        $this->patchJson(route('v1.admin.currencies.update', $currency), ['rate_per_usd' => '0.30850000'])
            ->assertOk()
            ->assertJsonPath('data.rate_per_usd', '0.30850000')
            ->assertJsonPath('data.rate_updated_by.id', $admin->id);

        $this->assertNotNull($currency->refresh()->rate_updated_at);
        $this->assertSame('currency.updated', AuditLog::sole()->action);
    }

    public function test_changing_only_the_rounding_keeps_the_rate_timestamp(): void
    {
        $this->actingAsAdmin();
        $currency = Currency::factory()->aed()->create(['rate_updated_at' => null]);

        $this->patchJson(route('v1.admin.currencies.update', $currency), ['marketing_rounding' => 'ends_in_nine'])
            ->assertOk()
            ->assertJsonPath('data.marketing_rounding', 'ends_in_nine');

        $this->assertNull($currency->refresh()->rate_updated_at);
    }

    public function test_a_rate_must_be_positive(): void
    {
        $this->actingAsAdmin();
        $currency = Currency::factory()->aed()->create();

        $this->patchJson(route('v1.admin.currencies.update', $currency), ['rate_per_usd' => 0])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('rate_per_usd');
    }

    public function test_a_three_decimal_currency_must_round_to_amounts_stripe_accepts(): void
    {
        $this->actingAsAdmin();
        $url = route('v1.admin.currencies.update', Currency::factory()->kwd()->create());

        $this->withToken('token')->patchJson($url, ['rounding_multiple' => 5])->assertUnprocessable()->assertJsonValidationErrors('rounding_multiple');
        $this->withToken('token')->patchJson($url, ['rounding_multiple' => 50])->assertOk();
    }

    public function test_shipping_staff_update_a_region_fee_and_activation(): void
    {
        $this->actingAsStaff(['shipping' => 'edit']);
        $region = Region::factory()->create(['shipping_fee_cents' => 1000]);

        $this->patchJson(route('v1.admin.regions.update', $region), [
            'shipping_fee_cents' => 1500,
            'is_active' => false,
            'delivery_estimate_ar' => '٢-٤ أيام',
        ])
            ->assertOk()
            ->assertJsonPath('data.shipping_fee_cents', 1500)
            ->assertJsonPath('data.is_active', false);

        $this->assertEquals(['shipping_fee_cents' => 1000, 'is_active' => true], array_intersect_key(
            AuditLog::where('action', 'region.updated')->sole()->changes['old'],
            ['shipping_fee_cents' => 0, 'is_active' => 0],
        ));
    }

    public function test_the_regions_list_can_be_filtered_by_market(): void
    {
        $this->actingAsAdmin();
        Region::factory()->for(Market::factory())->create(['code' => 'AE']);
        Region::factory()->for(Market::factory()->syria())->create(['code' => 'SY-DI']);

        $this->getJson(route('v1.admin.regions.index', ['market' => 'sy']))
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.code', 'SY-DI');
    }

    public function test_shipping_staff_set_the_free_shipping_threshold_but_not_store_settings(): void
    {
        $this->actingAsStaff(['shipping' => 'edit']);
        $market = Market::factory()->create();

        $this->patchJson(route('v1.admin.markets.update', $market), ['free_shipping_threshold_cents' => 20000])
            ->assertOk()
            ->assertJsonPath('data.free_shipping_threshold_cents', 20000);

        $this->patchJson(route('v1.admin.markets.update', $market), ['whatsapp_number' => '+971500000000'])
            ->assertForbidden();
    }

    public function test_only_one_market_is_the_default(): void
    {
        $this->actingAsAdmin();
        $gcc = Market::factory()->create(['is_default' => true]);
        $syria = Market::factory()->syria()->create(['is_default' => false]);

        $this->patchJson(route('v1.admin.markets.update', $syria), ['is_default' => true])->assertOk();

        $this->assertTrue($syria->refresh()->is_default);
        $this->assertFalse($gcc->refresh()->is_default);
    }
}
