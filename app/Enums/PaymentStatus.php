<?php

namespace App\Enums;

/**
 * Payment state of an order, independent of OrderStatus (SRS §6.1).
 */
enum PaymentStatus: string
{
    case Unpaid = 'unpaid';
    case Paid = 'paid';
    case Failed = 'failed';
    case Refunded = 'refunded';
    case PartiallyRefunded = 'partially_refunded';
}
