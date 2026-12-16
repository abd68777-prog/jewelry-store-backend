<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\Clerk\ClerkClient;
use App\Services\Clerk\ClerkUserSync;
use App\Services\Clerk\ClerkWebhookVerifier;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Keeps local users in step with Clerk: user.created / user.updated sync identity, user.deleted erases it.
 *
 * Deliveries can be late or out of order, so the event only says which user changed: the current user is read
 * from Clerk. Otherwise an old event could recreate a deleted account or bring back its erased data.
 */
class ClerkWebhookController extends Controller
{
    public function __construct(
        private readonly ClerkClient $client,
        private readonly ClerkUserSync $userSync,
    ) {}

    public function __invoke(Request $request, ClerkWebhookVerifier $verifier): Response
    {
        $verifier->verify($request);

        $clerkId = (string) $request->input('data.id');

        match ($request->string('type')->value()) {
            'user.created', 'user.updated' => $this->syncCurrentUser($clerkId),
            'user.deleted' => $this->userSync->delete($clerkId),
            default => null,
        };

        return response()->noContent();
    }

    private function syncCurrentUser(string $clerkId): void
    {
        try {
            $this->userSync->sync($this->client->user($clerkId));
        } catch (RequestException $exception) {
            if (! $exception->response->notFound()) {
                throw $exception;
            }

            $this->userSync->delete($clerkId);
        }
    }
}
