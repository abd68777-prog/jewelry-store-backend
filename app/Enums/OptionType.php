<?php

namespace App\Enums;

/**
 * The two variant dimensions of FR-CAT-05: metal/colour and size.
 */
enum OptionType: string
{
    case Metal = 'metal';
    case Size = 'size';
}
