<?php

namespace App\Services\Clerk;

use App\Exceptions\ApiException;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Verifies the Svix signature Clerk attaches to webhook deliveries.
 */
class ClerkWebhookVerifier
{
    private const TOLERANCE_SECONDS = 300;

    /**
     * @throws ApiException when the signature is missing, stale or invalid
     */
    public function verify(Request $request): void
    {
        $messageId = $request->header('svix-id');
        $timestamp = $request->header('svix-timestamp');
        $signatures = $request->header('svix-signature');

        if (! $messageId || ! $timestamp || ! $signatures || ! ctype_digit($timestamp)) {
            throw $this->invalid();
        }

        if (abs(now()->getTimestamp() - (int) $timestamp) > self::TOLERANCE_SECONDS) {
            throw $this->invalid();
        }

        $secret = base64_decode(Str::after((string) config('services.clerk.webhook_secret'), 'whsec_'), true);

        if ($secret === false || $secret === '') {
            throw $this->invalid();
        }

        $expected = base64_encode(hash_hmac('sha256', "{$messageId}.{$timestamp}.{$request->getContent()}", $secret, true));

        foreach (explode(' ', $signatures) as $versionedSignature) {
            [$version, $signature] = array_pad(explode(',', $versionedSignature, 2), 2, '');

            if ($version === 'v1' && hash_equals($expected, $signature)) {
                return;
            }
        }

        throw $this->invalid();
    }

    private function invalid(): ApiException
    {
        return new ApiException('invalid_signature', __('The webhook signature is invalid.'), 400);
    }
}
