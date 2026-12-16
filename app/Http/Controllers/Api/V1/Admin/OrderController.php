<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Enums\MarketCode;
use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Admin\ChangeOrderStatusRequest;
use App\Http\Requests\Api\V1\Admin\DeclineCancellationRequest;
use App\Http\Requests\Api\V1\Admin\StoreOrderNoteRequest;
use App\Http\Requests\Api\V1\Admin\StoreRefundRequest;
use App\Http\Requests\Api\V1\Admin\StoreReturnRequest;
use App\Http\Requests\Api\V1\Admin\UpdateTrackingRequest;
use App\Http\Resources\Admin\OrderResource;
use App\Http\Resources\Admin\OrderSummaryResource;
use App\Models\Order;
use App\Services\Orders\OrderCancellations;
use App\Services\Orders\OrderReturns;
use App\Services\Orders\OrderStateMachine;
use App\Services\Payments\RefundRecorder;
use App\Services\Payments\StripeCheckout;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;

/**
 * Orders in the dashboard: list, details, status, tracking, notes, returns and refunds (FR-ORD-01..07, FR-PAY-10).
 */
class OrderController extends Controller
{
    public const PER_PAGE = 25;

    /**
     * Newest first. The search matches the order number, the customer's name or the phone with or without its prefix.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $filters = $request->validate([
            'q' => ['sometimes', 'nullable', 'string', 'max:100'],
            'market' => ['sometimes', Rule::enum(MarketCode::class)],
            'status' => ['sometimes', Rule::enum(OrderStatus::class)],
            'payment_status' => ['sometimes', Rule::enum(PaymentStatus::class)],
            'payment_method' => ['sometimes', Rule::enum(PaymentMethod::class)],
            'awaiting_cancellation' => ['sometimes', 'boolean'],
            'from' => ['sometimes', 'date'],
            'to' => ['sometimes', 'date', 'after_or_equal:from'],
        ]);

        $orders = Order::query()
            ->with('market')
            ->withSum('items', 'quantity')
            ->when($filters['q'] ?? null, $this->search(...))
            ->when($filters['market'] ?? null, fn (Builder $query, string $market) => $query->whereRelation('market', 'code', $market))
            ->when($filters['status'] ?? null, fn (Builder $query, string $status) => $query->where('status', $status))
            ->when($filters['payment_status'] ?? null, fn (Builder $query, string $status) => $query->where('payment_status', $status))
            ->when($filters['payment_method'] ?? null, fn (Builder $query, string $method) => $query->where('payment_method', $method))
            ->when($request->boolean('awaiting_cancellation'), fn (Builder $query) => $query->awaitingCancellation())
            ->when($filters['from'] ?? null, fn (Builder $query, string $from) => $query->where('created_at', '>=', now()->parse($from)->startOfDay()))
            ->when($filters['to'] ?? null, fn (Builder $query, string $to) => $query->where('created_at', '<=', now()->parse($to)->endOfDay()))
            ->latest('id')
            ->paginate(self::PER_PAGE)
            ->withQueryString();

        return OrderSummaryResource::collection($orders);
    }

    public function show(Order $order): OrderResource
    {
        return $this->resource($order);
    }

    public function updateStatus(ChangeOrderStatusRequest $request, Order $order, OrderStateMachine $stateMachine, StripeCheckout $stripeCheckout): OrderResource
    {
        $next = $request->status();
        $reason = $request->validated('reason');

        $next === OrderStatus::Cancelled
            ? $stripeCheckout->cancel($order, $request->user(), $reason)
            : $stateMachine->transition($order, $next, $request->user(), $reason, $next === OrderStatus::Shipped ? $request->tracking() : []);

        return $this->resource($order);
    }

    /**
     * Keep the order although the customer asked to cancel it. Approving is a change to "cancelled".
     */
    public function declineCancellation(DeclineCancellationRequest $request, Order $order, OrderCancellations $cancellations): OrderResource
    {
        $cancellations->decline($order, $request->user(), $request->validated('reason'));

        return $this->resource($order->refresh());
    }

    /**
     * Correct the tracking details after shipping.
     */
    public function updateTracking(UpdateTrackingRequest $request, Order $order): OrderResource
    {
        if (! in_array($order->status, [OrderStatus::Shipped, OrderStatus::Delivered], true)) {
            throw new ApiException('order_not_shipped', __('Tracking details can be added once the order is shipped.'), 409, ['status' => $order->status]);
        }

        $order->update($request->tracking());

        return $this->resource($order);
    }

    public function storeNote(StoreOrderNoteRequest $request, Order $order): JsonResponse
    {
        $order->notes()->create(['body' => $request->validated('body'), 'user_id' => $request->user()->id]);

        return $this->resource($order)->response()->setStatusCode(Response::HTTP_CREATED);
    }

    public function storeReturn(StoreReturnRequest $request, Order $order, OrderReturns $returns): JsonResponse
    {
        $returns->record($order, $request->lines(), $request->validated('reason'), $request->user());

        return $this->resource($order->refresh())->response()->setStatusCode(Response::HTTP_CREATED);
    }

    /**
     * Record a Sham Cash refund that was already transferred. Stripe refunds arrive by webhook.
     */
    public function storeRefund(StoreRefundRequest $request, Order $order, RefundRecorder $refunds): JsonResponse
    {
        $refunds->recordManual($order, (int) $request->validated('amount'), $request->validated('reason'), $request->user());

        return $this->resource($order->refresh())->response()->setStatusCode(Response::HTTP_CREATED);
    }

    /**
     * @param  Builder<Order>  $query
     */
    private function search(Builder $query, string $term): void
    {
        $phone = ltrim((string) preg_replace('/\D/', '', $term), '0');

        $query->where(fn (Builder $query) => $query
            ->where('number', 'like', "%{$term}%")
            ->orWhere('customer_name', 'like', "%{$term}%")
            ->when(strlen($phone) >= 4, fn (Builder $query) => $query->orWhere('customer_phone', 'like', "%{$phone}%")));
    }

    private function resource(Order $order): OrderResource
    {
        return new OrderResource($order->load(OrderResource::RELATIONS));
    }
}
