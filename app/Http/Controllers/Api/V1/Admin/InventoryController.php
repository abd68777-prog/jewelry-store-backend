<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Enums\MarketCode;
use App\Enums\MovementType;
use App\Enums\ProductStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Admin\AdjustStockRequest;
use App\Http\Requests\Api\V1\Admin\TransferStockRequest;
use App\Http\Resources\Admin\StockLevelResource;
use App\Http\Resources\Admin\StockMovementResource;
use App\Models\Market;
use App\Models\ProductVariant;
use App\Models\StockLevel;
use App\Models\StockMovement;
use App\Services\Inventory\StockService;
use App\Services\Spreadsheet;
use App\Services\StoreSettings;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Dashboard inventory: manual changes, transfers, the movement log, the low-stock page and the stock report
 * (FR-INV-02..11).
 */
class InventoryController extends Controller
{
    public const PER_PAGE = 50;

    public function __construct(private readonly StockService $stockService) {}

    public function adjust(AdjustStockRequest $request): JsonResponse
    {
        $variant = ProductVariant::findOrFail($request->validated('variant_id'));
        $market = Market::where('code', $request->validated('market'))->firstOrFail();
        $quantity = (int) $request->validated('quantity');
        $reason = $request->validated('reason');

        $movement = $request->validated('type') === MovementType::Inbound->value
            ? $this->stockService->receive($variant, $market, $quantity, $reason, $request->user())
            : $this->stockService->adjust($variant, $market, $quantity, $reason, $request->user());

        return (new StockMovementResource($movement->load(['variant.product', 'variant.metal', 'variant.size', 'market', 'user'])))
            ->response()
            ->setStatusCode(Response::HTTP_CREATED);
    }

    public function transfer(TransferStockRequest $request): JsonResponse
    {
        $movements = $this->stockService->transfer(
            ProductVariant::findOrFail($request->validated('variant_id')),
            Market::where('code', $request->validated('from'))->firstOrFail(),
            Market::where('code', $request->validated('to'))->firstOrFail(),
            (int) $request->validated('quantity'),
            $request->validated('reason'),
            $request->user(),
        );

        $movements = collect($movements)->each->load(['variant.product', 'variant.metal', 'variant.size', 'market', 'user']);

        return StockMovementResource::collection($movements)->response()->setStatusCode(Response::HTTP_CREATED);
    }

    /**
     * The movement log, filtered by period, market, type and product (FR-INV-08).
     */
    public function movements(Request $request): AnonymousResourceCollection
    {
        $filters = $request->validate([
            'from' => ['sometimes', 'date'],
            'to' => ['sometimes', 'date', 'after_or_equal:from'],
            'market' => ['sometimes', Rule::enum(MarketCode::class)],
            'type' => ['sometimes', Rule::enum(MovementType::class)],
            'product_id' => ['sometimes', 'integer'],
            'variant_id' => ['sometimes', 'integer'],
            'order_id' => ['sometimes', 'integer'],
        ]);

        $movements = StockMovement::query()
            ->with(['variant.product' => fn ($query) => $query->withTrashed(), 'variant.metal', 'variant.size', 'market', 'user'])
            ->when($filters['from'] ?? null, fn (Builder $query, string $from) => $query->where('created_at', '>=', now()->parse($from)->startOfDay()))
            ->when($filters['to'] ?? null, fn (Builder $query, string $to) => $query->where('created_at', '<=', now()->parse($to)->endOfDay()))
            ->when($filters['market'] ?? null, fn (Builder $query, string $market) => $query->whereRelation('market', 'code', $market))
            ->when($filters['type'] ?? null, fn (Builder $query, string $type) => $query->where('type', $type))
            ->when($filters['product_id'] ?? null, fn (Builder $query, int $productId) => $query->whereRelation('variant', 'product_id', $productId))
            ->when($filters['variant_id'] ?? null, fn (Builder $query, int $variantId) => $query->where('product_variant_id', $variantId))
            ->when($filters['order_id'] ?? null, fn (Builder $query, int $orderId) => $query->where('order_id', $orderId))
            ->latest('id')
            ->paginate(self::PER_PAGE)
            ->withQueryString();

        return StockMovementResource::collection($movements);
    }

