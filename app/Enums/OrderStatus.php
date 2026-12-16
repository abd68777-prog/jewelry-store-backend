<?php

namespace App\Enums;

/**
 * Order lifecycle of SRS §6.1. Payment state is tracked separately in PaymentStatus.
 */
enum OrderStatus: string
{
    case PendingPayment = 'pending_payment';
    case PendingReceiptReview = 'pending_receipt_review';
    case Confirmed = 'confirmed';
    case Processing = 'processing';
    case Shipped = 'shipped';
    case Delivered = 'delivered';
    case Rejected = 'rejected';
    case Cancelled = 'cancelled';
    case Returned = 'returned';

    /**
     * The statuses this one may move to (FR-ORD-04). A receipt review may also send the order back to "pending
     * payment" for a clearer receipt (FR-SC-08).
     *
     * @return list<self>
     */
    public function allowedTransitions(): array
    {
        return match ($this) {
            self::PendingPayment => [self::Confirmed, self::PendingReceiptReview, self::Cancelled],
            self::PendingReceiptReview => [self::Confirmed, self::Rejected, self::PendingPayment],
            self::Confirmed => [self::Processing, self::Cancelled],
            self::Processing => [self::Shipped, self::Cancelled],
            self::Shipped => [self::Delivered],
            self::Delivered => [self::Returned],
            self::Rejected, self::Cancelled, self::Returned => [],
        };
    }

    public function canTransitionTo(self $next): bool
    {
        return in_array($next, $this->allowedTransitions(), true);
    }

    public function isFinal(): bool
    {
        return $this->allowedTransitions() === [];
    }
}
