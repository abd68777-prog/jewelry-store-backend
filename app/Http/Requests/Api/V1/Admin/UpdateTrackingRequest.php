<?php

namespace App\Http\Requests\Api\V1\Admin;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Carrier, tracking number and link, entered by hand and all optional (FR-ORD-04).
 */
class UpdateTrackingRequest extends FormRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'tracking_carrier' => ['sometimes', 'nullable', 'string', 'max:100'],
            'tracking_number' => ['sometimes', 'nullable', 'string', 'max:100'],
            'tracking_url' => ['sometimes', 'nullable', 'url:http,https', 'max:500'],
        ];
    }

    /**
     * @return array<string, string|null>
     */
    public function tracking(): array
    {
        return $this->safe()->only(['tracking_carrier', 'tracking_number', 'tracking_url']);
    }
}
