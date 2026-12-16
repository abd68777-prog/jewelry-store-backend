<?php

namespace App\Exceptions;

/**
 * One or more variants do not have enough available stock in the market (BR-06..08, UC-03 5a).
 * The response lists every affected variant so the storefront can show them.
 */
class InsufficientStockException extends ApiException
{
    /**
     * @param  list<array{variant_id: int, sku: string, requested: int, available: int}>  $shortages
     */
    public function __construct(public readonly array $shortages)
    {
        parent::__construct(
            'insufficient_stock',
            __('Some items are no longer available in the requested quantity.'),
            409,
            ['items' => $shortages],
        );
    }
}
