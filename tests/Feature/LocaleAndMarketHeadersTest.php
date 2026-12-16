<?php

namespace Tests\Feature;

use App\Models\Market;
use App\Services\MarketContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * Request language (FR-L10N-01, FR-L10N-03), market header (FR-MKT-05), CORS and rate limiting (FR-API-04).
 */
class LocaleAndMarketHeadersTest extends TestCase
{
    use RefreshDatabase;

    public function test_errors_are_in_arabic_by_default(): void
    {
        $this->getJson(route('v1.store.me.show'), ['Accept-Language' => ''])
            ->assertUnauthorized()
            ->assertHeader('Content-Language', 'ar')
            ->assertJsonPath('message', 'يرجى تسجيل الدخول للمتابعة.');
    }

    public function test_errors_follow_accept_language(): void
    {
        $this->getJson(route('v1.store.me.show'), ['Accept-Language' => 'en-US,en;q=0.9'])
            ->assertUnauthorized()
            ->assertHeader('Content-Language', 'en')
            ->assertJsonPath('message', 'Please sign in to continue.');
    }

    public function test_validation_messages_are_translated(): void
    {
        $this->actingAsCustomer();

        $this->patchJson(route('v1.store.me.update'), ['locale' => 'fr'], ['Accept-Language' => 'ar'])
            ->assertUnprocessable()
            ->assertJsonPath('message', 'البيانات المدخلة غير صحيحة.')
            ->assertJsonPath('errors.locale.0', 'القيمة المختارة في اللغة غير صالحة.');
    }

    public function test_an_unsupported_language_falls_back_to_arabic(): void
    {
        $this->getJson('/api/v1/nothing-here', ['Accept-Language' => 'fr'])
            ->assertNotFound()
            ->assertHeader('Content-Language', 'ar');
    }

    public function test_the_market_header_selects_the_request_market(): void
    {
        Market::factory()->create(['is_default' => true]);
        Market::factory()->syria()->create(['is_default' => false]);
        Route::middleware('api')->get('/api/test-market', fn (MarketContext $context) => ['market' => $context->market()->code]);

        $this->getJson('/api/test-market')->assertJsonPath('market', 'GCC');
        $this->getJson('/api/test-market', ['X-Market' => 'sy'])->assertJsonPath('market', 'SY');
        $this->getJson('/api/test-market', ['X-Market' => 'EU'])
            ->assertStatus(400)
            ->assertJsonPath('code', 'invalid_market');
    }

    public function test_cors_allows_only_the_store_and_dashboard_origins(): void
    {
        config(['cors.allowed_origins' => ['https://store.example', 'https://admin.example']]);

        $this->options(route('v1.store.markets.index'), [], [
            'Origin' => 'https://store.example',
            'Access-Control-Request-Method' => 'GET',
        ])->assertHeader('Access-Control-Allow-Origin', 'https://store.example');

        $this->options(route('v1.store.markets.index'), [], [
            'Origin' => 'https://evil.example',
            'Access-Control-Request-Method' => 'GET',
        ])->assertHeaderMissing('Access-Control-Allow-Origin');
    }

    public function test_the_api_is_rate_limited(): void
    {
        Market::factory()->create();

        $this->getJson(route('v1.store.markets.index'))
            ->assertOk()
            ->assertHeader('X-RateLimit-Limit', 120);
    }
}
