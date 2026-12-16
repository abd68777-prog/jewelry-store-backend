<?php

namespace Tests\Concerns;

use Stripe\HttpClient\ClientInterface;

/**
 * Stands in for the Stripe API behind the real SDK: keeps Checkout sessions in memory and records every request.
 */
class FakeStripeServer implements ClientInterface
{
    public bool $isDown = false;

    /** @var array<string, array<string, mixed>> */
    public array $sessions = [];

    /** @var list<array{method: string, path: string, params: array<string, mixed>}> */
    public array $requests = [];

    public function request($method, $absUrl, $headers, $params, $hasFile, $apiMode = 'v1', $maxNetworkRetries = null)
    {
        $path = (string) parse_url($absUrl, PHP_URL_PATH);
        $this->requests[] = ['method' => $method, 'path' => $path, 'params' => $params];

        if ($this->isDown) {
            return $this->error(500, 'Stripe is down.');
        }

        return match (true) {
            $path === '/v1/coupons' => $this->ok(['id' => 'coupon_'.count($this->requests), 'object' => 'coupon']),
            $path === '/v1/checkout/sessions' => $this->create($params),
            default => $this->existing(explode('/', $path)[4], str_ends_with($path, '/expire')),
        };
    }

    /**
     * Parameters of the requests sent to a path.
     *
     * @return list<array<string, mixed>>
     */
    public function sent(string $path): array
    {
        return array_column(array_filter($this->requests, fn (array $request): bool => $request['path'] === $path), 'params');
    }

    /**
     * The customer completes the payment page.
     *
     * @return array<string, mixed> the session
     */
    public function pay(string $sessionId, string $paymentStatus = 'paid'): array
    {
        return $this->sessions[$sessionId] = [
            ...$this->sessions[$sessionId],
            'status' => 'complete',
            'payment_status' => $paymentStatus,
            'payment_intent' => 'pi_'.$sessionId,
            'url' => null,
        ];
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array{0: string, 1: int, 2: array<string, string>}
     */
    private function create(array $params): array
    {
        $id = 'cs_test_'.(count($this->sessions) + 1);
        $items = array_sum(array_map(fn (array $line): int => $line['quantity'] * $line['price_data']['unit_amount'], $params['line_items']));
        $coupons = array_filter($this->requests, fn (array $request): bool => $request['path'] === '/v1/coupons');
        $discount = isset($params['discounts']) ? end($coupons)['params']['amount_off'] : 0;

        return $this->ok($this->sessions[$id] = [
            'id' => $id,
            'object' => 'checkout.session',
            'status' => 'open',
            'payment_status' => 'unpaid',
            'amount_total' => $items - $discount + $params['shipping_options'][0]['shipping_rate_data']['fixed_amount']['amount'],
            'currency' => $params['line_items'][0]['price_data']['currency'],
            'client_reference_id' => $params['client_reference_id'],
            'metadata' => $params['metadata'],
            'expires_at' => $params['expires_at'],
            'payment_intent' => null,
            'url' => "https://checkout.stripe.test/{$id}",
        ]);
    }

    /**
     * @return array{0: string, 1: int, 2: array<string, string>}
     */
    private function existing(string $id, bool $expire): array
    {
        if (! isset($this->sessions[$id])) {
            return $this->error(404, 'No such checkout session.');
        }

        if ($expire && $this->sessions[$id]['status'] !== 'open') {
            return $this->error(400, 'Only open sessions can be expired.');
        }

        if ($expire) {
            $this->sessions[$id] = [...$this->sessions[$id], 'status' => 'expired', 'url' => null];
        }

        return $this->ok($this->sessions[$id]);
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array{0: string, 1: int, 2: array<string, string>}
     */
    private function ok(array $body): array
    {
        return [json_encode($body), 200, []];
    }

    /**
     * @return array{0: string, 1: int, 2: array<string, string>}
     */
    private function error(int $status, string $message): array
    {
        return [json_encode(['error' => ['type' => 'api_error', 'message' => $message]]), $status, []];
    }
}
