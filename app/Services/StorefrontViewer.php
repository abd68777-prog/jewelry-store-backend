<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * The optional signed-in customer on public storefront endpoints, and whether they see wholesale prices:
 * an approved trader in a market where wholesale is enabled (FR-WHS, #24).
 */
class StorefrontViewer
{
    public function __construct(
        private readonly Request $request,
        private readonly MarketContext $marketContext,
    ) {}

    public function user(): ?User
    {
        return $this->request->bearerToken() ? Auth::guard('clerk')->user() : null;
    }

    public function seesWholesalePrices(): bool
    {
        return $this->marketContext->market()->wholesale_enabled && $this->user()?->isApprovedTrader() === true;
    }
}
