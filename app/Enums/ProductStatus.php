<?php

namespace App\Enums;

/**
 * Product lifecycle (FR-CAT-12). Only published products are shown to visitors.
 */
enum ProductStatus: string
{
    case Draft = 'draft';
    case Published = 'published';
    case Archived = 'archived';
}