    /**
     * Variants at or below their threshold, out-of-stock first, per market (FR-INV-10).
     */
    public function lowStock(Request $request, StoreSettings $settings): AnonymousResourceCollection
    {
        $filters = $request->validate(['market' => ['sometimes', Rule::enum(MarketCode::class)]]);
        $defaultThreshold = (int) $settings->get('inventory.low_stock_threshold');

        $levels = $this->activeStockQuery($filters['market'] ?? null)
            ->select('stock_levels.*')
            ->selectRaw('COALESCE(products.low_stock_threshold, ?) as threshold', [$defaultThreshold])
            ->whereRaw('stock_levels.quantity <= stock_levels.reserved + COALESCE(products.low_stock_threshold, ?)', [$defaultThreshold])
            ->orderByRaw('stock_levels.quantity - CAST(stock_levels.reserved AS SIGNED)')
            ->orderBy('stock_levels.id')
            ->paginate(self::PER_PAGE)
            ->withQueryString();

        $levels->getCollection()->each(fn (StockLevel $level) => $level->threshold = (int) $level->threshold);

        return StockLevelResource::collection($levels);
    }

    /**
     * Current stock report as Excel (default) or CSV: product, SKU, metal, size, and quantity/reserved/available
     * per market (FR-INV-11).
     */
    public function export(Request $request, Spreadsheet $spreadsheet): BinaryFileResponse
    {
        $request->validate(['format' => ['sometimes', Rule::in(Spreadsheet::FORMATS)]]);

        $markets = Market::query()->orderBy('id')->get();
        $nameColumn = app()->getLocale() === 'en' ? 'name_en' : 'name_ar';

        $header = [__('Product'), 'SKU', __('Metal'), __('Size')];
        foreach ($markets as $market) {
            foreach ([__('Quantity'), __('Reserved'), __('Available')] as $column) {
                $header[] = "{$market->code->value} {$column}";
            }
        }

        $rows = (function () use ($markets, $nameColumn) {
            $variants = ProductVariant::query()
                ->whereHas('product')
                ->with(['product', 'metal', 'size', 'stockLevels'])
                ->orderBy('product_id')
                ->orderBy('sort_order')
                ->orderBy('id')
                ->lazy(500);

            foreach ($variants as $variant) {
                $row = [$variant->product->{$nameColumn}, $variant->sku, $variant->metal?->{$nameColumn}, $variant->size?->{$nameColumn}];
                $levels = $variant->stockLevels->keyBy('market_id');

                foreach ($markets as $market) {
                    $level = $levels->get($market->id);
                    array_push($row, $level->quantity ?? 0, $level->reserved ?? 0, $level?->available() ?? 0);
                }

                yield $row;
            }
        })();

        return $spreadsheet->download('inventory-'.now()->format('Y-m-d'), $header, $rows, (string) $request->query('format', 'xlsx'));
    }

    /**
     * @return Builder<StockLevel>
     */
    private function activeStockQuery(?string $marketCode): Builder
    {
        return StockLevel::query()
            ->join('product_variants', 'product_variants.id', '=', 'stock_levels.product_variant_id')
            ->join('products', 'products.id', '=', 'product_variants.product_id')
            ->whereNull('product_variants.deleted_at')
            ->whereNull('products.deleted_at')
            ->where('products.status', '!=', ProductStatus::Archived->value)
            ->where('product_variants.is_active', true)
            ->when($marketCode, fn (Builder $query, string $code) => $query->whereRelation('market', 'code', $code))
            ->with(['variant.product', 'variant.metal', 'variant.size', 'market']);
    }
}
