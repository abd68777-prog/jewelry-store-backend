<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * A mobile number valid for the delivery country: dialing code, number length and mobile prefix (FR-CHK-05).
 * Accepts local (0501234567), international (00971..., +971...) and spaced forms; normalize() returns E.164.
 */
class MobilePhone implements ValidationRule
{
    /**
     * Country => [dialing code, national number length, allowed first digits].
     *
     * @var array<string, array{0: string, 1: int, 2: list<string>}>
     */
    public const COUNTRIES = [
        'AE' => ['971', 9, ['5']],
        'SA' => ['966', 9, ['5']],
        'QA' => ['974', 8, ['3', '5', '6', '7']],
        'KW' => ['965', 8, ['4', '5', '6', '9']],
        'BH' => ['973', 8, ['3', '6']],
        'OM' => ['968', 8, ['7', '9']],
        'SY' => ['963', 9, ['9']],
    ];

    /**
     * @param  string  $country  ISO code, or a Syrian governorate code like SY-DI
     */
    public function __construct(private readonly string $country) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || self::normalize($value, $this->country) === null) {
            $fail(__('Enter a valid mobile number for the selected country.'));
        }
    }

    public static function normalize(string $phone, string $country): ?string
    {
        $rule = self::COUNTRIES[strtoupper(substr($country, 0, 2))] ?? null;

        if ($rule === null) {
            return null;
        }

        [$dialingCode, $length, $prefixes] = $rule;
        $digits = preg_replace('/[\s\-().]/', '', strtr($phone, ['٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9']));

        if (str_starts_with($digits, '+')) {
            $digits = substr($digits, 1);
        } elseif (str_starts_with($digits, '00')) {
            $digits = substr($digits, 2);
        } else {
            $digits = $dialingCode.ltrim($digits, '0');
        }

        if (! ctype_digit($digits) || ! str_starts_with($digits, $dialingCode)) {
            return null;
        }

        $national = ltrim(substr($digits, strlen($dialingCode)), '0');

        if (strlen($national) !== $length || ! in_array($national[0], $prefixes, true)) {
            return null;
        }

        return '+'.$dialingCode.$national;
    }
}
