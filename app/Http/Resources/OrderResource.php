<?php

namespace App\Http\Resources;

use App\Enums\OrderStatus;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Payment;
use App\Services\Payments\ShamCashReceipts;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * An order as its customer sees it. Amounts are integers in the minor unit of the order's currency.
 *
 * @mixin Order
 */
class OrderResource extends JsonResource
{
    public const RELATIONS = ['market', 'items.product.primaryImage', 'latestPayment'];

    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'number' => $this->number,
            'market' => $this->market->code,
            'status' => $this->status,
            'payment_status' => $this->payment_status,
            'payment_method' => $this->payment_method,
            'currency' => ['code' => $this->currency, 'decimals' => $this->currency_decimals],
            'summary' => [
                'subtotal' => $this->subtotal,
                'discount' => $this->discount,
                'shipping' => $this->shipping,
                'total' => $this->total,
            ],
            'total_usd_cents' => $this->total_usd_cents,
            'coupon_code' => $this->coupon_code,
            'items' => $this->items->map(fn (OrderItem $item): array => [
                'sku' => $item->sku,
                'name_ar' => $item->name_ar,
                'name_en' => $item->name_en,
                'metal' => $item->options['metal'],
                'size' => $item->options['size'],
                'image' => $item->product->primaryImage?->urls(),
                'quantity' => $item->quantity,
                'price_type' => $item->price_type,
                'unit_price' => $item->unit_price,
                'line_total' => $item->line_total,
            ])->values(),
            'address' => $this->shipping_address,
            'payment_url' => $this->status === OrderStatus::PendingPayment ? $this->latestPayment?->checkout_url : null,
            'sham_cash' => app(ShamCashReceipts::class)->instructions($this->resource),
            'receipt' => $this->receipt($this->latestPayment),
            'expires_at' => $this->expires_at,
            'created_at' => $this->created_at,
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function receipt(?Payment $payment): ?array
    {
        return $payment?->receiptStatus() === null ? null : [
            'status' => $payment->receiptStatus(),
            'rejection_reason' => $payment->rejection_reason,
            'transaction_number' => $payment->transaction_number,
            'note' => $payment->customer_note,
            'uploaded_at' => $payment->created_at,
        ];
    }
}
