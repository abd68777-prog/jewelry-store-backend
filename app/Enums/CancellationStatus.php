<?php

namespace App\Enums;

/**
 * State of a customer's request to cancel a confirmed order.
 */
enum CancellationStatus: string
{
    case Pending = 'pending';
    case Approved = 'approved';
    case Declined = 'declined';
}
