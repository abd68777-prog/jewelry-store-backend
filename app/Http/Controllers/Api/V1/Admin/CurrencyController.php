<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Admin\UpdateCurrencyRequest;
use App\Http\Resources\Admin\CurrencyResource;
use App\Models\Currency;
use App\Services\AuditLogger;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;

/**
 * Currencies and exchange rates (FR-CUR-01..02). New rates apply to new orders only; placed orders keep
 * the rate frozen on them.
 */
class CurrencyController extends Controller
{
    public function index(): AnonymousResourceCollection
    {
        return CurrencyResource::collection(Currency::query()->with('rateUpdatedBy')->orderBy('code')->get());
    }

    public function update(UpdateCurrencyRequest $request, Currency $currency, AuditLogger $auditLogger): CurrencyResource
    {
        $currency->fill($request->validated());

        if ($currency->isDirty('rate_per_usd')) {
            $currency->forceFill(['rate_updated_at' => now(), 'rate_updated_by' => $request->user()->id]);
        }

        DB::transaction(function () use ($currency, $request, $auditLogger): void {
            $auditLogger->recordChanges($request->user(), 'currency.updated', $currency);
            $currency->save();
        });

        return new CurrencyResource($currency->load('rateUpdatedBy'));
    }
}
