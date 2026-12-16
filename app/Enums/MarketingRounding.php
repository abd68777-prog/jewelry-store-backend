<?php

namespace App\Enums;

/**
 * Optional marketing-price rounding applied after the currency's own rounding (FR-CUR-08).
 */
enum MarketingRounding: string
{
    case None = 'none';

    /** Round to the nearest whole currency unit, e.g. 1,503.40 → 1,503. */
    case Whole = 'whole';

    /** Round up to the next whole unit ending in 9, e.g. 1,503.40 → 1,509. */
    case EndsInNine = 'ends_in_nine';
}
