<?php

namespace App\Services\Catalog;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

/**
 * Readable, unique slugs per language generated from the name (FR-CAT-17). Arabic slugs keep Arabic letters
 * (browsers display them decoded) and drop diacritics and tatweel.
 */
class SlugGenerator
{
    public const MAX_LENGTH = 180;

    public static function slugify(string $value): string
    {
        $value = preg_replace('/[\x{064B}-\x{065F}\x{0670}\x{0640}]/u', '', $value) ?? $value;
        $value = mb_strtolower($value);
        $value = preg_replace('/[^\p{Arabic}\p{Nd}a-z]+/u', '-', $value) ?? $value;

        return mb_substr(trim($value, '-'), 0, self::MAX_LENGTH);
    }

    /**
     * A slug for the column that no other row of the model uses (soft-deleted rows included), suffixed -2, -3...
     *
     * @param  class-string<Model>  $modelClass
     */
    public function unique(string $modelClass, string $column, string $source, ?int $ignoreId = null): string
    {
        $base = self::slugify($source);

        if ($base === '') {
            $base = Str::lower(Str::random(8));
        }

        $slug = $base;
        $suffix = 2;

        while ($this->exists($modelClass, $column, $slug, $ignoreId)) {
            $slug = $base.'-'.$suffix++;
        }

        return $slug;
    }

    /**
     * @param  class-string<Model>  $modelClass
     */
    private function exists(string $modelClass, string $column, string $slug, ?int $ignoreId): bool
    {
        $query = in_array(SoftDeletes::class, class_uses_recursive($modelClass), true)
            ? $modelClass::withTrashed()
            : $modelClass::query();

        return $query
            ->where($column, $slug)
            ->when($ignoreId !== null, fn ($query) => $query->whereKeyNot($ignoreId))
            ->exists();
    }
}
