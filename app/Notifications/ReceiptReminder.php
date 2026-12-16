<?php

namespace App\Notifications;

use App\Models\Order;
use App\Services\StoreSettings;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Reminds the customer to upload the Sham Cash receipt before the order is cancelled (FR-SC-07, FR-NTF-09).
 */
class ReceiptReminder extends Notification implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    public function __construct(public readonly Order $order) {}

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    /**
     * The receipt may have arrived while the message waited in the queue.
     */
    public function shouldSend(object $notifiable, string $channel): bool
    {
        return $this->order->canUploadReceipt();
    }

    /**
     * @return list<int> seconds between attempts
     */
    public function backoff(): array
    {
        return [60, 300, 900, 3600];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject(__('Upload the receipt of order :number', ['number' => $this->order->number]))
            ->line(__('We have not received the transfer receipt of your order yet.'))
            ->line(__('Amount: :amount, Sham Cash account: :account', [
                'amount' => $this->order->formattedTotal(),
                'account' => app(StoreSettings::class)->get('sham_cash.account_number'),
            ]))
            ->line(__('Upload it before :deadline (Damascus time), or the order is cancelled automatically.', [
                'deadline' => $this->order->expires_at->timezone('Asia/Damascus')->format('Y-m-d H:i'),
            ]))
            ->action(__('Upload the receipt'), str_replace('{order}', $this->order->number, (string) config('services.storefront.order_url')));
    }
}
