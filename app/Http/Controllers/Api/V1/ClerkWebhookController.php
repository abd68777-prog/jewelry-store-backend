<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\Clerk\ClerkUserSync;
use App\Services\Clerk\ClerkWebhookVerifier;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Keeps local users in step with Clerk: user.created / user.updated sync identity, user.deleted erases it.
 */
class ClerkWebhookController extends Controller
{
    public function __invoke(Request $request, ClerkWebhookVerifier $verifier, ClerkUserSync $userSync): Response
    {
        $verifier->verify($request);

        $data = $request->array('data');

        match ($request->string('type')->value()) {
            'user.created', 'user.updated' => $userSync->sync($data),
            'user.deleted' => $userSync->delete((string) ($data['id'] ?? '')),
            default => null,
        };

        return response()->noContent();
    }
}
