<?php

namespace Tests\Unit;

use App\Enums\MarketingRounding;
use App\Exceptions\MissingExchangeRateException;
use App\Models\Currency;
use App\Services\CurrencyConverter;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class CurrencyConverterTest extends TestCase
{
    /**
     * @param  array<string, mixed>  $attributes
     */
    private function currency(array $attributes): Currency
    {
        return new Currency($attributes + [
            'code' => 'TST',
            'decimals' => 2,
            'rate_per_usd' => '1',
            'rounding_multiple' => 1,
            'marketing_rounding' => MarketingRounding::None,
        ]);
    }

    /**
     * @return array<string, array{int, array<string, mixed>, int}>
     */
    public static function conversions(): array
    {
        return [
            'AED: $100.00 is 367.25 AED' => [10000, ['code' => 'AED', 'rate_per_usd' => '3.6725'], 36725],
            'KWD (TS-21): $100.00 is 30.700 KWD' => [10000, ['code' => 'KWD', 'decimals' => 3, 'rate_per_usd' => '0.307', 'rounding_multiple' => 10], 30700],
            'KWD: third decimal is rounded to 0 (3.78838 → 3.790)' => [1234, ['code' => 'KWD', 'decimals' => 3, 'rate_per_usd' => '0.307', 'rounding_multiple' => 10], 3790],
            'SYP: rounded to the nearest 100 pounds (160,420 → 160,400)' => [1234, ['code' => 'SYP', 'decimals' => 0, 'rate_per_usd' => '13000', 'rounding_multiple' => 100], 160400],
            'half a minor unit rounds up' => [1, ['rate_per_usd' => '1.5'], 2],
            'below half a minor unit rounds down' => [1, ['rate_per_usd' => '1.49'], 1],
            'zero stays zero' => [0, ['rate_per_usd' => '3.6725'], 0],
            'marketing whole: 1,503.15 → 1,503' => [40930, ['rate_per_usd' => '3.6725', 'marketing_rounding' => MarketingRounding::Whole], 150300],
            'marketing whole: 1,503.52 → 1,504' => [40940, ['rate_per_usd' => '3.6725', 'marketing_rounding' => MarketingRounding::Whole], 150400],
            'marketing ends in 9: 1,503.15 → 1,509' => [40930, ['rate_per_usd' => '3.6725', 'marketing_rounding' => MarketingRounding::EndsInNine], 150900],
            'marketing ends in 9 keeps an amount that already ends in 9' => [150900, ['rate_per_usd' => '1', 'marketing_rounding' => MarketingRounding::EndsInNine], 150900],
            'marketing ends in 9 on a 3-decimal currency: 3.788 → 9.000' => [1234, ['decimals' => 3, 'rate_per_usd' => '0.307', 'rounding_multiple' => 10, 'marketing_rounding' => MarketingRounding::EndsInNine], 9000],
        ];
    }

    /**
     * @param  array<string, mixed>  $currencyAttributes
     */
    #[DataProvider('conversions')]
    public function test_it_converts_usd_cents_to_rounded_minor_units(int $usdCents, array $currencyAttributes, int $expectedMinorUnits): void
    {
        $converted = (new CurrencyConverter)->fromUsdCents($usdCents, $this->currency($currencyAttributes));

        $this->assertSame($expectedMinorUnits, $converted);
    }

    public function test_it_refuses_a_currency_without_an_exchange_rate(): void
    {
        $this->expectException(MissingExchangeRateException::class);
        $this->expectExceptionMessage('SYP');

        (new CurrencyConverter)->fromUsdCents(1000, $this->currency(['code' => 'SYP', 'rate_per_usd' => null]));
    }

    public function test_it_refuses_negative_amounts(): void
    {
        $this->expectException(InvalidArgumentException::class);

        (new CurrencyConverter)->fromUsdCents(-1, $this->currency([]));
    }
}
