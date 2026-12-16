<?php

namespace App\Services;

use App\Models\Currency;
use App\Models\Market;
use App\Models\Region;

/**
 * The market and country/governorate the current request is served in (FR-MKT-05, FR-CUR-05). Set by the
 * ResolveMarket middleware from the X-Market and X-Region headers. Without them the default market and its
 * first active region are used. The region decides the display currency. Bound per request (scoped).
 */
class MarketContext
{
    private ?Market $market = null;

    private ?Region $region = null;

    public function set(Market $market): void
    {
        $this->market = $market;
        $this->region = null;
    }

    /**
     * Forget the resolved market and region, so a long-lived container never leaks them into the next request.
     */
    public function reset(): void
    {
        $this->market = null;
        $this->region = null;
    }

    public function setRegion(Region $region): void
    {
        $this->region = $region;
    }

    public function market(): Market
    {
        return $this->market ??= Market::query()->orderByDesc('is_default')->orderBy('id')->firstOrFail();
    }

    /**
     * The visitor's selected country (GCC) or governorate (Syria), or the market's first active region.
     */
    public function region(): ?Region
    {
        return $this->region ??= Region::query()
            ->with('currency')
            ->whereBelongsTo($this->market())
            ->active()
            ->orderBy('sort_order')
            ->orderBy('id')
            ->first();
    }

    /**
     * Display and payment currency (FR-CUR-04..06).
     */
    public function currency(): ?Currency
    {
        return $this->region()?->loadMissing('currency')->currency;
    }
}
