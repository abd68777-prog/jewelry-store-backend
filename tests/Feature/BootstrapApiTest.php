<?php

namespace Tests\Feature;

use App\Models\Currency;
use App\Models\Market;
use App\Models\Region;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Market suggestion on first visit (FR-MKT-01..03, TS-01) and the storefront bootstrap payload.
 */
class BootstrapApiTest extends TestCase
{
    use RefreshDatabase;

    private Market $gcc;

    private Market $syria;

    protected function setUp(): void
    {
        parent::setUp();

        $this->gcc = Market::factory()->create(['is_default' => true]);
        $this->syria = Market::factory()->syria()->create(['is_default' => false]);

        Region::factory()->for($this->gcc)->for(Currency::factory()->state(['code' => 'SAR']))->create(['code' => 'SA']);
        Region::factory()->for($this->syria)->for(Currency::factory()->syp())->create(['code' => 'SY-DI', 'type' => 'governorate']);
    }

    public function test_a_gcc_visitor_gets_the_gcc_market_with_their_country_and_currency(): void
    {
        $this->getJson(route('v1.store.bootstrap'), ['CF-IPCountry' => 'SA'])
            ->assertOk()
            ->assertJsonPath('data.suggested', ['market' => 'GCC', 'region' => 'SA', 'currency' => 'SAR', 'source' => 'ip'])
            ->assertJsonCount(2, 'data.markets');
    }

    public function test_a_syrian_visitor_gets_the_syria_market(): void
    {
        $this->getJson(route('v1.store.bootstrap'), ['CF-IPCountry' => 'SY'])
            ->assertOk()
            ->assertJsonPath('data.suggested.market', 'SY')
            ->assertJsonPath('data.suggested.source', 'ip');
    }

    public function test_a_visitor_outside_both_markets_gets_the_default_market(): void
    {
        $this->getJson(route('v1.store.bootstrap'), ['CF-IPCountry' => 'US'])
            ->assertOk()
            ->assertJsonPath('data.suggested.market', 'GCC')
            ->assertJsonPath('data.suggested.source', 'default');
    }

    public function test_the_market_chosen_in_the_browser_wins_over_the_ip(): void
    {
        $this->getJson(route('v1.store.bootstrap'), ['CF-IPCountry' => 'SA', 'X-Market' => 'SY'])
            ->assertOk()
            ->assertJsonPath('data.suggested.market', 'SY')
            ->assertJsonPath('data.suggested.source', 'client');
    }

    public function test_the_market_saved_on_the_account_wins_over_the_ip(): void
    {
        $user = User::factory()->create(['last_market_id' => $this->syria->id]);

        $this->actingAs($user, 'clerk')
            ->withToken('ignored-by-acting-as')
            ->getJson(route('v1.store.bootstrap'), ['CF-IPCountry' => 'AE'])
            ->assertOk()
            ->assertJsonPath('data.suggested.market', 'SY')
            ->assertJsonPath('data.suggested.source', 'account');
    }

    public function test_a_customer_saves_the_chosen_market_on_the_account(): void
    {
        $customer = $this->actingAsCustomer();

        $this->patchJson(route('v1.store.me.update'), ['market' => 'sy'])
            ->assertOk()
            ->assertJsonPath('data.market', 'SY');

        $this->assertSame($this->syria->id, $customer->refresh()->last_market_id);
    }
}
