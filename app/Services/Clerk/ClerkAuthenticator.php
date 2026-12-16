<?php

namespace App\Services\Clerk;

use App\Exceptions\ApiException;
use App\Exceptions\InvalidClerkTokenException;
use App\Models\User;
use Illuminate\Http\Request;

/**
 * Resolves the user of the "clerk" auth guard from the request's Bearer session token.
 * The local user is created from the Clerk Backend API on their first authenticated request.
 */
class ClerkAuthenticator
{
    public function __construct(
        private readonly ClerkTokenVerifier $verifier,
        private readonly ClerkClient $client,
        private readonly ClerkUserSync $userSync,
    ) {}

    /**
     * @throws ApiException when the account has been disabled by an admin
     */
    public function authenticate(Request $request): ?User
    {
        $token = $request->bearerToken();

        if ($token === null || $token === '') {
            return null;
        }

        try {
            $clerkUserId = $this->verifier->verify($token)['sub'];
        } catch (InvalidClerkTokenException) {
            return null;
        }

        $user = User::withTrashed()->where('clerk_id', $clerkUserId)->first()
            ?? $this->userSync->sync($this->client->user($clerkUserId));

        if ($user->trashed()) {
            return null;
        }

        if (! $user->isActive()) {
            throw new ApiException('account_disabled', __('This account has been disabled.'), 403);
        }

        return $user;
    }
}
