<?php

namespace App\Enums;

/**
 * Disabled accounts cannot sign in (FR-ADM-05, FR-USR-03).
 */
enum UserStatus: string
{
    case Active = 'active';
    case Disabled = 'disabled';
}
