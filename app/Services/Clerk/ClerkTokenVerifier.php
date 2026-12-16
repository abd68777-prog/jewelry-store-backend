<?php

namespace App\Services\Clerk;

use App\Exceptions\InvalidClerkTokenException;
use DomainException;
use Firebase\JWT\JWK;
use Firebase\JWT\JWT;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use UnexpectedValueException;

/**
 * Verifies Clerk session tokens (RS256 JWTs) against the instance's cached JWKS.
 */
class ClerkTokenVerifier
{
    private const JWKS_CACHE_KEY = 'clerk:jwks';

    private const JWKS_REFRESH_LOCK_KEY = 'clerk:jwks:refreshed';

    private const CLOCK_SKEW_SECONDS = 5;

    /**
     * Verify the token and return its claims.
     *
     * @return array{sub: string, iss: string, exp: int, sid?: string, azp?: string}&array<string, mixed>
     *
     * @throws InvalidClerkTokenException
     */
    public function verify(string $token): array
    {
        $keyId = $this->keyId($token);
        $jwks = $this->jwks();

        if (! $this->containsKey($jwks, $keyId) && $this->mayRefreshJwks()) {
            $jwks = $this->jwks(refresh: true);
        }

        $keys = JWK::parseKeySet($jwks, 'RS256');
        JWT::$leeway = self::CLOCK_SKEW_SECONDS;

        try {
            $claims = (array) JWT::decode($token, $keys);
        } catch (UnexpectedValueException|DomainException|InvalidArgumentException $exception) {
            throw InvalidClerkTokenException::because($exception->getMessage());
        }

        $this->assertIssuer($claims);
        $this->assertAuthorizedParty($claims);

        if (! is_string($claims['sub'] ?? null) || $claims['sub'] === '') {
            throw InvalidClerkTokenException::because('missing subject');
        }

        return $claims;
    }

    private function keyId(string $token): string
    {
        try {
            $header = json_decode(JWT::urlsafeB64Decode(explode('.', $token)[0]), true);
        } catch (InvalidArgumentException) {
            $header = null;
        }

        if (! is_array($header) || ! is_string($header['kid'] ?? null)) {
            throw InvalidClerkTokenException::because('missing key id');
        }

        return $header['kid'];
    }

    /**
     * @return array{keys: list<array<string, string>>}
     */
    private function jwks(bool $refresh = false): array
    {
        if ($refresh) {
            Cache::forget(self::JWKS_CACHE_KEY);
        }

        return Cache::remember(
            self::JWKS_CACHE_KEY,
            config('services.clerk.jwks_cache_seconds'),
            fn (): array => Http::acceptJson()
                ->timeout(config('services.clerk.timeout_seconds'))
                ->retry(2, 200)
                ->get($this->issuer().'/.well-known/jwks.json')
                ->throw()
                ->json(),
        );
    }

    /**
     * @param  array{keys: list<array<string, string>>}  $jwks
     */
    private function containsKey(array $jwks, string $keyId): bool
    {
        return collect($jwks['keys'])->contains('kid', $keyId);
    }

    /**
     * Unknown key ids trigger at most one JWKS refetch per minute, so forged tokens cannot hammer Clerk.
     */
    private function mayRefreshJwks(): bool
    {
        return Cache::add(self::JWKS_REFRESH_LOCK_KEY, true, 60);
    }

    /**
     * @param  array<string, mixed>  $claims
     */
    private function assertIssuer(array $claims): void
    {
        if (($claims['iss'] ?? null) !== $this->issuer()) {
            throw InvalidClerkTokenException::because('unexpected issuer');
        }
    }

    /**
     * The azp claim holds the origin that requested the token; it must be one of our front ends.
     *
     * @param  array<string, mixed>  $claims
     */
    private function assertAuthorizedParty(array $claims): void
    {
        $authorizedParties = config('services.clerk.authorized_parties');

        if (isset($claims['azp']) && $authorizedParties !== [] && ! in_array($claims['azp'], $authorizedParties, true)) {
            throw InvalidClerkTokenException::because('unauthorized party');
        }
    }

    private function issuer(): string
    {
        return rtrim((string) config('services.clerk.frontend_api_url'), '/');
    }
}
