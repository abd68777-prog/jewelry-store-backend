<?php

namespace App\Services;

use Illuminate\Support\Str;

/**
 * Normalizes text for search (FR-SF-09): أ/إ/آ → ا, ة → ه, ى → ي, strips diacritics and tatweel,
 * lower-cases Latin letters and collapses whitespace. Apply to both stored text and search queries.
 */
class ArabicNormalizer
{
    public static function normalize(?string $text): string
    {
        if ($text === null || $text === '') {
            return '';
        }

        $text = preg_replace('/[\x{064B}-\x{065F}\x{0670}\x{0640}]/u', '', $text) ?? $text;
        $text = strtr($text, ['أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا', 'ٱ' => 'ا', 'ة' => 'ه', 'ى' => 'ي']);

        return Str::of($text)->lower()->squish()->value();
    }
}
