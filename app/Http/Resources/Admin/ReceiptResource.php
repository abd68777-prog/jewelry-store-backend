<?php

namespace App\Http\Resources\Admin;

use App\Enums\ReceiptStatus;
use App\Enums\StockState;
use App\Models\OrderItem;
use App\Models\Payment;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A Sham Cash receipt with what the reviewer compares it to: the amount in Syrian pounds and US dollars.
 *
 * @mixin Payment
 */
class ReceiptResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $isUnderReview = $this->receiptStatus() === ReceiptStatus::UnderReview;

        return [
            'id' => $this->id,
            'status' => $this->receiptStatus(),
            'amount' => $this->amount,
            'currency' => ['code' => $this->currency, 'decimals' => $this->order->currency_decimals],
            'amount_usd_cents' => $this->order->total_usd_cents,
            'transaction_number' => $this->transaction_number,
            'customer_note' => $this->customer_note,
            'mime' => $this->receipt_mime,
            'uploaded_at' => $this->created_at,
            'is_stock_held' => $isUnderReview ? $this->order->stock_state === StockState::Reserved : null,
            'can_request_new_receipt' => $isUnderReview && $this->order->canAskForNewReceipt(),
            'rejection_reason' => $this->rejection_reason,
            'reviewer' => $this->reviewer?->only(['id', 'name']),
            'reviewed_at' => $this->reviewed_at,
            'order' => [
                'number' => $this->order->number,
                'status' => $this->order->status,
                'customer_name' => $this->order->customer_name,
                'customer_phone' => $this->order->customer_phone,
                'created_at' => $this->order->created_at,
                'items' => $this->order->items->map(fn (OrderItem $item): array => [
                    'sku' => $item->sku,
                    'name_ar' => $item->name_ar,
                    'name_en' => $item->name_en,
                    'quantity' => $item->quantity,
                ])->values(),
            ],
        ];
    }
}
