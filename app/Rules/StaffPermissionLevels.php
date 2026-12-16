<?php

namespace App\Rules;

use App\Enums\DashboardSection;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Translation\PotentiallyTranslatedString;

/**
 * Validates a staff permission map: { section: level }, where each section is a staff-assignable section
 * of SRS §6.2 and the level is one of that section's levels or "none".
 */
class StaffPermissionLevels implements ValidationRule
{
    /**
     * Run the validation rule.
     *
     * @param  Closure(string, ?string=): PotentiallyTranslatedString  $fail
     */
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_array($value) || array_is_list($value) && $value !== []) {
            $fail(__('validation.array'));

            return;
        }

        foreach ($value as $sectionName => $level) {
            $section = DashboardSection::tryFrom((string) $sectionName);
            $allowedLevels = $section ? ['none', ...array_keys($section->staffLevels())] : [];

            if ($section === null || $section->staffLevels() === [] || ! in_array($level, $allowedLevels, true)) {
                $fail(__('The permission level :level is not valid for section :section.', ['level' => (string) json_encode($level), 'section' => $sectionName]));
            }
        }
    }
}
