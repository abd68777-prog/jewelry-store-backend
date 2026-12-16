<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Admin\SaveCouponRequest;
use App\Http\Resources\Admin\CouponResource;
use App\Models\Coupon;
use App\Models\Market;
use App\Services\AuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

/**
 * Discount codes in the dashboard, with usage and total discount granted (FR-DSC-01..05).
 */
class CouponController extends Controller
{
    public function __construct(private readonly AuditLogger $auditLogger) {}

    public function index(Request $request): AnonymousResourceCollection
    {
        $coupons = Coupon::query()
            ->with('market')
            ->withSum(['redemptions' => fn ($query) => $query->counted()], 'discount_cents')
            ->when($request->query('q'), fn ($query, string $term) => $query->where('code', 'like', '%'.Coupon::normalizeCode($term).'%'))
            ->when($request->has('active'), fn ($query) => $query->where('is_active', $request->boolean('active')))
            ->latest('id')
            ->paginate(50)
            ->withQueryString();

        return CouponResource::collection($coupons);
    }

    public function show(Coupon $coupon): CouponResource
    {
        return new CouponResource($coupon->load([
            'market',
            'categories',
            'redemptions' => fn ($query) => $query->counted()->latest('id'),
        ])->loadSum(['redemptions' => fn ($query) => $query->counted()], 'discount_cents'));
    }

    public function store(SaveCouponRequest $request): JsonResponse
    {
        $coupon = DB::transaction(function () use ($request): Coupon {
            $coupon = Coupon::create($this->attributes($request));
            $coupon->categories()->sync($request->validated('category_ids', []));
            $this->auditLogger->record($request->user(), 'coupon.created', $coupon, ['new' => $coupon->only(['code', 'type', 'value'])]);

            return $coupon;
        });

        return (new CouponResource($coupon->load(['market', 'categories'])))->response()->setStatusCode(Response::HTTP_CREATED);
    }

    public function update(SaveCouponRequest $request, Coupon $coupon): CouponResource
    {
        DB::transaction(function () use ($request, $coupon): void {
            $coupon->fill($this->attributes($request));
            $this->auditLogger->recordChanges($request->user(), 'coupon.updated', $coupon);
            $coupon->save();

            if ($request->has('category_ids')) {
                $coupon->categories()->sync($request->validated('category_ids'));
            }
        });

        return new CouponResource($coupon->load(['market', 'categories']));
    }

    /**
     * A code that was used by an order is kept for history; deactivate it instead.
     */
    public function destroy(Request $request, Coupon $coupon): Response
    {
        if ($coupon->redemptions()->exists()) {
            throw new ApiException('coupon_in_use', __('This discount code was used by orders. Deactivate it instead.'), 409);
        }

        $this->auditLogger->record($request->user(), 'coupon.deleted', $coupon, ['old' => $coupon->only(['code'])]);
        $coupon->delete();

        return response()->noContent();
    }

    /**
     * @return array<string, mixed>
     */
    private function attributes(SaveCouponRequest $request): array
    {
        $attributes = Arr::except($request->validated(), ['market', 'category_ids']);

        if ($request->has('market')) {
            $attributes['market_id'] = $request->validated('market') === null
                ? null
                : Market::where('code', $request->validated('market'))->value('id');
        }

        return $attributes;
    }
}
