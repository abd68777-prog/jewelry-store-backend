<?php

namespace App\Http\Middleware;

use App\Exceptions\ApiException;
use App\Models\Market;
use App\Models\Region;
use App\Services\MarketContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Resolves the request's market from the X-Market header (GCC or SY) and the visitor's country/governorate
 * from X-Region (e.g. AE, SA, SY-DI), which sets the display currency. Without the headers the defaults are
 * used; an unknown code, or a region outside the market, is rejected so a client bug cannot silently show
 * the wrong catalog or currency.
 */
class ResolveMarket
{
    public function __construct(private readonly MarketContext $marketContext) {}

    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $this->marketContext->reset();

        $code = $request->header('X-Market');

        if ($code !== null && $code !== '') {
            $market = Market::query()->where('code', strtoupper($code))->first()
                ?? throw new ApiException('invalid_market', __('Unknown market.'), 400);

            $this->marketContext->set($market);
        }

        $regionCode = $request->header('X-Region');

        if ($regionCode !== null && $regionCode !== '') {
            $region = Region::query()
                ->with('currency')
                ->whereBelongsTo($this->marketContext->market())
                ->active()
                ->where('code', strtoupper($regionCode))
                ->first()
                ?? throw new ApiException('invalid_region', __('This country or governorate is not served in the selected market.'), 400);

            $this->marketContext->setRegion($region);
        }

        return $next($request);
    }
}
