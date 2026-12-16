<?php

namespace App\Http\Requests\Api\V1;

use App\Exceptions\ApiException;
use App\Models\Region;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Placing an order (FR-CHK-01..08): a saved address or a new one, the accepted terms, and the total the customer
 * saw, so nobody pays an amount other than the one shown. The Idempotency-Key header stops double orders.
 */
class PlaceOrderRequest extends FormRequest
{
    private ?SaveAddressRequest $newAddress = null;

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $addressRules = $this->has('address')
            ? collect($this->newAddress()->rules())->except('is_default')->mapWithKeys(fn (array $rules, string $field): array => ["address.{$field}" => $rules])->all()
            : [];

        return [
            'address_id' => ['required_without:address', 'prohibits:address', 'integer'],
            'address' => ['required_without:address_id', 'array'],
            ...$addressRules,
            'save_address' => ['sometimes', 'boolean'],
            'accept_terms' => ['required', 'accepted'],
            'expected_total' => ['required', 'integer', 'min:0'],
        ];
    }

    public function idempotencyKey(): string
    {
        $key = (string) $this->header('Idempotency-Key');

        if (preg_match('/^[A-Za-z0-9_-]{8,64}$/', $key) !== 1) {
            throw new ApiException('idempotency_key_required', __('Send a unique Idempotency-Key header with the order.'), 400);
        }

        return $key;
    }

    public function newAddressRegion(): ?Region
    {
        return $this->newAddress()->region();
    }

    /**
     * Address columns of the new address, with the phone in E.164.
     *
     * @return array<string, mixed>
     */
    public function newAddressAttributes(): array
    {
        return $this->newAddress()->setValidator(validator($this->newAddress()->all(), $this->newAddress()->rules()))->addressAttributes();
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('address.region'))) {
            $this->merge(['address' => ['region' => strtoupper($this->input('address.region'))] + $this->input('address')]);
        }
    }

    /**
     * The "address" object as its own request, so a new address follows the same rules here and in the address book.
     */
    private function newAddress(): SaveAddressRequest
    {
        return $this->newAddress ??= SaveAddressRequest::create('/', 'POST', (array) $this->input('address'));
    }
}
