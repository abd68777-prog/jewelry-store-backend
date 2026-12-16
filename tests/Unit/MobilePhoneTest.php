<?php

namespace Tests\Unit;

use App\Rules\MobilePhone;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Mobile numbers per delivery country (FR-CHK-04).
 */
class MobilePhoneTest extends TestCase
{
    /**
     * @return array<string, array{0: string, 1: string, 2: string|null}>
     */
    public static function numbers(): array
    {
        return [
            'UAE local' => ['050 123 4567', 'AE', '+971501234567'],
            'UAE international' => ['+971-50-123-4567', 'AE', '+971501234567'],
            'UAE 00 prefix' => ['00971501234567', 'AE', '+971501234567'],
            'Arabic digits' => ['٠٥٠١٢٣٤٥٦٧', 'AE', '+971501234567'],
            'Kuwait' => ['5123 4567', 'KW', '+96551234567'],
            'Syrian governorate' => ['0944 123 456', 'SY-DI', '+963944123456'],
            'too short' => ['05012345', 'AE', null],
            'landline prefix' => ['04 123 4567', 'AE', null],
            'other country code' => ['+966501234567', 'AE', null],
            'unknown country' => ['0501234567', 'US', null],
            'letters' => ['05O1234567', 'AE', null],
            'dialing code only' => ['+971', 'AE', null],
            'empty' => ['', 'AE', null],
        ];
    }

    #[DataProvider('numbers')]
    public function test_numbers_are_normalized_to_e164(string $input, string $country, ?string $expected): void
    {
        $this->assertSame($expected, MobilePhone::normalize($input, $country));
    }
}
