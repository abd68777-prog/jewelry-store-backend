<?php

namespace App\Enums;

/**
 * Lifecycle of a wholesale account request (FR-WHS-06, SRS §9.1 TraderProfile).
 */
enum TraderStatus: string
{
    case Pending = 'pending';
    case Approved = 'approved';
    case Rejected = 'rejected';
    case Suspended = 'suspended';
}
