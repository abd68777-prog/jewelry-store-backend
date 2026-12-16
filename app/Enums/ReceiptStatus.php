<?php

namespace App\Enums;

/**
 * The review state of an uploaded Sham Cash receipt (UC-06).
 */
enum ReceiptStatus: string
{
    case UnderReview = 'under_review';
    case Approved = 'approved';
    case Rejected = 'rejected';
}
