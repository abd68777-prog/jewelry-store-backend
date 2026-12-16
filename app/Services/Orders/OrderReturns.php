<?php

namespace App\Services\Orders;

use App\Enums\OrderStatus;
use App\Exceptions\ApiException;
use App\Models\Order;
use App\Models\User;
use App\Services\Inventory\StockService;
use Illuminate\Support\Facades\DB;

/**
 * Records pieces a customer sent back (FR-ORD-07). Each line goes back into stock or not, depending on its
 * condition. The order stays "delivered" until every piece is back, then becomes "returned".
 */
class OrderReturns
{
    public function __construct(
        private readonly OrderStateMachine $stateMachine,
        private readonly StockService $stock,
    ) {}

    /**
     * One order line may appear twice, e.g. one piece intact and one damaged.
     *
     * @param  list<array{order_item_id: int, quantity: int, restock: bool}>  $lines
     *
     * @throws ApiException order_not_returnable, invalid_return_quantity
     */
    public function record(Order $order, array $lines, string $reason, User $user): void
    {
        DB::transaction(function () use ($order, $lines, $reason, $user): void {
            $order = Order::query()->lockForUpdate()->findOrFail($order->id);

            if ($order->status !== OrderStatus::Delivered) {
                throw new ApiException('order_not_returnable', __('Only delivered orders can be returned.'), 409, ['status' => $order->status]);
            }

            $order->load(['items', 'market', 'returns.items']);
            $remaining = $order->returnableQuantities();

            foreach (collect($lines)->groupBy('order_item_id') as $itemId => $itemLines) {
                $left = $remaining[$itemId] ?? 0;

                if ($itemLines->sum('quantity') > $left) {
                    throw new ApiException('invalid_return_quantity', __('The returned quantity is more than what the customer still has.'), 422, ['order_item_id' => $itemId, 'remaining' => $left]);
                }

                $remaining[$itemId] = $left - $itemLines->sum('quantity');
            }

            $return = $order->returns()->create(['reason' => $reason, 'user_id' => $user->id]);
            $return->items()->createMany(array_map(fn (array $line): array => [
                'order_item_id' => $line['order_item_id'],
                'quantity' => $line['quantity'],
                'restocked' => $line['restock'],
            ], $lines));

            $variantIds = $order->items->pluck('product_variant_id', 'id');
            $restocked = collect($lines)->where('restock', true)
                ->groupBy(fn (array $line): int => $variantIds[$line['order_item_id']])
                ->map(fn ($variantLines): int => (int) $variantLines->sum('quantity'))
                ->all();

            if ($restocked !== []) {
                $this->stock->restock($restocked, $order->market, $order->id, $reason, $user);
            }

            if (array_sum($remaining) === 0) {
                $this->stateMachine->transition($order, OrderStatus::Returned, $user, $reason);
            }
        });
    }
}
