<?php

namespace App\Enums;

/**
 * FR-DSC-01: a percentage (1-100) or a fixed amount in USD cents.
 */
enum CouponType: string
{
    case Percentage = 'percentage';
    case Fixed = 'fixed';
}
