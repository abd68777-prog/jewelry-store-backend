<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Admin\UpdateMarketRequest;
use App\Http\Resources\Admin\MarketResource;
use App\Models\Market;
use App\Services\AuditLogger;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;

class MarketController extends Controller
{
    public function index(): AnonymousResourceCollection
    {
        return MarketResource::collection(Market::query()->orderBy('id')->get());
    }

    public function update(UpdateMarketRequest $request, Market $market, AuditLogger $auditLogger): MarketResource
    {
        DB::transaction(function () use ($request, $market, $auditLogger): void {
            if ($request->boolean('is_default')) {
                Market::query()->whereKeyNot($market->id)->update(['is_default' => false]);
            }

            $market->fill($request->validated());
            $auditLogger->recordChanges($request->user(), 'market.updated', $market);
            $market->save();
        });

        return new MarketResource($market);
    }
}
