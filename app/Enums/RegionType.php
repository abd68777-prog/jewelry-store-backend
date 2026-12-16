<?php

namespace App\Enums;

/**
 * A delivery destination inside a market: a GCC country or a Syrian governorate.
 */
enum RegionType: string
{
    case Country = 'country';
    case Governorate = 'governorate';
}
