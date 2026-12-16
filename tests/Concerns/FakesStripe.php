<?php

namespace Tests\Concerns;

use Illuminate\Testing\TestResponse;
use Stripe\ApiRequestor;

trait FakesStripe
{
    protected FakeStripeServer $stripe;

    protected function fakeStripe(): void
    {
        config(['services.stripe.secret' => 'sk_test_fake', 'services.stripe.webhook_secret' => 'whsec_fake']);

        ApiRequestor::setHttpClient($this->stripe = new FakeStripeServer);
        $this->beforeApplicationDestroyed(fn () => ApiRequestor::setHttpClient(null));
    }

    /**
     * Deliver a signed event the way Stripe does.
     *
     * @param  array<string, mixed>  $session
     */
    protected function sendStripeEvent(string $type, array $session, string $eventId = 'evt_1', string $secret = 'whsec_fake'): TestResponse
    {
        $payload = json_encode(['id' => $eventId, 'object' => 'event', 'type' => $type, 'data' => ['object' => $session]]);
        $timestamp = now()->getTimestamp();
        $signature = hash_hmac('sha256', "{$timestamp}.{$payload}", $secret);

        return $this->call('POST', route('v1.webhooks.stripe'), server: [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_STRIPE_SIGNATURE' => "t={$timestamp},v1={$signature}",
        ], content: $payload);
    }
}
