<?php

namespace App\Http\Requests\Api\V1;

use App\Enums\MarketCode;
use App\Models\Address;
use App\Models\Region;
use App\Rules\MobilePhone;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * A shipping address (FR-CHK-02..05, FR-ACC-04). The country (GCC) or governorate (Syria) decides the market.
 * GCC addresses need a street; Syrian ones a detailed address.
 */
class SaveAddressRequest extends FormRequest
{
    private ?Region $resolvedRegion = null;

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        /** @var Address|null $address */
        $address = $this->route('address')?->loadMissing('region.market');
        $presence = $address === null ? 'required' : 'sometimes';
        $region = $this->region();
        $isSyria = ($region ?? $address?->region)?->market->code === MarketCode::Sy;
        $regionCode = $region?->code ?? $address?->region->code ?? '';

        // Moving an address to another country or market needs a phone and address details valid there.
        $changesMarket = $region !== null && $region->market_id !== $address?->market_id;
        $changesCountry = $region !== null && substr($region->code, 0, 2) !== substr($address?->region->code ?? '', 0, 2);
        $detailsPresence = $address === null || $changesMarket ? ['required'] : ['sometimes', 'required'];

        return [
            'region' => [$presence, 'string', Rule::exists('regions', 'code')->where('is_active', true)],
            'recipient_name' => [$presence, 'string', 'max:120'],
            'phone' => [$changesCountry ? 'required' : $presence, 'string', 'max:25', new MobilePhone($regionCode)],
            'city' => [$presence, 'string', 'max:100'],
            'area' => [$presence, 'string', 'max:100'],
            'street' => [...($isSyria ? ['nullable'] : $detailsPresence), 'string', 'max:200'],
            'building' => ['nullable', 'string', 'max:100'],
            'address_details' => [...($isSyria ? $detailsPresence : ['nullable']), 'string', 'max:500'],
            'notes' => ['nullable', 'string', 'max:500'],
            'is_default' => ['sometimes', 'boolean'],
        ];
    }

    public function region(): ?Region
    {
        $code = $this->input('region');

        if (! is_string($code)) {
            return null;
        }

        return $this->resolvedRegion ??= Region::query()->with('market')->where('code', strtoupper($code))->where('is_active', true)->first();
    }

    /**
     * Columns to save: the region becomes region_id/market_id and the phone is stored in E.164.
     *
     * @return array<string, mixed>
     */
    public function addressAttributes(?Address $address = null): array
    {
        $attributes = collect($this->validated())->except(['region', 'is_default'])->all();
        $region = $this->region() ?? $address?->region;

        if ($this->region() !== null) {
            $attributes['region_id'] = $region->id;
            $attributes['market_id'] = $region->market_id;
        }

        if (isset($attributes['phone'])) {
            $attributes['phone'] = MobilePhone::normalize($attributes['phone'], $region->code);
        }

        return $attributes;
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('region'))) {
            $this->merge(['region' => strtoupper($this->input('region'))]);
        }
    }
}
