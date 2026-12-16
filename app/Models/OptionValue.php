<?php

namespace App\Models;

use App\Enums\OptionType;
use Database\Factories\OptionValueFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * A metal/colour or size value that variants combine (FR-CAT-05, FR-SET-04).
 */
#[Fillable(['type', 'code', 'name_ar', 'name_en', 'color_hex', 'sort_order', 'is_active'])]
class OptionValue extends Model
{
    /** @use HasFactory<OptionValueFactory> */
    use HasFactory;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'type' => OptionType::class,
            'is_active' => 'boolean',
            'sort_order' => 'integer',
        ];
    }
}
