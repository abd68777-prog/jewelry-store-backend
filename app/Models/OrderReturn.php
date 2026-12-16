<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A return of a delivered order (FR-ORD-07).
 */
class OrderReturn extends Model
{
    /**
     * @var list<string>
     */
    protected $guarded = ['id'];

    /**
     * What the returned pieces cost after their share of the order's discount, without shipping. An estimate when the
     * coupon only covered some of the lines. Three-decimal currencies are cut to amounts Stripe accepts.
     */
    public function suggestedRefund(): int
    {
        $order = $this->order;
        $unitPrices = $order->items->pluck('unit_price', 'id');
        $value = (int) $this->items->sum(fn (OrderReturnItem $item): int => $unitPrices[$item->order_item_id] * $item->quantity);
        $amount = $order->subtotal === 0 ? 0 : $value - (int) round($order->discount * $value / $order->subtotal);

        return $order->currency_decimals === 3 ? intdiv($amount, 10) * 10 : $amount;
    }

    /**
     * @return BelongsTo<Order, $this>
     */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class)->withTrashed();
    }

    /**
     * @return HasMany<OrderReturnItem, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(OrderReturnItem::class);
    }
}
