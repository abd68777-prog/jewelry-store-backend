<?php

namespace App\Console\Commands;

use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Models\Order;
use App\Notifications\ReceiptReminder;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Notification;

/**
 * One reminder per deadline, 12 hours before it ends (FR-SC-07). Orders whose whole deadline is shorter get none.
 */
#[Signature('orders:remind-receipts')]
#[Description('Remind customers to upload the Sham Cash receipt 12 hours before the order is cancelled')]
class RemindReceipts extends Command
{
    private const HOURS_BEFORE = 12;

    public function handle(): int
    {
        $orders = Order::query()
            ->where('status', OrderStatus::PendingPayment)
            ->where('payment_method', PaymentMethod::ShamCash)
            ->whereNull('receipt_reminder_sent_at')
            ->whereBetween('expires_at', [now(), now()->addHours(self::HOURS_BEFORE)])
            ->orderBy('id')
            ->get()
            ->filter(fn (Order $order): bool => $order->created_at->lt($order->expires_at->subHours(self::HOURS_BEFORE)));

        foreach ($orders as $order) {
            Order::query()->whereKey($order->id)->update(['receipt_reminder_sent_at' => now()]);
            Notification::route('mail', $order->customer_email)->notify((new ReceiptReminder($order))->locale($order->locale));
        }

        $this->info("{$orders->count()} reminders sent.");

        return self::SUCCESS;
    }
}
