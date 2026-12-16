<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Admin\UpdateRegionRequest;
use App\Http\Resources\Admin\RegionResource;
use App\Models\Region;
use App\Services\AuditLogger;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;

/**
 * Shipping fees per GCC country and Syrian governorate (FR-SHP-01..03).
 */
class RegionController extends Controller
{
    public function index(Request $request): AnonymousResourceCollection
    {
        $regions = Region::query()
            ->with(['market', 'currency'])
            ->when($request->query('market'), fn ($query, string $market) => $query->whereRelation('market', 'code', strtoupper($market)))
            ->orderBy('market_id')
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();

        return RegionResource::collection($regions);
    }

    public function update(UpdateRegionRequest $request, Region $region, AuditLogger $auditLogger): RegionResource
    {
        $region->fill($request->validated());

        DB::transaction(function () use ($region, $request, $auditLogger): void {
            $auditLogger->recordChanges($request->user(), 'region.updated', $region);
            $region->save();
        });

        return new RegionResource($region->load(['market', 'currency']));
    }
}
