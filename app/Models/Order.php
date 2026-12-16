<?php

namespace App\Models;

use App\Enums\CancellationStatus;
use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\ReceiptStatus;
use App\Enums\RefundStatus;
use App\Enums\StockState;
use Database\Factories\OrderFactory;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * A customer's order in one market (SRS §9.1). Its status only changes through OrderStateMachine.
 */
class Order extends Model
{
    /** @use HasFactory<OrderFactory> */
    use HasFactory;

    /** The first order is number 10001, so numbers look like GCC-10234 (BR-17). */
    private const NUMBER_OFFSET = 10000;

    /** Statuses the dashboard sets by hand. The others follow a payment, a receipt review or a return. */
    public const MANUAL_STATUSES = [OrderStatus::Processing, OrderStatus::Shipped, OrderStatus::Delivered, OrderStatus::Cancelled];

    /**
     * @var list<string>
     */
    protected $guarded = ['id'];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => OrderStatus::class,
            'payment_status' => PaymentStatus::class,
            'payment_method' => PaymentMethod::class,
            'stock_state' => StockState::class,
            'currency_decimals' => 'integer',
            'rate_per_usd' => 'decimal:8',
            'subtotal' => 'integer',
            'discount' => 'integer',
            'shipping' => 'integer',
            'total' => 'integer',
            'subtotal_usd_cents' => 'integer',
            'discount_usd_cents' => 'integer',
            'shipping_usd_cents' => 'integer',
            'total_usd_cents' => 'integer',
            'shipping_address' => 'array',
            'expires_at' => 'datetime',
            'receipt_reminder_sent_at' => 'datetime',
            'confirmed_at' => 'datetime',
            'cancellation_requested_at' => 'datetime',
            'cancellation_declined_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::created(function (Order $order): void {
            $order->updateQuietly(['number' => $order->market->code->value.'-'.(self::NUMBER_OFFSET + $order->id)]);
        });
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class)->withTrashed();
    }

    /**
     * @return BelongsTo<Market, $this>
     */
    public function market(): BelongsTo
    {
        return $this->belongsTo(Market::class);
    }

    /**
     * @return BelongsTo<Region, $this>
     */
    public function region(): BelongsTo
    {
        return $this->belongsTo(Region::class);
    }

    /**
     * @return BelongsTo<Coupon, $this>
     */
    public function coupon(): BelongsTo
    {
        return $this->belongsTo(Coupon::class);
    }

    /**
     * @return HasMany<OrderItem, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(OrderItem::class)->orderBy('id');
    }

    /**
     * @return HasMany<Payment, $this>
     */
    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class)->orderBy('id');
    }

    /**
     * @return HasOne<Payment, $this>
     */
    public function latestPayment(): HasOne
    {
        return $this->hasOne(Payment::class)->latestOfMany();
    }

    /**
     * @return HasMany<Refund, $this>
     */
    public function refunds(): HasMany
    {
        return $this->hasMany(Refund::class)->orderBy('id');
    }

    /**
     * @return HasMany<OrderStatusLog, $this>
     */
    public function statusLogs(): HasMany
    {
        return $this->hasMany(OrderStatusLog::class)->orderBy('id');
    }

    /**
     * @return HasMany<OrderNote, $this>
     */
    public function notes(): HasMany
    {
        return $this->hasMany(OrderNote::class)->orderBy('id');
    }

    /**
     * @return HasMany<OrderReturn, $this>
     */
    public function returns(): HasMany
    {
        return $this->hasMany(OrderReturn::class)->orderBy('id')->chaperone();
    }

    /**
     * The statuses this order may move to. Only Stripe orders are confirmed straight from "pending payment", and
     * only Sham Cash orders wait for a receipt review (BR-12, BR-13). Preparing waits until a cancellation request is
     * decided.
     *
     * @return list<OrderStatus>
     */
    public function allowedTransitions(): array
    {
        $excluded = $this->payment_method === PaymentMethod::Stripe ? OrderStatus::PendingReceiptReview : OrderStatus::Confirmed;

        return array_values(array_filter(
            $this->status->allowedTransitions(),
            fn (OrderStatus $next): bool => match ($this->status) {
                OrderStatus::PendingPayment => $next !== $excluded,
                OrderStatus::Confirmed => $next !== OrderStatus::Processing || $this->cancellationStatus() !== CancellationStatus::Pending,
                default => true,
            },
        ));
    }

    /**
     * The next statuses staff can choose now.
     *
     * @return list<OrderStatus>
     */
    public function manualTransitions(): array
    {
        return array_values(array_filter($this->allowedTransitions(), fn (OrderStatus $next): bool => in_array($next, self::MANUAL_STATUSES, true)));
    }

    /**
     * Orders whose cancellation request waits for a decision.
     *
     * @param  Builder<Order>  $query
     */
    #[Scope]
    protected function awaitingCancellation(Builder $query): void
    {
        $query->where('status', OrderStatus::Confirmed)->whereNotNull('cancellation_requested_at')->whereNull('cancellation_declined_at');
    }

    public function cancellationStatus(): ?CancellationStatus
    {
        return match (true) {
            $this->cancellation_requested_at === null => null,
            $this->cancellation_declined_at !== null => CancellationStatus::Declined,
            $this->status === OrderStatus::Cancelled => CancellationStatus::Approved,
            default => CancellationStatus::Pending,
        };
    }

    /**
     * The customer's cancellation request as the API shows it.
     *
     * @return array<string, mixed>|null
     */
    public function cancellation(): ?array
    {
        return $this->cancellationStatus() === null ? null : [
            'status' => $this->cancellationStatus(),
            'reason' => $this->cancellation_reason,
            'decline_reason' => $this->cancellation_decline_reason,
            'requested_at' => $this->cancellation_requested_at,
        ];
    }

    /**
     * Unpaid orders are cancelled at once. A confirmed order can be requested once (OrderCancellations).
     */
    public function canBeCancelledByCustomer(): bool
    {
        return $this->status === OrderStatus::PendingPayment
            || ($this->status === OrderStatus::Confirmed && $this->cancellationStatus() === null);
    }

    /**
     * Whether the customer can upload a Sham Cash receipt now (FR-SC-04).
     */
    public function canUploadReceipt(): bool
    {
        return $this->payment_method === PaymentMethod::ShamCash
            && $this->status === OrderStatus::PendingPayment
            && $this->expires_at?->isFuture() === true;
    }

    /**
     * A clearer receipt can be requested once per order (FR-SC-08).
     */
    public function canAskForNewReceipt(): bool
    {
        return $this->payments->every(fn (Payment $payment): bool => $payment->receiptStatus() !== ReceiptStatus::Rejected);
    }

    /**
     * Money that reached the customer again.
     */
    public function refundedAmount(): int
    {
        return (int) $this->refunds->where('status', RefundStatus::Succeeded)->sum('amount');
    }

    public function refundableAmount(): int
    {
        return max(0, (int) $this->payments->where('status', PaymentStatus::Paid)->sum('amount') - $this->refundedAmount());
    }

    /**
     * Pieces the customer still has, per order line.
     *
     * @return array<int, int>
     */
    public function returnableQuantities(): array
    {
        $returned = $this->returns->flatMap->items->groupBy('order_item_id')->map->sum('quantity');

        return $this->items->mapWithKeys(fn (OrderItem $item): array => [$item->id => $item->quantity - (int) ($returned[$item->id] ?? 0)])->all();
    }

    /**
     * The total as text for messages, e.g. "1,500,000 SYP".
     */
    public function formattedTotal(): string
    {
        return number_format($this->total / 10 ** $this->currency_decimals, $this->currency_decimals).' '.$this->currency;
    }

    /**
     * Ordered quantity per variant, as StockService expects it.
     *
     * @return array<int, int>
     */
    public function stockLines(): array
    {
        return $this->items->groupBy('product_variant_id')->map(fn ($items): int => (int) $items->sum('quantity'))->all();
    }
}
