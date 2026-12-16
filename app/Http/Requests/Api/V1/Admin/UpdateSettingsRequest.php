<?php

namespace App\Http\Requests\Api\V1\Admin;

use App\Services\StoreSettings;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Arr;

/**
 * Partial update of store settings, sent nested by group:
 * { "settings": { "store": { "name_ar": "..." }, "sham_cash": { "receipt_deadline_hours": 24 } } }.
 */
class UpdateSettingsRequest extends FormRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $rules = ['settings' => ['required', 'array', $this->rejectUnknownSettings(...)]];

        foreach (StoreSettings::rules() as $key => $keyRules) {
            $rules['settings.'.$key] = $keyRules;
        }

        return $rules;
    }

    /**
     * The submitted settings keyed by their dotted setting name.
     *
     * @return array<string, mixed>
     */
    public function settingValues(): array
    {
        $submitted = $this->input('settings', []);
        $values = [];

        foreach ($this->settingKeys() as $key) {
            if (Arr::has($submitted, $key)) {
                $values[$key] = Arr::get($submitted, $key);
            }
        }

        return $values;
    }

    /**
     * @param  Closure(string): mixed  $fail
     */
    private function rejectUnknownSettings(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_array($value)) {
            return;
        }

        foreach (array_keys(Arr::dot($value)) as $submittedKey) {
            $isKnown = collect($this->settingKeys())->contains(
                fn (string $key): bool => $submittedKey === $key || str_starts_with($submittedKey, $key.'.'),
            );

            if (! $isKnown) {
                $fail(__('Unknown setting :key.', ['key' => $submittedKey]));
            }
        }
    }

    /**
     * @return list<string>
     */
    private function settingKeys(): array
    {
        return array_values(array_filter(array_keys(StoreSettings::definitions()), fn (string $key): bool => ! str_ends_with($key, '.*')));
    }
}
