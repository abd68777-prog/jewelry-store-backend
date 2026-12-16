<?php

namespace App\Services\Catalog;

use App\Enums\OptionType;
use App\Exceptions\ApiException;
use App\Models\Category;
use App\Models\Market;
use App\Models\OptionValue;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\StockLevel;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Inventory\StockService;
use App\Services\Spreadsheet;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Imports products, variants and quantities from Excel (.xlsx) or CSV (FR-CAT add-on). One row per variant; rows of the same
 * product_sku belong to the same product. Products are created as drafts. A quantity column sets the stock of
 * that market to the given value through an adjustment movement. All-or-nothing: any invalid row aborts the
 * import and every error is reported with its row number.
 */
class ProductImporter
{
    public const MAX_ROWS = 5000;

    public const COLUMNS = ['product_sku', 'name_ar', 'name_en', 'category', 'price_usd', 'compare_at_usd', 'metal', 'size', 'variant_sku'];

    public const IMPORT_REASON = 'CSV import';

    public function __construct(
        private readonly SlugGenerator $slugGenerator,
        private readonly VariantGenerator $variantGenerator,
        private readonly StockService $stockService,
        private readonly AuditLogger $auditLogger,
        private readonly Spreadsheet $spreadsheet,
    ) {}

    /**
     * Header row for the downloadable template: the fixed columns plus qty_<market> per market.
     *
     * @return list<string>
     */
    public function templateHeader(): array
    {
        return [...self::COLUMNS, ...Market::query()->orderBy('id')->get()->map(fn (Market $market) => 'qty_'.Str::lower($market->code->value))];
    }

    /**
     * @return array{products_created: int, products_updated: int, variants_created: int, stock_changes: int}
     */
    public function import(string $path, string $extension, User $actor, bool $canAdjustStock): array
    {
        $rows = $this->read($path, $extension);
        $markets = Market::query()->get()->keyBy(fn (Market $market) => 'qty_'.Str::lower($market->code->value));
        $quantityColumns = $markets->keys()->filter(fn (string $column) => $rows->contains(fn (array $row) => ($row[$column] ?? '') !== ''));

        if ($quantityColumns->isNotEmpty() && ! $canAdjustStock) {
            throw new ApiException('forbidden', __('Importing quantities requires the inventory adjustment permission.'), 403);
        }

        $errors = $this->validate($rows, $quantityColumns);

        if ($errors !== []) {
            throw new ApiException('import_invalid', __('The file has errors. Nothing was imported.'), 422, ['errors' => $errors]);
        }

        return DB::transaction(function () use ($rows, $markets, $quantityColumns, $actor): array {
            $summary = ['products_created' => 0, 'products_updated' => 0, 'variants_created' => 0, 'stock_changes' => 0];
            $options = OptionValue::query()->get()->groupBy(fn (OptionValue $value) => $value->type->value)->map->keyBy('code');
            $categories = $this->categoryLookup();
            $seenProducts = [];

            foreach ($rows as $row) {
                $sku = $row['product_sku'];
                $product = Product::query()->where('sku', $sku)->first();

                if ($product === null) {
                    $product = $this->createProduct($row, $categories);
                    $summary['products_created']++;
                } elseif (! isset($seenProducts[$sku])) {
                    $this->updateProduct($product, $row, $categories);
                    $summary['products_updated']++;
                }

                $seenProducts[$sku] = true;

                $metal = $row['metal'] !== '' ? $options[OptionType::Metal->value][Str::lower($row['metal'])] : null;
                $size = $row['size'] !== '' ? $options[OptionType::Size->value][Str::lower($row['size'])] : null;
                $variant = $product->variants()->withTrashed()->where('metal_id', $metal?->id)->where('size_id', $size?->id)->first();

                if ($variant === null) {
                    $variant = $product->variants()->create([
                        'metal_id' => $metal?->id,
                        'size_id' => $size?->id,
                        'sku' => $row['variant_sku'] !== '' ? $row['variant_sku'] : $this->variantGenerator->uniqueSku($product->sku, $metal, $size),
                    ]);
                    $summary['variants_created']++;
                } elseif ($variant->trashed()) {
                    $variant->restore();
                }

                $this->variantGenerator->ensureStockLevels($variant);

                foreach ($quantityColumns as $column) {
                    if ($row[$column] === '') {
                        continue;
                    }

                    $market = $markets[$column];
                    $current = StockLevel::where('product_variant_id', $variant->id)->where('market_id', $market->id)->value('quantity');
                    $delta = (int) $row[$column] - (int) $current;

                    if ($delta !== 0) {
                        $this->stockService->adjust($variant, $market, $delta, self::IMPORT_REASON, $actor);
                        $summary['stock_changes']++;
                    }
                }
            }

            $this->auditLogger->record($actor, 'product.imported', null, ['new' => $summary]);

            return $summary;
        });
    }

