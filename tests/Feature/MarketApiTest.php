<?php

namespace Tests\Feature;

use App\Models\Currency;
use App\Models\Market;
use App\Models\Region;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MarketApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_lists_markets_with_their_active_regions_default_market_first(): void
    {
        $syria = Market::factory()->syria()->create();
        $gcc = Market::factory()->create();
        $aed = Currency::factory()->aed()->create();
        $syp = Currency::factory()->syp()->create();

        Region::factory()->for($gcc)->for($aed)->create(['code' => 'AE', 'name_en' => 'United Arab Emirates', 'sort_order' => 0]);
        Region::factory()->for($gcc)->for($aed)->inactive()->create(['code' => 'XX']);
        Region::factory()->for($syria)->for($syp)->create(['code' => 'SY-DI', 'type' => 'governorate']);

        $response = $this->getJson(route('v1.store.markets.index'));

        $response->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.code', 'GCC')
            ->assertJsonPath('data.0.payment_method', 'stripe')
            ->assertJsonPath('data.0.is_default', true)
            ->assertJsonCount(1, 'data.0.regions')
            ->assertJsonPath('data.0.regions.0.code', 'AE')
            ->assertJsonPath('data.0.regions.0.currency.code', 'AED')
            ->assertJsonPath('data.0.regions.0.currency.decimals', 2)
            ->assertJsonPath('data.1.code', 'SY')
            ->assertJsonPath('data.1.payment_method', 'sham_cash')
            ->assertJsonPath('data.1.regions.0.currency.code', 'SYP');
    }

    public function test_it_does_not_expose_exchange_rates(): void
    {
        $gcc = Market::factory()->create();
        Region::factory()->for($gcc)->for(Currency::factory()->aed())->create();

        $response = $this->getJson(route('v1.store.markets.index'));

        $response->assertOk()
            ->assertJsonMissingPath('data.0.regions.0.currency.rate_per_usd');
    }
}
