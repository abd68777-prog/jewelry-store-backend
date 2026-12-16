<?php

namespace App\Services\Catalog;

use App\Models\Currency;
use App\Services\CurrencyConverter;
use App\Services\MarketContext;

/**
 * Prices in the visitor's display currency (BR-20, FR-CUR-04..05). Amounts are integers in the currency's minor
 * units, with the currency code and decimals so the storefront formats them (FR-L10N-06).
 */
class StorefrontPricing
{
    public function __construct(
        private readonly MarketContext $marketContext,
        private readonly CurrencyConverter $converter,
    ) {}

    public function currency(): ?Currency
    {
        return $this->marketContext->currency();
    }

    /**
     * Null when there is no amount, or the currency has no exchange rate yet (SYP until the admin sets it).
     *
     * @return array{amount: int, currency: string, decimals: int}|null
     */
    public function money(?int $usdCents): ?array
    {
        $currency = $this->currency();

        if ($usdCents === null || $currency === null || $currency->rate_per_usd === null) {
            return null;
        }

        return [
            'amount' => $this->converter->fromUsdCents($usdCents, $currency),
            'currency' => $currency->code,
            'decimals' => $currency->decimals,
        ];
    }

    /**
     * Convert an amount the visitor typed in major units of the display currency (e.g. "150.5") to USD cents,
     * for the price-range filter (FR-SF-08). Rounded down for a minimum, up for a maximum.
     */
    public function toUsdCents(string $amount, bool $roundUp = false): ?int
    {
        $currency = $this->currency();

        if ($currency === null || $currency->rate_per_usd === null || bccomp((string) $currency->rate_per_usd, '0', 8) !== 1) {
            return null;
        }

        $exact = bcdiv(bcmul($amount, '100', 10), (string) $currency->rate_per_usd, 10);
        $whole = bcadd($exact, '0', 0);

        if ($roundUp && bccomp($exact, $whole, 10) === 1) {
            $whole = bcadd($whole, '1', 0);
        }

        return (int) $whole;
    }
}