    /**
     * @return Collection<int, array<string, string>> keyed by the file's row number
     */
    private function read(string $path, string $extension): Collection
    {
        $header = null;
        $rows = collect();

        foreach ($this->spreadsheet->rows($path, $extension) as $line => $values) {
            if (array_filter($values, fn (string $value) => $value !== '') === []) {
                continue;
            }

            if ($header === null) {
                $values[0] = preg_replace('/^\x{FEFF}/u', '', $values[0]) ?? $values[0];
                $header = array_map(fn (string $column) => Str::lower($column), $values);

                if (! in_array('product_sku', $header, true)) {
                    throw new ApiException('import_invalid', __('The file must have a header row with at least the product_sku column.'), 422);
                }

                continue;
            }

            if ($rows->count() >= self::MAX_ROWS) {
                throw new ApiException('import_invalid', __('A file can have at most :max rows.', ['max' => self::MAX_ROWS]), 422);
            }

            $values = array_pad($values, count($header), '');
            $row = array_combine($header, array_slice($values, 0, count($header)));
            $row['product_sku'] = Str::upper($row['product_sku']);
            $row['variant_sku'] = Str::upper($row['variant_sku'] ?? '');

            $rows->put($line, $row + array_fill_keys(self::COLUMNS, ''));
        }

        if ($rows->isEmpty()) {
            throw new ApiException('import_invalid', __('The file has no product rows.'), 422);
        }

        return $rows;
    }

