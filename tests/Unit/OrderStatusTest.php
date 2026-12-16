<?php

namespace Tests\Unit;

use App\Enums\OrderStatus;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class OrderStatusTest extends TestCase
{
    /**
     * @return array<string, array{OrderStatus, OrderStatus}>
     */
    public static function allowedTransitionProvider(): array
    {
        return [
            'stripe webhook confirms' => [OrderStatus::PendingPayment, OrderStatus::Confirmed],
            'sham cash receipt uploaded' => [OrderStatus::PendingPayment, OrderStatus::PendingReceiptReview],
            'unpaid order expires' => [OrderStatus::PendingPayment, OrderStatus::Cancelled],
            'receipt approved' => [OrderStatus::PendingReceiptReview, OrderStatus::Confirmed],
            'receipt rejected' => [OrderStatus::PendingReceiptReview, OrderStatus::Rejected],
            'start processing' => [OrderStatus::Confirmed, OrderStatus::Processing],
            'ship' => [OrderStatus::Processing, OrderStatus::Shipped],
            'deliver' => [OrderStatus::Shipped, OrderStatus::Delivered],
            'return' => [OrderStatus::Delivered, OrderStatus::Returned],
        ];
    }

    #[DataProvider('allowedTransitionProvider')]
    public function test_allowed_transitions_are_accepted(OrderStatus $from, OrderStatus $to): void
    {
        $this->assertTrue($from->canTransitionTo($to));
    }

    /**
     * @return array<string, array{OrderStatus, OrderStatus}>
     */
    public static function forbiddenTransitionProvider(): array
    {
        return [
            'skip payment straight to shipped' => [OrderStatus::PendingPayment, OrderStatus::Shipped],
            'cancel after shipping' => [OrderStatus::Shipped, OrderStatus::Cancelled],
            'reject a stripe order' => [OrderStatus::Confirmed, OrderStatus::Rejected],
            'move backwards' => [OrderStatus::Delivered, OrderStatus::Processing],
            'revive a cancelled order' => [OrderStatus::Cancelled, OrderStatus::Confirmed],
            'same status' => [OrderStatus::Confirmed, OrderStatus::Confirmed],
        ];
    }

    #[DataProvider('forbiddenTransitionProvider')]
    public function test_forbidden_transitions_are_rejected(OrderStatus $from, OrderStatus $to): void
    {
        $this->assertFalse($from->canTransitionTo($to));
    }

    public function test_only_rejected_cancelled_and_returned_are_final(): void
    {
        $finalStatuses = array_values(array_filter(
            OrderStatus::cases(),
            fn (OrderStatus $status): bool => $status->isFinal(),
        ));

        $this->assertSame([OrderStatus::Rejected, OrderStatus::Cancelled, OrderStatus::Returned], $finalStatuses);
    }
}
