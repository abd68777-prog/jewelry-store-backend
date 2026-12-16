<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\PaymentStatus;
use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\StripeEvent;
use App\Services\Payments\RefundRecorder;
use App\Services\Payments\StripeGateway;
use App\Services\Payments\StripePaymentRecorder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Stripe\Checkout\Session;
use Stripe\Event;
use Stripe\Refund as StripeRefund;

/**
 * Stripe events for payments and refunds (FR-PAY-05..06, FR-PAY-11). Each event is stored in the same transaction as its effect: a repeated delivery
 * does nothing, and a failed one is rolled back so Stripe sends it again.
 */
class StripeWebhookController extends Controller
{
    public function __construct(
        private readonly StripePaymentRecorder $payments,
        private readonly RefundRecorder $refunds,
    ) {}

    public function __invoke(Request $request, StripeGateway $stripe): Response
    {
        $event = $stripe->webhookEvent($request->getContent(), (string) $request->header('Stripe-Signature'));

        if ($this->isHandled($event)) {
            return response()->noContent();
        }

        try {
            DB::transaction(function () use ($event): void {
                $order = $this->order($event);
                StripeEvent::create(['stripe_id' => $event->id, 'type' => $event->type, 'order_id' => $order?->id]);

                if ($order !== null) {
                    $this->apply($event, $order);
                }
            });
        } catch (UniqueConstraintViolationException $exception) {
            // The same event arrived twice at once and the other delivery handled it; any other clash is an error.
            if (! $this->isHandled($event)) {
                throw $exception;
            }
        }

        return response()->noContent();
    }

    private function isHandled(Event $event): bool
    {
        return StripeEvent::query()->where('stripe_id', $event->id)->exists();
    }

    private function apply(Event $event, Order $order): void
    {
        if ($event->data->object instanceof StripeRefund) {
            $this->refunds->fromStripe($order, $event->data->object);

            return;
        }

        /** @var Session $session */
        $session = $event->data->object;

        match ($event->type) {
            Event::CHECKOUT_SESSION_COMPLETED, Event::CHECKOUT_SESSION_ASYNC_PAYMENT_SUCCEEDED => $this->payments->completed($order, $session),
            Event::CHECKOUT_SESSION_EXPIRED => $this->payments->notPaid($order, $session, 'The payment time ended.'),
            Event::CHECKOUT_SESSION_ASYNC_PAYMENT_FAILED => $this->payments->notPaid($order, $session, 'The payment failed.', PaymentStatus::Failed),
            default => null,
        };
    }

    private function order(Event $event): ?Order
    {
        $session = $event->data->object;

        if ($session instanceof StripeRefund) {
            return $this->refunds->orderOf($session);
        }

        if (! $session instanceof Session) {
            return null;
        }

        return Order::query()->whereHas('payments', fn ($query) => $query->where('stripe_session_id', $session->id))->first()
            ?? Order::query()->whereKey((int) ($session->metadata['order_id'] ?? 0))->where('number', $session->client_reference_id)->first();
    }
}
