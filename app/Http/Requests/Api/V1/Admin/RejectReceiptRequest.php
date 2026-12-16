<?php

namespace App\Http\Requests\Api\V1\Admin;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * The reason is shown to the customer (FR-SC-06). allow_reupload asks for a clearer image instead of ending the
 * order (FR-SC-08).
 */
class RejectReceiptRequest extends FormRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'reason' => ['required', 'string', 'max:500'],
            'allow_reupload' => ['sometimes', 'boolean'],
        ];
    }
}
