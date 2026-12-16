<?php

namespace App\Services\Payments;

use App\Exceptions\ApiException;
use App\Services\StoreSettings;
use Stripe\Checkout\Session;
use Stripe\Event;
use Stripe\Exception\ApiErrorException;
use Stripe\Exception\InvalidRequestException;
use Stripe\Exception\SignatureVerificationException;
use Stripe\Exception\UnexpectedValueException;
use Stripe\HttpClient\CurlClient;
use Stripe\StripeClient;
use Stripe\Webhook;

/**
 * The Stripe API calls the store makes. Keys come from the dashboard settings, or from the environment until the
 * owner sets them there (FR-PAY-08, FR-SET-02).
 */
class StripeGateway
{
    private const TIMEOUT_SECONDS = 20;

    public function __construct(private readonly StoreSettings $settings) {}

    /**
     * @param  array<string, mixed>  $parameters
     *
     * @throws ApiException payment_unavailable
     */
    public function createSession(array $parameters): Session
    {
        return $this->attempt(fn (StripeClient $stripe) => $stripe->checkout->sessions->create($parameters));
    }

    /**
     * A single-use discount for one order.
     *
     * @throws ApiException payment_unavailable
     */
    public function createDiscount(int $amount, string $currency, string $name): string
    {
        return $this->attempt(fn (StripeClient $stripe) => $stripe->coupons->create([
            'amount_off' => $amount,
            'currency' => $currency,
            'duration' => 'once',
            'max_redemptions' => 1,
            'name' => mb_substr($name, 0, 40),
        ]))->id;
    }

    /**
     * Close a session so it can no longer be paid, and return its final state: "expired", or "complete" when the
     * customer finished first. Null when Stripe does not know it (the keys now belong to another account).
     *
     * @throws ApiException payment_unavailable
     */
    public function closeSession(string $sessionId): ?Session
    {
        return $this->attempt(function (StripeClient $stripe) use ($sessionId): ?Session {
            try {
                $session = $stripe->checkout->sessions->retrieve($sessionId);
            } catch (InvalidRequestException $exception) {
                return $exception->getHttpStatus() === 404 ? null : throw $exception;
            }

            if ($session->status !== Session::STATUS_OPEN) {
                return $session;
            }

            try {
                return $stripe->checkout->sessions->expire($sessionId);
            } catch (InvalidRequestException) {
                // Paid or expired between the two calls.
                return $stripe->checkout->sessions->retrieve($sessionId);
            }
        });
    }

    /**
     * The payment's page in the Stripe dashboard (FR-PAY-09).
     */
    public function dashboardUrl(string $paymentIntentId): string
    {
        return 'https://dashboard.stripe.com/'.(str_contains($this->secretKey(), '_test_') ? 'test/' : '').'payments/'.$paymentIntentId;
    }

    /**
     * @throws ApiException invalid_signature
     */
    public function webhookEvent(string $payload, string $signature): Event
    {
        $secret = (string) ($this->settings->get('stripe.webhook_secret') ?? config('services.stripe.webhook_secret'));

        try {
            if ($secret !== '') {
                return Webhook::constructEvent($payload, $signature, $secret);
            }
        } catch (SignatureVerificationException|UnexpectedValueException) {
            // Answered below.
        }

        throw new ApiException('invalid_signature', __('The webhook signature is invalid.'), 400);
    }

    /**
     * @template T
     *
     * @param  callable(StripeClient): T  $call
     * @return T
     */
    private function attempt(callable $call): mixed
    {
        $secret = $this->secretKey();

        try {
            if ($secret !== '') {
                CurlClient::instance()->setTimeout(self::TIMEOUT_SECONDS);

                return $call(new StripeClient(['api_key' => $secret, 'max_network_retries' => 2]));
            }
        } catch (ApiErrorException $exception) {
            report($exception);
        }

        throw new ApiException('payment_unavailable', __('Payment is temporarily unavailable. Please try again shortly.'), 503);
    }

    private function secretKey(): string
    {
        return (string) ($this->settings->get('stripe.secret_key') ?? config('services.stripe.secret'));
    }
}
