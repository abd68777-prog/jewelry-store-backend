<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\CancelOrderRequest;
use App\Http\Requests\Api\V1\UploadReceiptRequest;
use App\Http\Resources\OrderResource;
use App\Http\Resources\OrderSummaryResource;
use App\Models\Order;
use App\Services\Orders\OrderCancellations;
use App\Services\Payments\ShamCashReceipts;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The customer's own orders, their cancellation and Sham Cash receipts (FR-ACC-01..02, FR-SC-02..05). Another customer's order number
 * answers 404.
 */
class OrderController extends Controller
{
    private const PER_PAGE = 15;

    public function index(Request $request): AnonymousResourceCollection
    {
        $orders = $request->user()->orders()->with('market')->withSum('items', 'quantity')->latest('id')->paginate(self::PER_PAGE);

        return OrderSummaryResource::collection($orders);
    }

    public function show(Request $request, string $number): OrderResource
    {
        return $this->resource($this->order($request, $number));
    }

    /**
     * Cancels an unpaid order, or asks the store to cancel a confirmed one.
     */
    public function cancel(CancelOrderRequest $request, string $number, OrderCancellations $cancellations): OrderResource
    {
        $order = $this->order($request, $number);
        $cancellations->cancelByCustomer($order, $request->user(), $request->validated('reason'));

        return $this->resource($order->refresh());
    }

    public function uploadReceipt(UploadReceiptRequest $request, string $number, ShamCashReceipts $receipts): OrderResource
    {
        $order = $receipts->upload(
            $this->order($request, $number),
            $request->file('receipt'),
            $request->validated('transaction_number'),
            $request->validated('note'),
        );

        return $this->resource($order);
    }

    /**
     * The latest receipt file.
     */
    public function receipt(Request $request, string $number, ShamCashReceipts $receipts): StreamedResponse
    {
        return $receipts->file($this->order($request, $number)->latestPayment()->firstOrFail());
    }

    private function order(Request $request, string $number): Order
    {
        return $request->user()->orders()->where('number', $number)->firstOrFail();
    }

    private function resource(Order $order): OrderResource
    {
        return new OrderResource($order->load(OrderResource::RELATIONS));
    }
}
