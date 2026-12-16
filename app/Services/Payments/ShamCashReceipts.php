<?php

namespace App\Services\Payments;

use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\ReceiptStatus;
use App\Exceptions\ApiException;
use App\Models\Order;
use App\Models\Payment;
use App\Models\User;
use App\Notifications\NewReceiptUploaded;
use App\Services\AuditLogger;
use App\Services\Inventory\StockService;
use App\Services\Orders\OrderStateMachine;
use App\Services\StoreSettings;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * Manual payment in Syria: transfer instructions, the uploaded receipt and its review (UC-04, UC-06, FR-SC-01..08).
 * Receipts are private files under random names; only the order's customer and receipt reviewers can open them.
 */
class ShamCashReceipts
{
    private const DISK = 'local';

    public function __construct(
        private readonly OrderStateMachine $stateMachine,
        private readonly StockService $stock,
        private readonly StoreSettings $settings,
        private readonly AuditLogger $auditLogger,
    ) {}

    /**
     * Without an account number the customer has nowhere to transfer to.
     */
    public function isConfigured(): bool
    {
        return filled($this->settings->get('sham_cash.account_number'));
    }

    public function newDeadline(): Carbon
    {
        return now()->addHours((int) $this->settings->get('sham_cash.receipt_deadline_hours'));
    }

    /**
     * What the customer needs to transfer the money, while the order waits for it. is_available tells them before
     * they pay that a piece was sold in the meantime (UC-04 4c).
     *
     * @return array{account_number: string|null, account_holder: string|null, instructions: string|null, is_available: bool}|null
     */
    public function instructions(Order $order): ?array
    {
        if (! $order->canUploadReceipt()) {
            return null;
        }

        $lines = $order->stockLines();
        $available = $this->stock->available(array_keys($lines), $order->market);

        return [
            'account_number' => $this->settings->get('sham_cash.account_number'),
            'account_holder' => $this->settings->get('sham_cash.account_holder'),
            'instructions' => $this->settings->get('sham_cash.instructions_'.(app()->getLocale() === 'en' ? 'en' : 'ar')),
            'is_available' => collect($lines)->every(fn (int $quantity, int $variantId): bool => $available[$variantId] >= $quantity),
        ];
    }

    /**
     * Store the receipt and send the order to review, holding its pieces. The receipt is accepted even when a piece
     * was sold meanwhile: the customer may have paid already, so a reviewer decides.
     *
     * @throws ApiException invalid_transition, receipt_deadline_passed
     */
    public function upload(Order $order, UploadedFile $file, ?string $transactionNumber, ?string $customerNote): Order
    {
        $path = $file->storeAs("receipts/{$order->id}", Str::uuid().'.'.$file->extension(), self::DISK);

        if ($path === false) {
            throw new RuntimeException('The receipt could not be stored.');
        }

        try {
            $payment = DB::transaction(function () use ($order, $file, $path, $transactionNumber, $customerNote): Payment {
                $current = Order::query()->lockForUpdate()->findOrFail($order->id);

                if ($current->status === OrderStatus::PendingPayment && $current->expires_at?->isPast()) {
                    throw new ApiException('receipt_deadline_passed', __('The time to upload the receipt has ended.'), 409);
                }

                $this->stateMachine->transition($order, OrderStatus::PendingReceiptReview, $order->user, attributes: ['expires_at' => null]);

                return $order->payments()->create([
                    'method' => PaymentMethod::ShamCash,
                    'status' => PaymentStatus::Unpaid,
                    'amount' => $order->total,
                    'currency' => $order->currency,
                    'receipt_path' => $path,
                    'receipt_mime' => $file->getMimeType(),
                    'transaction_number' => $transactionNumber,
                    'customer_note' => $customerNote,
                ]);
            });
        } catch (Throwable $exception) {
            Storage::disk(self::DISK)->delete($path);

            throw $exception;
        }

        $adminEmail = $this->settings->get('notifications.admin_email');

        if (filled($adminEmail)) {
            Notification::route('mail', $adminEmail)->notify((new NewReceiptUploaded($payment))->locale('ar'));
        }

        return $order;
    }

    /**
     * The reviewer saw the money arrive (FR-SC-06, BR-13).
     *
     * @throws ApiException receipt_already_reviewed, insufficient_stock
     */
    public function approve(Payment $payment, User $reviewer): void
    {
        DB::transaction(function () use ($payment, $reviewer): void {
            $order = $this->lockForReview($payment);

            $payment->fill(['status' => PaymentStatus::Paid, 'paid_at' => now(), 'reviewed_by' => $reviewer->id, 'reviewed_at' => now()])->save();
            $this->stateMachine->transition($order, OrderStatus::Confirmed, $reviewer, attributes: ['payment_status' => PaymentStatus::Paid]);
            $this->auditLogger->record($reviewer, 'receipt.approved', $payment, ['new' => ['order' => $order->number]]);
        });
    }

    /**
     * The money did not arrive, or the image is unreadable. The second case may send the order back once for a new
     * receipt, with a new deadline (FR-SC-08); otherwise the rejection is final.
     *
     * @throws ApiException receipt_already_reviewed, receipt_reupload_used
     */
    public function reject(Payment $payment, User $reviewer, string $reason, bool $allowReupload): void
    {
        DB::transaction(function () use ($payment, $reviewer, $reason, $allowReupload): void {
            $order = $this->lockForReview($payment);

            if ($allowReupload && ! $order->canAskForNewReceipt()) {
                throw new ApiException('receipt_reupload_used', __('A new receipt was already requested once for this order.'), 409);
            }

            $payment->fill(['status' => PaymentStatus::Failed, 'rejection_reason' => $reason, 'reviewed_by' => $reviewer->id, 'reviewed_at' => now()])->save();

            $allowReupload
                ? $this->stateMachine->transition($order, OrderStatus::PendingPayment, $reviewer, $reason, ['expires_at' => $this->newDeadline(), 'receipt_reminder_sent_at' => null])
                : $this->stateMachine->transition($order, OrderStatus::Rejected, $reviewer, $reason, ['payment_status' => PaymentStatus::Failed]);

            $this->auditLogger->record($reviewer, 'receipt.rejected', $payment, ['new' => ['order' => $order->number, 'reason' => $reason, 'allow_reupload' => $allowReupload]]);
        });
    }

    public function file(Payment $payment): StreamedResponse
    {
        $disk = Storage::disk(self::DISK);

        if ($payment->receipt_path === null || ! $disk->exists($payment->receipt_path)) {
            throw new ApiException('not_found', __('errors.not_found'), 404);
        }

        return $disk->response($payment->receipt_path, headers: [
            'Content-Type' => $payment->receipt_mime,
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    /**
     * Of two reviewers deciding at once only the first succeeds; the second learns what was decided (UC-06 4b).
     */
    private function lockForReview(Payment $payment): Order
    {
        $order = Order::query()->lockForUpdate()->findOrFail($payment->order_id);
        $payment->refresh();

        if ($payment->receiptStatus() !== ReceiptStatus::UnderReview) {
            throw new ApiException('receipt_already_reviewed', __('This receipt was already reviewed.'), 409, [
                'status' => $payment->receiptStatus(),
                'reviewer' => $payment->reviewer?->name,
                'reviewed_at' => $payment->reviewed_at,
            ]);
        }

        return $order;
    }
}
