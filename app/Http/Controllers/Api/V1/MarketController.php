<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\MarketResource;
use App\Models\Market;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class MarketController extends Controller
{
    /**
     * List the markets with their active delivery regions, for the storefront market switcher (FR-MKT-01..03).
     */
    public function index(): AnonymousResourceCollection
    {
        $markets = Market::query()
            ->with(['regions' => fn ($query) => $query->active()->orderBy('sort_order')->orderBy('id'), 'regions.currency'])
            ->orderByDesc('is_default')
            ->orderBy('id')
            ->get();

        return MarketResource::collection($markets);
    }
}
