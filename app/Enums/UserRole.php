<?php

namespace App\Enums;

/**
 * The three account roles of FR-AUTH-09. Customers never access the dashboard.
 */
enum UserRole: string
{
    case Admin = 'admin';
    case Staff = 'staff';
    case Customer = 'customer';
}
