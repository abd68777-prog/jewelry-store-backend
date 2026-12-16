<?php

namespace App\Services\Orders;

use App\Enums\OrderStatus;
use App\Enums\StockState;
use App\Exceptions\ApiException;
use App\Exceptions\InsufficientStockException;
use App\Models\Coupon;
use App\Models\CouponRedemption;
use App\Models\Order;
use App\Models\User;
use App\Services\Inventory\StockService;
use Illuminate\Support\Facades\DB;

/**
 * The only writer of an order's status and of its effect on stock and coupon use (SRS §6.1, FR-ORD-03..04,
 * FR-ORD-06, FR-DSC-04). The order row is locked first, so of two simultaneous decisions only one succeeds.
 *
 * Returned pieces go back to stock line by line when the return is recorded, not here (FR-ORD-07).
 */
class OrderStateMachine
{
    public function __construct(private readonly StockService $stock) {}

    /**
     * Hold the pieces of a new order while its Stripe session is open.
     */
    public function reserve(Order $order): void
    {
        DB::transaction(function () use ($order): void {
            $this->lock($order);
            $this->holdStock($order);
            $order->save();
        });
    }

    /**
     * @param  User|null  $actor  null for the system and Stripe
     * @param  array<string, mixed>  $attributes  order columns saved together with the status, e.g. the tracking number
     */
    public function transition(Order $order, OrderStatus $next, ?User $actor = null, ?string $reason = null, array $attributes = []): Order
    {
        return DB::transaction(function () use ($order, $next, $actor, $reason, $attributes): Order {
            $this->lock($order);
            $previous = $order->status;

            if (! in_array($next, $order->allowedTransitions(), true)) {
                throw new ApiException('invalid_transition', __('The order cannot move to this status. Refresh the page to see its current status.'), 409, [
                    'status' => $previous,
                    'allowed' => $order->allowedTransitions(),
                ]);
            }

            match ($next) {
                OrderStatus::PendingReceiptReview => $this->holdStockIfAvailable($order),
                OrderStatus::Confirmed => $this->confirm($order),
                OrderStatus::Cancelled, OrderStatus::Rejected, OrderStatus::PendingPayment => $this->undo($order, $actor, $reason),
                default => null,
            };

            $order->fill([...$attributes, 'status' => $next])->save();
            $order->statusLogs()->create(['from_status' => $previous, 'to_status' => $next, 'user_id' => $actor?->id, 'reason' => $reason]);

            return $order;
        });
    }

    /**
     * Lock the row and read its current values into the given instance.
     */
    private function lock(Order $order): void
    {
        $order->setRawAttributes(Order::query()->lockForUpdate()->findOrFail($order->id)->getAttributes(), sync: true);
        $order->load('items', 'market');
    }

    private function holdStock(Order $order): void
    {
        if ($order->stock_state === StockState::None) {
            $this->stock->reserve($order->stockLines(), $order->market, $order->id);
            $order->stock_state = StockState::Reserved;
        }
    }

    /**
     * The customer may have transferred the money before the last piece was sold, so the receipt is still reviewed.
     * Confirming then needs the pieces to be in stock again (UC-04 4c).
     */
    private function holdStockIfAvailable(Order $order): void
    {
        try {
            $this->holdStock($order);
        } catch (InsufficientStockException) {
            $order->stock_state = StockState::None;
        }
    }

    private function confirm(Order $order): void
    {
        match ($order->stock_state) {
            StockState::Reserved => $this->stock->commitReservation($order->stockLines(), $order->market, $order->id),
            StockState::None => $this->stock->sell($order->stockLines(), $order->market, $order->id),
            StockState::Deducted => null,
        };

        $order->stock_state = StockState::Deducted;
        $order->confirmed_at = now();

        if ($order->coupon_id !== null) {
            CouponRedemption::create([
                'coupon_id' => $order->coupon_id,
                'user_id' => $order->user_id,
                'order_id' => $order->id,
                'discount_cents' => $order->discount_usd_cents,
            ]);
            Coupon::query()->whereKey($order->coupon_id)->increment('used_count');
        }
    }

    private function undo(Order $order, ?User $actor, ?string $reason): void
    {
        match ($order->stock_state) {
            StockState::Reserved => $this->stock->release($order->stockLines(), $order->market, $order->id),
            StockState::Deducted => $this->stock->restock($order->stockLines(), $order->market, $order->id, $reason, $actor),
            StockState::None => null,
        };

        $order->stock_state = StockState::None;

        $released = CouponRedemption::query()->counted()->where('order_id', $order->id)->update(['released_at' => now()]);

        if ($released > 0) {
            Coupon::query()->whereKey($order->coupon_id)->decrement('used_count');
        }
    }
}