    /**
     * @param  Collection<int, array<string, string>>  $rows
     * @param  Collection<int, string>  $quantityColumns
     * @return list<array{row: int, messages: list<string>}>
     */
    private function validate(Collection $rows, Collection $quantityColumns): array
    {
        $existingSkus = Product::withTrashed()->whereIn('sku', $rows->pluck('product_sku')->unique())->pluck('deleted_at', 'sku');
        $options = OptionValue::query()->get()->groupBy(fn (OptionValue $value) => $value->type->value)->map(fn ($values) => $values->pluck('code')->all());
        $categories = $this->categoryLookup();
        $variantSkus = $rows->pluck('variant_sku')->filter()->countBy();
        $variantSkuOwners = ProductVariant::withTrashed()
            ->join('products', 'products.id', '=', 'product_variants.product_id')
            ->whereIn('product_variants.sku', $variantSkus->keys())
            ->pluck('products.sku', 'product_variants.sku');
        $combinations = [];
        $errors = [];

        foreach ($rows as $line => $row) {
            $messages = [];
            $sku = $row['product_sku'];
            $isNew = ! $existingSkus->has($sku);

            if (! preg_match('/^[A-Z0-9][A-Z0-9_-]{0,39}$/', $sku)) {
                $messages[] = __('Invalid product SKU.');
            } elseif ($existingSkus->has($sku) && $existingSkus[$sku] !== null) {
                $messages[] = __('Product :sku was deleted; restore it or use another SKU.', ['sku' => $sku]);
            }

            if ($isNew && ! isset($combinations[$sku])) {
                foreach (['name_ar', 'name_en', 'category', 'price_usd'] as $required) {
                    if ($row[$required] === '') {
                        $messages[] = __('The :column column is required for a new product.', ['column' => $required]);
                    }
                }
            }

            if ($row['category'] !== '' && ! $categories->has(Str::lower($row['category']))) {
                $messages[] = __('Unknown category :category.', ['category' => $row['category']]);
            }

            foreach (['price_usd', 'compare_at_usd'] as $priceColumn) {
                if ($row[$priceColumn] !== '' && ! preg_match('/^\d{1,7}(\.\d{1,2})?$/', $row[$priceColumn])) {
                    $messages[] = __('The :column column must be an amount in dollars, like 250 or 249.99.', ['column' => $priceColumn]);
                }
            }

            foreach ([OptionType::Metal, OptionType::Size] as $type) {
                $code = Str::lower($row[$type->value]);
                if ($code !== '' && ! in_array($code, $options[$type->value] ?? [], true)) {
                    $messages[] = __('Unknown :type value :code.', ['type' => $type->value, 'code' => $row[$type->value]]);
                }
            }

            $combination = Str::lower($row['metal']).':'.Str::lower($row['size']);
            if (isset($combinations[$sku][$combination])) {
                $messages[] = __('Duplicate metal and size for product :sku.', ['sku' => $sku]);
            }
            $combinations[$sku][$combination] = true;

            if ($row['variant_sku'] !== '') {
                if (! preg_match('/^[A-Z0-9][A-Z0-9_-]{0,63}$/', $row['variant_sku'])) {
                    $messages[] = __('Invalid variant SKU.');
                } elseif ($variantSkus[$row['variant_sku']] > 1 || ($variantSkuOwners->has($row['variant_sku']) && $variantSkuOwners[$row['variant_sku']] !== $sku)) {
                    $messages[] = __('Variant SKU :sku is already used.', ['sku' => $row['variant_sku']]);
                }
            }

            foreach ($quantityColumns as $column) {
                if ($row[$column] !== '' && ! preg_match('/^\d{1,6}$/', $row[$column])) {
                    $messages[] = __('The :column column must be a whole number of pieces.', ['column' => $column]);
                }
            }

            if ($messages !== []) {
                $errors[] = ['row' => $line, 'messages' => $messages];
            }
        }

        return $errors;
    }

    /**
     * @param  array<string, string>  $row
     * @param  Collection<string, Category>  $categories
     */
    private function createProduct(array $row, Collection $categories): Product
    {
        $product = new Product([
            'category_id' => $categories[Str::lower($row['category'])]->id,
            'sku' => $row['product_sku'],
            'name_ar' => $row['name_ar'],
            'name_en' => $row['name_en'],
            'price_cents' => $this->toCents($row['price_usd']),
            'compare_at_price_cents' => $row['compare_at_usd'] !== '' ? $this->toCents($row['compare_at_usd']) : null,
        ]);

        foreach (['ar', 'en'] as $locale) {
            $product->{"slug_{$locale}"} = $this->slugGenerator->unique(Product::class, "slug_{$locale}", $product->{"name_{$locale}"});
        }

        $product->save();

        return $product;
    }

    /**
     * @param  array<string, string>  $row
     * @param  Collection<string, Category>  $categories
     */
    private function updateProduct(Product $product, array $row, Collection $categories): void
    {
        $product->fill(array_filter([
            'name_ar' => $row['name_ar'],
            'name_en' => $row['name_en'],
            'category_id' => $row['category'] !== '' ? $categories[Str::lower($row['category'])]->id : null,
            'price_cents' => $row['price_usd'] !== '' ? $this->toCents($row['price_usd']) : null,
            'compare_at_price_cents' => $row['compare_at_usd'] !== '' ? $this->toCents($row['compare_at_usd']) : null,
        ], fn ($value) => $value !== '' && $value !== null))->save();
    }

    /**
     * Categories by lower-cased English slug, Arabic slug or id.
     *
     * @return Collection<string, Category>
     */
    private function categoryLookup(): Collection
    {
        $categories = Category::query()->get();

        return $categories->keyBy(fn (Category $category) => Str::lower($category->slug_en))
            ->union($categories->keyBy('slug_ar'))
            ->union($categories->keyBy(fn (Category $category) => (string) $category->id));
    }

    private function toCents(string $dollars): int
    {
        return (int) bcmul($dollars, '100', 0);
    }
}
