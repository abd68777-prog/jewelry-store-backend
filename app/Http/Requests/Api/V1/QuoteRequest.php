<?php

namespace App\Http\Requests\Api\V1;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * The delivery destination of a checkout quote: a saved address of the customer, or a country/governorate code.
 */
class QuoteRequest extends FormRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'address_id' => ['required_without:region', 'nullable', 'integer'],
            'region' => ['required_without:address_id', 'nullable', 'string', 'max:10'],
        ];
    }
}
