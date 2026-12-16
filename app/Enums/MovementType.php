<?php

namespace App\Enums;

/**
 * Stock movement types of FR-INV-03.
 */
enum MovementType: string
{
    case Inbound = 'inbound';
    case Sale = 'sale';
    case Return = 'return';
    case Adjustment = 'adjustment';
    case Reservation = 'reservation';
    case Release = 'release';

    /**
     * Whether the movement changes reserved quantity rather than on-hand quantity.
     */
    public function affectsReservedQuantity(): bool
    {
        return in_array($this, [self::Reservation, self::Release], true);
    }
}
