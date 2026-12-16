<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\User;
use Firebase\JWT\JWT;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ClerkAuthenticationTest extends TestCase
{
    use RefreshDatabase;

    private const ISSUER = 'https://clerk.jewelry.test';

    private const STORE_ORIGIN = 'https://store.jewelry.test';

    private const JWKS_URL = self::ISSUER.'/.well-known/jwks.json';

    private const CLERK_USER_ID = 'user_2abcDEFghiJKLmnoPQRstuVWxyz';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.clerk.frontend_api_url' => self::ISSUER,
            'services.clerk.api_url' => 'https://api.clerk.test/v1',
            'services.clerk.secret_key' => 'sk_test_secret',
            'services.clerk.authorized_parties' => [self::STORE_ORIGIN],
        ]);

        Http::preventStrayRequests();
    }

    public function test_the_first_request_creates_the_local_user_from_clerk(): void
    {
        $this->fakeClerk();

        $response = $this->withToken($this->token())->getJson(route('v1.store.me.show'));

        $response->assertOk()
            ->assertJsonPath('data.name', 'Lina Haddad')
            ->assertJsonPath('data.email', 'lina@example.com')
            ->assertJsonPath('data.email_verified', true)
            ->assertJsonPath('data.role', 'customer')
            ->assertJsonPath('data.customer_type', 'retail')
            ->assertJsonPath('data.profile_complete', false);

        $this->assertDatabaseHas('users', ['clerk_id' => self::CLERK_USER_ID, 'email' => 'lina@example.com']);
        Http::assertSent(fn (HttpRequest $request): bool => $request->url() === 'https://api.clerk.test/v1/users/'.self::CLERK_USER_ID
            && $request->hasHeader('Authorization', 'Bearer sk_test_secret'));
    }

    public function test_a_known_user_is_resolved_without_calling_the_clerk_api(): void
    {
        $this->fakeClerk();
        $user = User::factory()->create(['clerk_id' => self::CLERK_USER_ID]);

        $this->withToken($this->token())->getJson(route('v1.store.me.show'))
            ->assertOk()
            ->assertJsonPath('data.id', $user->id);

        Http::assertNotSent(fn (HttpRequest $request): bool => str_contains($request->url(), '/users/'));
    }

    public function test_an_owner_seeded_by_email_is_linked_on_first_sign_in(): void
    {
        $this->fakeClerk();
        $owner = User::factory()->admin()->withoutClerkAccount()->create(['email' => 'lina@example.com']);

        $this->withToken($this->token())->getJson(route('v1.store.me.show'))
            ->assertOk()
            ->assertJsonPath('data.id', $owner->id)
            ->assertJsonPath('data.role', 'admin');

        $this->assertSame(self::CLERK_USER_ID, $owner->refresh()->clerk_id);
        $this->assertSame(UserRole::Admin, $owner->role);
        $this->assertDatabaseCount('users', 1);
    }

    public function test_an_unverified_clerk_email_does_not_take_over_a_seeded_account(): void
    {
        $this->fakeClerk(emailVerification: 'unverified');
        User::factory()->admin()->withoutClerkAccount()->create(['email' => 'lina@example.com']);

        $this->withToken($this->token())->getJson(route('v1.store.me.show'))
            ->assertServerError();

        $this->assertDatabaseMissing('users', ['clerk_id' => self::CLERK_USER_ID]);
    }

    /**
     * @param  array<string, mixed>  $claims
     */
    #[DataProvider('invalidTokenProvider')]
    public function test_invalid_tokens_are_rejected(array $claims, string $keyFile): void
    {
        $this->fakeClerk();
        User::factory()->create(['clerk_id' => self::CLERK_USER_ID]);

        $this->withToken($this->token($claims, $keyFile))->getJson(route('v1.store.me.show'))
            ->assertUnauthorized()
            ->assertJsonPath('code', 'unauthenticated');
    }

    /**
     * @return array<string, array{array<string, mixed>, string}>
     */
    public static function invalidTokenProvider(): array
    {
        return [
            'expired' => [['exp' => time() - 60], 'clerk-signing-key.pem'],
            'not yet valid' => [['nbf' => time() + 120], 'clerk-signing-key.pem'],
            'foreign issuer' => [['iss' => 'https://evil.clerk.accounts.dev'], 'clerk-signing-key.pem'],
            'unauthorized party' => [['azp' => 'https://evil.example'], 'clerk-signing-key.pem'],
            'forged signature' => [[], 'clerk-rotated-key.pem'],
        ];
    }

    public function test_a_malformed_token_is_rejected(): void
    {
        $this->fakeClerk();

        $this->withToken('not-a-jwt')->getJson(route('v1.store.me.show'))
            ->assertUnauthorized();
    }

    public function test_rotated_signing_keys_are_fetched_once_the_cached_set_is_stale(): void
    {
        Http::fake([
            self::JWKS_URL => Http::sequence()
                ->push(['keys' => [$this->jwk('clerk-signing-key.pem', 'old-key')]])
                ->push(['keys' => [$this->jwk('clerk-rotated-key.pem', 'new-key')]]),
        ]);
        User::factory()->create(['clerk_id' => self::CLERK_USER_ID]);

        $this->withToken($this->token([], 'clerk-signing-key.pem', 'old-key'))->getJson(route('v1.store.me.show'))->assertOk();

        $this->app['auth']->forgetGuards();

        $this->withToken($this->token([], 'clerk-rotated-key.pem', 'new-key'))->getJson(route('v1.store.me.show'))->assertOk();

        Http::assertSentCount(2);
    }

    public function test_a_disabled_account_is_forbidden(): void
    {
        $this->fakeClerk();
        User::factory()->disabled()->create(['clerk_id' => self::CLERK_USER_ID]);

        $this->withToken($this->token())->getJson(route('v1.store.me.show'))
            ->assertForbidden()
            ->assertJsonPath('code', 'account_disabled');
    }

    public function test_a_deleted_account_is_not_recreated(): void
    {
        $this->fakeClerk();
        User::factory()->create(['clerk_id' => self::CLERK_USER_ID])->delete();

        $this->withToken($this->token())->getJson(route('v1.store.me.show'))
            ->assertUnauthorized();

        $this->assertDatabaseCount('users', 1);
    }

    public function test_the_customer_can_update_phone_and_locale(): void
    {
        $user = User::factory()->create(['phone' => null, 'locale' => 'ar']);

        $this->actingAs($user, 'clerk')
            ->patchJson(route('v1.store.me.update'), ['phone' => '+963944123456', 'locale' => 'en'])
            ->assertOk()
            ->assertJsonPath('data.phone', '+963944123456')
            ->assertJsonPath('data.locale', 'en')
            ->assertJsonPath('data.profile_complete', true);
    }

    public function test_the_profile_update_cannot_change_role_or_identity(): void
    {
        $user = User::factory()->create(['email' => 'lina@example.com']);

        $this->actingAs($user, 'clerk')
            ->patchJson(route('v1.store.me.update'), ['role' => 'admin', 'email' => 'other@example.com', 'locale' => 'en'])
            ->assertOk();

        $user->refresh();
        $this->assertSame(UserRole::Customer, $user->role);
        $this->assertSame('lina@example.com', $user->email);
    }

    public function test_an_invalid_phone_is_rejected(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user, 'clerk')
            ->patchJson(route('v1.store.me.update'), ['phone' => '0944123456', 'locale' => 'fr'])
            ->assertUnprocessable()
            ->assertJsonPath('code', 'validation_failed')
            ->assertJsonValidationErrors(['phone', 'locale']);
    }

    private function fakeClerk(string $emailVerification = 'verified'): void
    {
        Http::fake([
            self::JWKS_URL => Http::response(['keys' => [$this->jwk('clerk-signing-key.pem', 'test-key')]]),
            'https://api.clerk.test/v1/users/*' => Http::response([
                'id' => self::CLERK_USER_ID,
                'first_name' => 'Lina',
                'last_name' => 'Haddad',
                'username' => null,
                'primary_email_address_id' => 'idn_primary',
                'email_addresses' => [
                    ['id' => 'idn_old', 'email_address' => 'old@example.com', 'verification' => ['status' => 'verified']],
                    ['id' => 'idn_primary', 'email_address' => 'Lina@Example.com', 'verification' => ['status' => $emailVerification]],
                ],
                'primary_phone_number_id' => null,
                'phone_numbers' => [],
            ]),
        ]);
    }

    /**
     * @param  array<string, mixed>  $claims
     */
    private function token(array $claims = [], string $keyFile = 'clerk-signing-key.pem', string $keyId = 'test-key'): string
    {
        $now = time();

        return JWT::encode($claims + [
            'iss' => self::ISSUER,
            'sub' => self::CLERK_USER_ID,
            'azp' => self::STORE_ORIGIN,
            'sid' => 'sess_123',
            'iat' => $now,
            'nbf' => $now - 10,
            'exp' => $now + 60,
        ], $this->privateKey($keyFile), 'RS256', $keyId);
    }

    /**
     * @return array<string, string>
     */
    private function jwk(string $keyFile, string $keyId): array
    {
        $details = openssl_pkey_get_details(openssl_pkey_get_private($this->privateKey($keyFile)));

        return [
            'kty' => 'RSA',
            'alg' => 'RS256',
            'use' => 'sig',
            'kid' => $keyId,
            'n' => JWT::urlsafeB64Encode($details['rsa']['n']),
            'e' => JWT::urlsafeB64Encode($details['rsa']['e']),
        ];
    }

    private function privateKey(string $keyFile): string
    {
        return file_get_contents(base_path('tests/Fixtures/'.$keyFile));
    }
}
