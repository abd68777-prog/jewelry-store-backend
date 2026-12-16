<?php

namespace App\Http\Requests\Api\V1\Admin;

use App\Enums\OrderStatus;
use App\Models\Order;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\Rule;

/**
 * A manual status change (FR-ORD-03..06). Cancelling needs a reason, which the customer sees; the tracking details
 * are saved with "shipped".
 */
class ChangeOrderStatusRequest extends UpdateTrackingRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'status' => ['required', Rule::enum(OrderStatus::class)->only(Order::MANUAL_STATUSES)],
            'reason' => ['nullable', 'required_if:status,'.OrderStatus::Cancelled->value, 'string', 'max:500'],
            ...parent::rules(),
        ];
    }

    public function status(): OrderStatus
    {
        return $this->enum('status', OrderStatus::class);
    }
}
