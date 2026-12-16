<?php

namespace App\Enums;

/**
 * Customer account type of FR-WHS-02. Accounts are retail until an admin approves them as traders.
 */
enum CustomerType: string
{
    case Retail = 'retail';
    case Trader = 'trader';
}
