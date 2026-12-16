<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Admin\RejectReceiptRequest;
use App\Http\Resources\Admin\ReceiptResource;
use App\Models\Payment;
use App\Services\Payments\ShamCashReceipts;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Review of Sham Cash receipts (UC-06, FR-SC-05..06).
 */
class ReceiptController extends Controller
{
    private const RELATIONS = ['order.items', 'order.payments', 'reviewer'];

    public function __construct(private readonly ShamCashReceipts $receipts) {}

    /**
     * Receipts waiting for review, oldest first.
     */
    public function index(): AnonymousResourceCollection
    {
        return ReceiptResource::collection(
            Payment::query()->receipts()->whereNull('reviewed_at')->with(self::RELATIONS)->orderBy('id')->paginate(50),
        );
    }

    public function show(int $receipt): ReceiptResource
    {
        return $this->resource($this->find($receipt));
    }

    public function file(int $receipt): StreamedResponse
    {
        return $this->receipts->file($this->find($receipt));
    }

    public function approve(Request $request, int $receipt): ReceiptResource
    {
        $payment = $this->find($receipt);
        $this->receipts->approve($payment, $request->user());

        return $this->resource($payment);
    }

    public function reject(RejectReceiptRequest $request, int $receipt): ReceiptResource
    {
        $payment = $this->find($receipt);
        $this->receipts->reject($payment, $request->user(), $request->validated('reason'), $request->boolean('allow_reupload'));

        return $this->resource($payment);
    }

    private function find(int $receipt): Payment
    {
        return Payment::query()->receipts()->findOrFail($receipt);
    }

    private function resource(Payment $payment): ReceiptResource
    {
        return new ReceiptResource($payment->load(self::RELATIONS));
    }
}
