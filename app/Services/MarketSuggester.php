<?php

namespace App\Services;

use App\Models\Market;
use App\Models\Region;
use App\Models\User;
use Illuminate\Http\Request;

/**
 * Picks the market to suggest on a visit (FR-MKT-01..03), in this order: the market the client already
 * chose (X-Market), the market saved on the signed-in account, the visitor's country from the CDN's
 * GeoIP header, and finally the default market.
 */
class MarketSuggester
{
    /**
     * @return array{market: Market, region: ?Region, source: string}
     */
    public function suggest(Request $request, ?User $user = null): array
    {
        $chosenCode = $request->header('X-Market');

        if ($chosenCode && $market = Market::query()->where('code', strtoupper($chosenCode))->first()) {
            return ['market' => $market, 'region' => null, 'source' => 'client'];
        }

        if ($user?->last_market_id && $market = Market::find($user->last_market_id)) {
            return ['market' => $market, 'region' => null, 'source' => 'account'];
        }

        $country = strtoupper((string) $request->header(config('services.geoip.country_header')));

        if (preg_match('/^[A-Z]{2}$/', $country) === 1) {
            $region = Region::query()->active()->where('code', $country)->with('market')->first();

            if ($region !== null) {
                return ['market' => $region->market, 'region' => $region, 'source' => 'ip'];
            }

            if ($market = Market::query()->where('code', $country)->first()) {
                return ['market' => $market, 'region' => null, 'source' => 'ip'];
            }
        }

        return [
            'market' => Market::query()->orderByDesc('is_default')->orderBy('id')->firstOrFail(),
            'region' => null,
            'source' => 'default',
        ];
    }
}
