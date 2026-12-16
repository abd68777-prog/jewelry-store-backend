<?php

namespace App\Enums;

/**
 * What an order currently does to stock: nothing, holds its pieces, or has deducted them (SRS §6.1).
 */
enum StockState: string
{
    case None = 'none';
    case Reserved = 'reserved';
    case Deducted = 'deducted';
}
