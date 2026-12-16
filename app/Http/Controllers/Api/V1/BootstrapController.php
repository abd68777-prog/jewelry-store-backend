<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\MarketResource;
use App\Models\Market;
use App\Services\MarketSuggester;
use App\Services\StoreSettings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Everything the storefront needs on first load: markets with their regions and currencies, the suggested
 * market (FR-MKT-01..03) and the public store settings. Works for guests; a Bearer token is optional.
 */
class BootstrapController extends Controller
{
    public function __invoke(Request $request, MarketSuggester $marketSuggester, StoreSettings $settings): JsonResponse
    {
        $user = $request->bearerToken() ? Auth::guard('clerk')->user() : null;
        $suggestion = $marketSuggester->suggest($request, $user);

        $markets = Market::query()
            ->with(['regions' => fn ($query) => $query->active()->orderBy('sort_order')->orderBy('id'), 'regions.currency'])
            ->orderByDesc('is_default')
            ->orderBy('id')
            ->get();

        $suggestedRegion = $suggestion['region'];

        return response()->json(['data' => [
            'locale' => app()->getLocale(),
            'suggested' => [
                'market' => $suggestion['market']->code,
                'region' => $suggestedRegion?->code,
                'currency' => $suggestedRegion?->loadMissing('currency')->currency->code,
                'source' => $suggestion['source'],
            ],
            'markets' => MarketResource::collection($markets),
            'settings' => $settings->publicValues(),
        ]]);
    }
}
