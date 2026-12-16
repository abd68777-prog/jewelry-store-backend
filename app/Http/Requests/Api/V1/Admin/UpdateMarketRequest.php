<?php

namespace App\Http\Requests\Api\V1\Admin;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * The free-shipping threshold belongs to the shipping section (FR-SHP-04); the WhatsApp number and the
 * default market are store settings for the admin only (FR-SET-01, FR-SET-04).
 */
class UpdateMarketRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        if ($this->hasAny(['whatsapp_number', 'is_default']) && ! $user->can('settings.manage')) {
            return false;
        }

        return ! $this->has('free_shipping_threshold_cents') || $user->can('shipping.edit');
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'free_shipping_threshold_cents' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:100000000'],
            'whatsapp_number' => ['sometimes', 'nullable', 'string', 'regex:/^\+[1-9]\d{7,14}$/'],
            'is_default' => ['sometimes', 'required', 'accepted'],
        ];
    }
}
