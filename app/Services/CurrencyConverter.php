<?php

namespace App\Services;

use App\Enums\MarketingRounding;
use App\Exceptions\MissingExchangeRateException;
use App\Models\Currency;
use InvalidArgumentException;

/**
 * Converts base prices (USD cents) to a currency's minor units (BR-20, FR-CUR-04, FR-CUR-08).
 *
 * Arithmetic uses bcmath so the amount shown to the customer is exactly the amount
 * sent to Stripe (BR-21). Rounding is half-up on non-negative amounts.
 *
 * - Without marketing rounding, the amount is rounded to the currency's rounding_multiple
 *   (e.g. 10 for KWD/BHD/OMR so the third decimal is always 0, or 100 for SYP).
 * - With marketing rounding, the amount is rounded on whole currency units instead
 *   and that rule takes precedence over rounding_multiple.
 */
class CurrencyConverter
{
    private const SCALE = 10;

    public function fromUsdCents(int $usdCents, Currency $currency): int
    {
        if ($usdCents < 0) {
            throw new InvalidArgumentException('Amounts to convert must not be negative.');
        }

        if ($currency->rate_per_usd === null) {
            throw MissingExchangeRateException::forCurrency($currency->code);
        }

        $minorUnitsPerUnit = bcpow('10', (string) $currency->decimals, 0);

        $exactMinorUnits = bcdiv(
            bcmul(bcmul((string) $usdCents, (string) $currency->rate_per_usd, self::SCALE), $minorUnitsPerUnit, self::SCALE),
            '100',
            self::SCALE,
        );

        return match ($currency->marketing_rounding ?? MarketingRounding::None) {
            MarketingRounding::None => $this->roundToMultiple($exactMinorUnits, max(1, $currency->rounding_multiple)),
            MarketingRounding::Whole => $this->roundToMultiple($exactMinorUnits, (int) $minorUnitsPerUnit),
            MarketingRounding::EndsInNine => $this->roundUpToWholeEndingInNine($exactMinorUnits, $minorUnitsPerUnit),
        };
    }

    private function roundToMultiple(string $exactMinorUnits, int $multiple): int
    {
        $steps = $this->roundHalfUp(bcdiv($exactMinorUnits, (string) $multiple, self::SCALE));

        return (int) bcmul($steps, (string) $multiple, 0);
    }

    private function roundUpToWholeEndingInNine(string $exactMinorUnits, string $minorUnitsPerUnit): int
    {
        $wholeUnits = (int) $this->ceil(bcdiv($exactMinorUnits, $minorUnitsPerUnit, self::SCALE));
        $wholeUnits += (9 - $wholeUnits % 10 + 10) % 10;

        return (int) bcmul((string) $wholeUnits, $minorUnitsPerUnit, 0);
    }

    private function roundHalfUp(string $nonNegativeNumber): string
    {
        return bcadd($nonNegativeNumber, '0.5', 0);
    }

    private function ceil(string $nonNegativeNumber): string
    {
        $truncated = bcadd($nonNegativeNumber, '0', 0);

        return bccomp($nonNegativeNumber, $truncated, self::SCALE) === 1
            ? bcadd($truncated, '1', 0)
            : $truncated;
    }
}
