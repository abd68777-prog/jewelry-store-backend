<?php

namespace Tests\Feature;

use App\Models\Market;
use App\Models\Setting;
use App\Services\StoreSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Store settings for the admin (FR-SET-01..04).
 */
class StoreSettingsApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_defaults_are_returned_before_anything_is_saved(): void
    {
        $this->actingAsAdmin();

        $this->getJson(route('v1.admin.settings.show'))
            ->assertOk()
            ->assertJsonPath('data.sham_cash.receipt_deadline_hours', 48)
            ->assertJsonPath('data.wholesale.default_min_quantity', 6)
            ->assertJsonPath('data.stripe.secret_key', false);
    }

    public function test_the_admin_updates_settings_and_the_change_is_audited(): void
    {
        $admin = $this->actingAsAdmin();

        $this->patchJson(route('v1.admin.settings.update'), ['settings' => [
            'store' => ['name_en' => 'Lulu Jewels', 'social_links' => ['instagram' => 'https://instagram.com/lulu']],
            'sham_cash' => ['account_number' => '0933123456', 'receipt_deadline_hours' => 24],
        ]])
            ->assertOk()
            ->assertJsonPath('data.store.name_en', 'Lulu Jewels')
            ->assertJsonPath('data.sham_cash.receipt_deadline_hours', 24)
            ->assertJsonPath('data.store.social_links.instagram', 'https://instagram.com/lulu');

        $this->assertSame(24, app(StoreSettings::class)->get('sham_cash.receipt_deadline_hours'));
        $this->assertDatabaseHas('audit_logs', ['action' => 'settings.updated', 'user_id' => $admin->id]);
    }

    public function test_secrets_are_encrypted_at_rest_and_never_returned(): void
    {
        $this->actingAsAdmin();

        $this->patchJson(route('v1.admin.settings.update'), ['settings' => ['stripe' => ['secret_key' => 'sk_test_abc123']]])
            ->assertOk()
            ->assertJsonPath('data.stripe.secret_key', true)
            ->assertDontSee('sk_test_abc123');

        $this->assertStringNotContainsString('sk_test_abc123', Setting::where('key', 'stripe.secret_key')->value('value'));
        $this->assertSame('sk_test_abc123', app(StoreSettings::class)->get('stripe.secret_key'));
        $this->assertDatabaseMissing('audit_logs', ['changes' => '%sk_test_abc123%']);
    }

    public function test_invalid_and_unknown_settings_are_rejected(): void
    {
        $this->actingAsAdmin();

        $this->patchJson(route('v1.admin.settings.update'), ['settings' => [
            'sham_cash' => ['receipt_deadline_hours' => 0],
            'stripe' => ['secret_key' => 'pk_live_wrong_kind'],
        ]])->assertUnprocessable()->assertJsonValidationErrors([
            'settings.sham_cash.receipt_deadline_hours',
            'settings.stripe.secret_key',
        ]);

        $this->patchJson(route('v1.admin.settings.update'), ['settings' => ['store' => ['unknown' => 'x']]])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('settings');
    }

    public function test_the_storefront_bootstrap_only_exposes_public_settings(): void
    {
        app(StoreSettings::class)->update(['store.name_en' => 'Lulu Jewels', 'sham_cash.account_number' => '0933123456']);
        Market::factory()->create();

        $this->getJson(route('v1.store.bootstrap'))
            ->assertOk()
            ->assertJsonPath('data.settings.store.name_en', 'Lulu Jewels')
            ->assertJsonMissingPath('data.settings.sham_cash.account_number')
            ->assertJsonMissingPath('data.settings.stripe.secret_key');
    }
}
