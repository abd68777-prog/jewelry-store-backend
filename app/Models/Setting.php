<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * One store setting row. Read and write settings through App\Services\StoreSettings, which owns
 * the list of keys, their defaults and which of them are encrypted.
 */
#[Fillable(['key', 'value', 'updated_by'])]
class Setting extends Model
{
    //
}
