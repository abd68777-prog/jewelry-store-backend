<?php

namespace App\Http\Requests\Api\V1\Admin;

use App\Enums\CouponType;
use App\Enums\MarketCode;
use App\Models\Coupon;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Create or edit a discount code (FR-DSC-01..05). value is a percentage (1-100) or a fixed amount in USD cents.
 */
class SaveCouponRequest extends FormRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        /** @var Coupon|null $coupon */
        $coupon = $this->route('coupon');
        $presence = $coupon === null ? 'required' : 'sometimes';

        return [
            'code' => [$presence, 'string', 'max:40', 'regex:/^[A-Z0-9_-]+$/', Rule::unique('coupons', 'code')->ignore($coupon)],
            'type' => [$presence, Rule::enum(CouponType::class)],
            'value' => [$presence, 'integer', 'min:1', 'max:100000000'],
            'market' => ['sometimes', 'nullable', Rule::enum(MarketCode::class)],
            'starts_at' => ['sometimes', 'nullable', 'date'],
            'ends_at' => ['sometimes', 'nullable', 'date'],
            'usage_limit' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'per_customer_limit' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'min_subtotal_cents' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'applies_to_wholesale' => ['sometimes', 'boolean'],
            'is_active' => ['sometimes', 'boolean'],
            'description' => ['sometimes', 'nullable', 'string', 'max:500'],
            'category_ids' => ['sometimes', 'array'],
            'category_ids.*' => ['integer', 'distinct', Rule::exists('categories', 'id')],
        ];
    }

    /**
     * @return array<int, callable>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                $type = $this->input('type', $this->route('coupon')?->type->value);
                $value = $this->input('value', $this->route('coupon')?->value);

                if ($type === CouponType::Percentage->value && $value > 100) {
                    $validator->errors()->add('value', __('A percentage must be between 1 and 100.'));
                }
            },
            function (Validator $validator): void {
                if ($validator->errors()->hasAny(['starts_at', 'ends_at'])) {
                    return;
                }

                $startsAt = $this->has('starts_at') ? $this->date('starts_at') : $this->route('coupon')?->starts_at;
                $endsAt = $this->has('ends_at') ? $this->date('ends_at') : $this->route('coupon')?->ends_at;

                if ($startsAt !== null && $endsAt !== null && $endsAt->lessThanOrEqualTo($startsAt)) {
                    $validator->errors()->add('ends_at', __('The end date must be after the start date.'));
                }
            },
        ];
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('code'))) {
            $this->merge(['code' => Coupon::normalizeCode($this->input('code'))]);
        }

        if (is_string($this->input('market'))) {
            $this->merge(['market' => strtoupper($this->input('market'))]);
        }
    }
}
