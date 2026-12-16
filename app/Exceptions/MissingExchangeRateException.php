<?php

namespace App\Exceptions;

use Illuminate\Http\JsonResponse;

/**
 * Thrown when a price is requested in a currency whose exchange rate the admin has not set yet. Rendered as
 * 503 exchange_rate_missing so checkout stops instead of charging a wrong amount. The message is translated
 * when rendered, so the exception can be raised outside an HTTP request.
 */
class MissingExchangeRateException extends ApiException
{
    public static function forCurrency(string $currencyCode): self
    {
        return new self(
            'exchange_rate_missing',
            "No exchange rate is set for currency [{$currencyCode}].",
            503,
            ['currency' => $currencyCode],
        );
    }

    public function render(): JsonResponse
    {
        return response()->json([
            'code' => $this->errorCode,
            'message' => __('Prices in :currency are not available yet. Please try again later.', ['currency' => $this->extra['currency']]),
        ] + $this->extra, $this->status);
    }
}
