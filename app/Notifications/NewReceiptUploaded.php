<?php

namespace App\Notifications;

use App\Models\Payment;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Tells the store that a Sham Cash receipt waits for review (FR-SC-05, FR-NTF-10).
 */
class NewReceiptUploaded extends Notification implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    public function __construct(public readonly Payment $payment) {}

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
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
        $order = $this->payment->order;

        return (new MailMessage)
            ->subject(__('New receipt for order :number', ['number' => $order->number]))
            ->line(__('A Sham Cash receipt was uploaded and waits for your review.'))
            ->line(__('Order: :number, market: :market, amount: :amount', [
                'number' => $order->number,
                'market' => $order->market->{'name_'.app()->getLocale()},
                'amount' => $order->formattedTotal(),
            ]))
            ->action(__('Review the receipt'), str_replace('{receipt}', (string) $this->payment->id, (string) config('services.storefront.receipt_review_url')));
    }
}
