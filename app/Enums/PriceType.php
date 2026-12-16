<?php

namespace App\Enums;

/**
 * The price an order line was sold at (FR-WHS-10).
 */
enum PriceType: string
{
    case Retail = 'retail';
    case Wholesale = 'wholesale';
}
