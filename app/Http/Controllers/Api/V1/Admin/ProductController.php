<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Enums\MarketCode;
use App\Enums\ProductStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Admin\BulkProductActionRequest;
use App\Http\Requests\Api\V1\Admin\ImportProductsRequest;
use App\Http\Requests\Api\V1\Admin\SaveProductRequest;
use App\Http\Resources\Admin\ProductResource;
use App\Models\Product;
use App\Services\ArabicNormalizer;
use App\Services\AuditLogger;
use App\Services\Catalog\ProductImporter;
use App\Services\Catalog\ProductManager;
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
 * Dashboard product management (FR-CAT-03..19).
 */
class ProductController extends Controller
{
    public const PER_PAGE = 25;

    public const STOCK_FILTERS = ['in_stock', 'low_stock', 'out_of_stock'];

    public const SORTS = ['newest', 'oldest', 'price_asc', 'price_desc', 'name', 'sku'];

    public function __construct(private readonly ProductManager $productManager) {}

    /**
     * Search by name or SKU; filter by category, status, market visibility and stock state; sort (FR-CAT-15).
     */
    public function index(Request $request, StoreSettings $settings): AnonymousResourceCollection
    {
        $filters = $request->validate([
            'q' => ['sometimes', 'nullable', 'string', 'max:100'],
            'category_id' => ['sometimes', 'integer'],
            'status' => ['sometimes', Rule::enum(ProductStatus::class)],
            'market' => ['sometimes', Rule::enum(MarketCode::class)],
            'visibility' => ['sometimes', Rule::in(['visible', 'hidden'])],
            'stock' => ['sometimes', Rule::in(self::STOCK_FILTERS)],
            'sort' => ['sometimes', Rule::in(self::SORTS)],
        ]);

        $marketCode = $filters['market'] ?? null;
        $defaultThreshold = (int) $settings->get('inventory.low_stock_threshold');

        $products = Product::query()
            ->with(['category', 'markets', 'primaryImage'])
            ->withCount('variants')
            ->withSum('stockLevels', 'quantity')
            ->withSum('stockLevels', 'reserved')
            ->when($filters['q'] ?? null, function (Builder $query, string $term): void {
                $query->where('search_text', 'like', '%'.ArabicNormalizer::normalize($term).'%');
            })
            ->when($filters['category_id'] ?? null, fn (Builder $query, int $categoryId) => $query->where(
                fn (Builder $query) => $query->where('category_id', $categoryId)->orWhereRelation('category', 'parent_id', $categoryId),
            ))
            ->when($filters['status'] ?? null, fn (Builder $query, string $status) => $query->where('status', $status))
            ->when($filters['visibility'] ?? null, function (Builder $query, string $visibility) use ($marketCode): void {
                $inMarket = fn (Builder $markets) => $marketCode ? $markets->where('code', $marketCode) : $markets;
                $visibility === 'visible' ? $query->whereHas('markets', $inMarket) : $query->whereDoesntHave('markets', $inMarket);
            })
            ->when($filters['stock'] ?? null, fn (Builder $query, string $stock) => $this->filterByStock($query, $stock, $marketCode, $defaultThreshold))
            ->tap(fn (Builder $query) => $this->sort($query, $filters['sort'] ?? 'newest'))
            ->paginate(self::PER_PAGE)
            ->withQueryString();

        return ProductResource::collection($products);
    }

    public function show(Product $product): ProductResource
    {
        return new ProductResource($this->loadDetails($product));
    }

    public function store(SaveProductRequest $request): JsonResponse
    {
        $product = $this->productManager->create($request->validated(), $request->user());

        return (new ProductResource($this->loadDetails($product)))->response()->setStatusCode(Response::HTTP_CREATED);
    }

    public function update(SaveProductRequest $request, Product $product): ProductResource
    {
        $product = $this->productManager->update($product, $request->validated(), $request->user());

        return new ProductResource($this->loadDetails($product));
    }

    /**
     * Soft delete: existing orders keep referring to the product and its variants.
     */
    public function destroy(Request $request, Product $product, AuditLogger $auditLogger): Response
    {
        $auditLogger->record($request->user(), 'product.deleted', $product, ['old' => ['sku' => $product->sku]]);
        $product->delete();

        return response()->noContent();
    }

    public function duplicate(Request $request, Product $product): JsonResponse
    {
        $copy = $this->productManager->duplicate($product, $request->user());

        return (new ProductResource($this->loadDetails($copy)))->response()->setStatusCode(Response::HTTP_CREATED);
    }

    public function bulk(BulkProductActionRequest $request): JsonResponse
    {
        $updated = $this->productManager->bulk(
            $request->validated('product_ids'),
            $request->validated('action'),
            MarketCode::tryFrom((string) $request->validated('market')),
            $request->user(),
        );

        return response()->json(['data' => ['updated' => $updated]]);
    }

    /**
     * Import products, variants and quantities from Excel or CSV (add-on). Quantities need inventory.adjust too.
     */
    public function import(ImportProductsRequest $request, ProductImporter $importer): JsonResponse
    {
        $file = $request->file('file');
        $summary = $importer->import($file->getRealPath(), $file->getClientOriginalExtension(), $request->user(), $request->user()->can('inventory.adjust'));

        return response()->json(['data' => $summary]);
    }

    /**
     * An empty sheet with the import columns, including one quantity column per market (?format=xlsx|csv).
     */
    public function importTemplate(Request $request, ProductImporter $importer, Spreadsheet $spreadsheet): BinaryFileResponse
    {
        return $spreadsheet->download('products-import-template', $importer->templateHeader(), [], (string) $request->query('format', 'xlsx'));
    }

    private function loadDetails(Product $product): Product
    {
        return $product->load([
            'category',
            'markets',
            'collections',
            'specs',
            'images',
            'primaryImage',
            'variants.metal',
            'variants.size',
            'variants.stockLevels.market',
        ]);
    }

    /**
     * Available = quantity - reserved, compared without subtraction so unsigned columns never underflow.
     */
    private function filterByStock(Builder $query, string $stock, ?string $marketCode, int $defaultThreshold): void
    {
        $inMarket = fn (Builder $levels) => $levels->when($marketCode, fn (Builder $levels) => $levels->whereRelation('market', 'code', $marketCode));

        match ($stock) {
            'in_stock' => $query->whereHas('stockLevels', fn (Builder $levels) => $inMarket($levels)->whereColumn('quantity', '>', 'reserved')),
            'out_of_stock' => $query->whereDoesntHave('stockLevels', fn (Builder $levels) => $inMarket($levels)->whereColumn('quantity', '>', 'reserved')),
            'low_stock' => $query->whereHas('stockLevels', fn (Builder $levels) => $inMarket($levels)
                ->whereColumn('quantity', '>', 'reserved')
                ->whereRaw('quantity <= reserved + COALESCE(products.low_stock_threshold, ?)', [$defaultThreshold])),
        };
    }

    private function sort(Builder $query, string $sort): void
    {
        match ($sort) {
            'oldest' => $query->oldest('id'),
            'price_asc' => $query->orderBy('price_cents')->orderBy('id'),
            'price_desc' => $query->orderByDesc('price_cents')->orderByDesc('id'),
            'name' => $query->orderBy(app()->getLocale() === 'en' ? 'name_en' : 'name_ar')->orderBy('id'),
            'sku' => $query->orderBy('sku'),
            default => $query->latest('id'),
        };
    }
}
