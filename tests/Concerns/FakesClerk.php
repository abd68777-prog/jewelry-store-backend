<?php

namespace Tests\Concerns;

use Firebase\JWT\JWT;
use Illuminate\Support\Facades\Http;

/**
 * Signs Clerk-like session tokens with a test key and fakes Clerk's HTTP API.
 */
trait FakesClerk
{
    private const ISSUER = 'https://clerk.jewelry.test';

    private const STORE_ORIGIN = 'https://store.jewelry.test';

    private const JWKS_URL = self::ISSUER.'/.well-known/jwks.json';

    private const CLERK_USER_ID = 'user_2abcDEFghiJKLmnoPQRstuVWxyz';

    protected function setUpFakesClerk(): void
    {
        config([
            'services.clerk.frontend_api_url' => self::ISSUER,
            'services.clerk.api_url' => 'https://api.clerk.test/v1',
            'services.clerk.secret_key' => 'sk_test_secret',
            'services.clerk.authorized_parties' => [self::STORE_ORIGIN],
        ]);

        Http::preventStrayRequests();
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
