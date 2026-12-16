<?php

namespace App\Services\Clerk;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;

/**
 * Minimal Clerk Backend API client.
 */
class ClerkClient
{
    /**
     * Fetch a Clerk user object (same shape as the data of user.* webhook events).
     *
     * @return array<string, mixed>
     */
    public function user(string $clerkUserId): array
    {
        return $this->request()
            ->get($this->url('/users/'.rawurlencode($clerkUserId)))
            ->throw()
            ->json();
    }

    /**
     * The instance's signing keys as seen with the secret key.
     *
     * @return array{keys: list<array<string, string>>}
     */
    public function jwks(): array
    {
        return $this->request()->get($this->url('/jwks'))->throw()->json();
    }

    /**
     * Email a sign-up invitation (used for staff, FR-USR-01). Clerk's sign-up page lets the invitee set
     * their password; on first sign-in the local staff user is linked by the verified email.
     *
     * @return array<string, mixed> the Clerk invitation object
     */
    public function createInvitation(string $email, ?string $redirectUrl = null): array
    {
        return $this->request()
            ->post($this->url('/invitations'), array_filter([
                'email_address' => $email,
                'redirect_url' => $redirectUrl,
                'notify' => true,
                'ignore_existing' => true,
            ], fn (mixed $value): bool => $value !== null))
            ->throw()
            ->json();
    }

    private function request(): PendingRequest
    {
        return Http::withToken((string) config('services.clerk.secret_key'))
            ->acceptJson()
            ->timeout(config('services.clerk.timeout_seconds'))
            ->retry(2, 200, throw: false);
    }

    private function url(string $path): string
    {
        return rtrim((string) config('services.clerk.api_url'), '/').$path;
    }
}
