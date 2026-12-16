<?php

namespace Tests\Feature;

use App\Enums\MovementType;
use App\Enums\ProductStatus;
use App\Models\Category;
use App\Models\Market;
use App\Models\OptionValue;
use App\Models\Product;
use App\Models\StockLevel;
use App\Models\StockMovement;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Testing\TestResponse;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;
use Tests\TestCase;

/**
 * Importing products, variants and quantities from CSV (FR-CAT add-on).
 */
class ProductImportTest extends TestCase
{
    use RefreshDatabase;

    private Market $gcc;

    protected function setUp(): void
    {
        parent::setUp();

        $this->gcc = Market::factory()->create();
        Market::factory()->syria()->create();
        Category::factory()->create(['slug_en' => 'rings']);
        OptionValue::factory()->create(['code' => 'gold']);
        OptionValue::factory()->create(['code' => 'silver']);
        OptionValue::factory()->size()->create(['code' => '16']);
    }

    public function test_rows_create_draft_products_variants_and_stock(): void
    {
        $this->actingAsAdmin();

        $this->import(<<<'CSV'
            product_sku,name_ar,name_en,category,price_usd,compare_at_usd,metal,size,variant_sku,qty_gcc,qty_sy
            rg-1,خاتم,Ring,rings,249.99,300,gold,16,,4,1
            RG-1,,,,,,silver,16,RG-1-S16,,2
            CSV)
            ->assertOk()
            ->assertJsonPath('data.products_created', 1)
            ->assertJsonPath('data.variants_created', 2)
            ->assertJsonPath('data.stock_changes', 3);

        $product = Product::sole();
        $this->assertSame([24999, 30000, ProductStatus::Draft], [$product->price_cents, $product->compare_at_price_cents, $product->status]);
        $this->assertSame(['RG-1-GOLD-16', 'RG-1-S16'], $product->variants()->pluck('sku')->all());
        $this->assertSame(4, (int) StockLevel::where('market_id', $this->gcc->id)->sum('quantity'));
        $this->assertSame(3, StockMovement::where('type', MovementType::Adjustment)->where('reason', 'CSV import')->count());
    }

    public function test_reimporting_sets_quantities_to_the_file_values(): void
    {
        $this->actingAsAdmin();
        $csv = <<<'CSV'
            product_sku,name_ar,name_en,category,price_usd,metal,qty_gcc
            NK-1,عقد,Necklace,rings,100,gold,5
            CSV;

        $this->import($csv)->assertOk();
        $this->import(str_replace(',5', ',2', $csv))
            ->assertOk()
            ->assertJsonPath('data.products_updated', 1)
            ->assertJsonPath('data.variants_created', 0);

        $this->assertSame(2, (int) StockLevel::where('market_id', $this->gcc->id)->sum('quantity'));
    }

    public function test_any_invalid_row_aborts_the_whole_import(): void
    {
        $this->actingAsAdmin();

        $this->import(<<<'CSV'
            product_sku,name_ar,name_en,category,price_usd,metal,size,qty_gcc
            OK-1,خاتم,Ring,rings,10,gold,,1
            BAD-1,,Ring,bracelets,ten,platinum,,-3
            CSV)
            ->assertUnprocessable()
            ->assertJsonPath('code', 'import_invalid')
            ->assertJsonPath('errors.0.row', 3)
            ->assertJsonCount(5, 'errors.0.messages');

        $this->assertSame(0, Product::count());
    }

    public function test_quantities_need_the_inventory_permission(): void
    {
        $this->actingAsStaff(['catalog' => 'edit']);

        $this->import("product_sku,name_ar,name_en,category,price_usd,qty_gcc\nA-1,أ,A,rings,10,3")
            ->assertForbidden();

        $this->import("product_sku,name_ar,name_en,category,price_usd\nA-1,أ,A,rings,10")
            ->assertOk()
            ->assertJsonPath('data.products_created', 1);
    }

    public function test_an_excel_file_can_be_imported(): void
    {
        $this->actingAsAdmin();
        $path = tempnam(sys_get_temp_dir(), 'xlsx');
        $writer = new Writer;
        $writer->openToFile($path);
        $writer->addRow(Row::fromValues(['product_sku', 'name_ar', 'name_en', 'category', 'price_usd', 'metal', 'qty_gcc']));
        $writer->addRow(Row::fromValues(['XL-1', 'سوار', 'Bracelet', 'rings', 99.5, 'gold', 3]));
        $writer->close();

        $this->post(
            route('v1.admin.products.import'),
            ['file' => new UploadedFile($path, 'products.xlsx', test: true)],
            ['Accept' => 'application/json'],
        )
            ->assertOk()
            ->assertJsonPath('data.products_created', 1);

        $this->assertSame(9950, Product::sole()->price_cents);
        $this->assertSame(3, (int) StockLevel::where('market_id', $this->gcc->id)->sum('quantity'));
    }

    public function test_the_template_lists_a_quantity_column_per_market(): void
    {
        $this->actingAsAdmin();

        $csv = $this->get(route('v1.admin.products.import.template', ['format' => 'csv']))->assertOk();
        $this->assertSame("\u{FEFF}product_sku,name_ar,name_en,category,price_usd,compare_at_usd,metal,size,variant_sku,qty_gcc,qty_sy\n", file_get_contents($csv->getFile()->getPathname()));

        $xlsx = $this->get(route('v1.admin.products.import.template'))->assertOk();
        $this->assertStringContainsString('products-import-template.xlsx', $xlsx->headers->get('content-disposition'));
    }

    private function import(string $csv): TestResponse
    {
        return $this->post(
            route('v1.admin.products.import'),
            ['file' => UploadedFile::fake()->createWithContent('products.csv', $csv)],
            ['Accept' => 'application/json'],
        );
    }
}
