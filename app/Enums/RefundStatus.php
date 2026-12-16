<?php

namespace App\Enums;

/**
 * Whether a refund reached the customer. Only succeeded refunds count in the order's payment status.
 */
enum RefundStatus: string
{
    case Pending = 'pending';
    case Succeeded = 'succeeded';
    case Failed = 'failed';
}
