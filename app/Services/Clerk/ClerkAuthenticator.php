<?php

namespace App\Services\Clerk;

use App\Exceptions\ApiException;
use App\Exceptions\InvalidClerkTokenException;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Request;

/**
 * Resolves the user of the "clerk" auth guard from the request's Bearer session token.
 * The local user is created from the Clerk Backend API on their first authenticated request.
 */
class ClerkAuthenticator
{
    /**
     * Request attribute holding the verified session token claims.
     */
    public const CLAIMS_ATTRIBUTE = 'clerk.claims';

    public function __construct(
        private readonly ClerkTokenVerifier $verifier,
        private readonly ClerkClient $client,
        private readonly ClerkUserSync $userSync,
    ) {}

    /**
     * @throws ApiException when the account is disabled, its email belongs to another account, or Clerk is down
     */
    public function authenticate(Request $request): ?User
    {
        $token = $request->bearerToken();

        if ($token === null || $token === '') {
            return null;
        }

        try {
            $claims = $this->verifier->verify($token);
            $user = User::withTrashed()->where('clerk_id', $claims['sub'])->first()
                ?? $this->userSync->sync($this->client->user($claims['sub']));
        } catch (InvalidClerkTokenException) {
            return null;
        } catch (UniqueConstraintViolationException) {
            throw new ApiException('email_in_use', __('This email belongs to another account. Verify your email, then sign in again.'), 409);
        } catch (ConnectionException|RequestException $exception) {
            // The Clerk account was deleted while its last token was still valid.
            if ($exception instanceof RequestException && $exception->response->notFound()) {
                return null;
            }

            report($exception);

            throw new ApiException('auth_unavailable', __('Sign-in is temporarily unavailable. Please try again shortly.'), 503);
        }

        $request->attributes->set(self::CLAIMS_ATTRIBUTE, $claims);

        if ($user->trashed()) {
            return null;
        }

        if (! $user->isActive()) {
            throw new ApiException('account_disabled', __('This account has been disabled.'), 403);
        }

        return $user;
    }
}
