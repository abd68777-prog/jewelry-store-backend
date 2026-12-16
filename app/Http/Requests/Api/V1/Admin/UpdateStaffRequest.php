<?php

namespace App\Http\Requests\Api\V1\Admin;

use App\Enums\UserStatus;
use App\Rules\StaffPermissionLevels;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateStaffRequest extends FormRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'name' => ['sometimes', 'required', 'string', 'max:100'],
            'permissions' => ['sometimes', new StaffPermissionLevels],
            'status' => ['sometimes', 'required', Rule::enum(UserStatus::class)],
        ];
    }
}
