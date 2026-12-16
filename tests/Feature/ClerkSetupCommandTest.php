<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ClerkSetupCommandTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.clerk.frontend_api_url' => 'https://clerk.jewelry.test',
            'services.clerk.api_url' => 'https://api.clerk.test/v1',
            'services.clerk.secret_key' => 'sk_test_secret',
            'services.clerk.webhook_secret' => 'whsec_secret',
            'services.clerk.authorized_parties' => ['https://store.jewelry.test'],
        ]);
        Http::preventStrayRequests();
        User::factory()->admin()->create();
    }

    public function test_a_complete_setup_passes(): void
    {
        $this->fakeKeys('ins_1', 'ins_1');

        $this->artisan('clerk:check')->assertSuccessful();
    }

    public function test_the_webhook_secret_is_optional(): void
    {
        $this->fakeKeys('ins_1', 'ins_1');
        config(['services.clerk.webhook_secret' => null]);

        $this->artisan('clerk:check')->expectsOutputToContain('CLERK_WEBHOOK_SECRET')->assertSuccessful();
    }

    public function test_keys_from_two_instances_fail(): void
    {
        $this->fakeKeys('ins_1', 'ins_2');

        $this->artisan('clerk:check')->expectsOutputToContain('do not match')->assertFailed();
    }

    public function test_missing_settings_fail_without_calling_clerk(): void
    {
        Http::fake();
        config(['services.clerk.secret_key' => null]);

        $this->artisan('clerk:check')->assertFailed();

        Http::assertNothingSent();
    }

    private function fakeKeys(string $frontendKeyId, string $backendKeyId): void
    {
        Http::fake([
            'https://clerk.jewelry.test/.well-known/jwks.json' => Http::response(['keys' => [['kid' => $frontendKeyId]]]),
            'https://api.clerk.test/v1/jwks' => Http::response(['keys' => [['kid' => $backendKeyId]]]),
        ]);
    }
}
