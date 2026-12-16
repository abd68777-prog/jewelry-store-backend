<?php

namespace App\Http\Resources\Admin;

use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderNote;
use App\Models\OrderReturn;
use App\Models\OrderReturnItem;
use App\Models\OrderStatusLog;
use App\Models\Payment;
use App\Models\Refund;
use App\Services\Payments\StripeGateway;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Everything the dashboard shows about an order (FR-ORD-02). Amounts are in the minor unit of the order's currency,
 * and fields ending in _usd_cents in US dollar cents at the order's fixed rate.
 *
 * @mixin Order
 */
class OrderResource extends JsonResource
{
    public const RELATIONS = ['market', 'user', 'items.product.primaryImage', 'payments', 'statusLogs.user', 'notes.user', 'returns.items', 'returns.user', 'refunds.user'];

    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $returnable = $this->returnableQuantities();

        return [
            'number' => $this->number,
            'market' => $this->market->code,
            'status' => $this->status,
            'allowed_statuses' => $this->manualTransitions(),
            'cancellation' => $this->cancellation(),
            'payment_status' => $this->payment_status,
            'payment_method' => $this->payment_method,
            'customer' => [
                'id' => $this->user_id,
                'type' => $this->user->customer_type,
                'name' => $this->customer_name,
                'email' => $this->customer_email,
                'phone' => $this->customer_phone,
                'locale' => $this->locale,
            ],
            'address' => $this->shipping_address,
            'currency' => ['code' => $this->currency, 'decimals' => $this->currency_decimals, 'rate_per_usd' => $this->rate_per_usd],
            'summary' => [
                'subtotal' => $this->subtotal,
                'discount' => $this->discount,
                'shipping' => $this->shipping,
                'total' => $this->total,
            ],
            'summary_usd_cents' => [
                'subtotal' => $this->subtotal_usd_cents,
                'discount' => $this->discount_usd_cents,
                'shipping' => $this->shipping_usd_cents,
                'total' => $this->total_usd_cents,
            ],
            'coupon_code' => $this->coupon_code,
            'items' => $this->items->map(fn (OrderItem $item): array => [
                'id' => $item->id,
                'product_id' => $item->product_id,
                'sku' => $item->sku,
                'name_ar' => $item->name_ar,
                'name_en' => $item->name_en,
                'metal' => $item->options['metal'] ?? null,
                'size' => $item->options['size'] ?? null,
                'image' => $item->product->primaryImage?->urls(),
                'quantity' => $item->quantity,
                'returned_quantity' => $item->quantity - $returnable[$item->id],
                'price_type' => $item->price_type,
                'unit_price' => $item->unit_price,
                'line_total' => $item->line_total,
            ])->values(),
            'payments' => $this->payments->map(fn (Payment $payment): array => [
                'id' => $payment->id,
                'method' => $payment->method,
                'status' => $payment->status,
                'amount' => $payment->amount,
                'currency' => $payment->currency,
                'stripe_payment_intent_id' => $payment->stripe_payment_intent_id,
                'stripe_url' => $payment->stripe_payment_intent_id === null ? null : app(StripeGateway::class)->dashboardUrl($payment->stripe_payment_intent_id),
                'receipt_status' => $payment->receiptStatus(),
                'paid_at' => $payment->paid_at,
                'created_at' => $payment->created_at,
            ])->values(),
            'refunded' => $this->refundedAmount(),
            'refundable' => $this->refundableAmount(),
            'refunds' => $this->refunds->map(fn (Refund $refund): array => [
                'id' => $refund->id,
                'amount' => $refund->amount,
                'status' => $refund->status,
                'reason' => $refund->reason,
                'stripe_refund_id' => $refund->stripe_refund_id,
                'user' => $refund->user?->only(['id', 'name']),
                'created_at' => $refund->created_at,
            ])->values(),
            'returns' => $this->returns->map(fn (OrderReturn $return): array => [
                'id' => $return->id,
                'reason' => $return->reason,
                'items' => $return->items->map(fn (OrderReturnItem $item): array => [
                    'order_item_id' => $item->order_item_id,
                    'quantity' => $item->quantity,
                    'restocked' => $item->restocked,
                ])->values(),
                'suggested_refund' => $return->suggestedRefund(),
                'user' => $return->user?->only(['id', 'name']),
                'created_at' => $return->created_at,
            ])->values(),
            'tracking' => [
                'carrier' => $this->tracking_carrier,
                'number' => $this->tracking_number,
                'url' => $this->tracking_url,
            ],
            'status_history' => $this->statusLogs->map(fn (OrderStatusLog $log): array => [
                'from' => $log->from_status,
                'to' => $log->to_status,
                'reason' => $log->reason === null ? null : __($log->reason),
                'user' => $log->user?->only(['id', 'name']),
                'created_at' => $log->created_at,
            ])->values(),
            'notes' => $this->notes->map(fn (OrderNote $note): array => [
                'id' => $note->id,
                // Notes without an author are written by the system, in English.
                'body' => $note->user_id === null ? __($note->body) : $note->body,
                'user' => $note->user?->only(['id', 'name']),
                'created_at' => $note->created_at,
            ])->values(),
            'expires_at' => $this->expires_at,
            'confirmed_at' => $this->confirmed_at,
            'created_at' => $this->created_at,
        ];
    }
}
