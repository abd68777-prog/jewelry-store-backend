<?php

namespace App\Http\Requests\Api\V1;

use App\Models\Market;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Store-owned profile fields. Name and email are owned by Clerk and synced from its webhook.
 * The chosen market is remembered on the account (FR-MKT-03).
 */
class UpdateProfileRequest extends FormRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'phone' => ['sometimes', 'required', 'string', 'regex:/^\+[1-9]\d{7,14}$/'],
            'locale' => ['sometimes', 'required', 'string', 'in:ar,en'],
            'market' => ['sometimes', 'required', 'string', Rule::exists('markets', 'code')],
        ];
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('market'))) {
            $this->merge(['market' => strtoupper($this->input('market'))]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function profileAttributes(): array
    {
        $attributes = $this->safe()->except('market');

        if ($this->has('market')) {
            $attributes['last_market_id'] = Market::query()->where('code', $this->validated('market'))->value('id');
        }

        return $attributes;
    }
}
