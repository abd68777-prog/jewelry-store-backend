<?php

namespace Tests\Feature;

use App\Models\OptionValue;
use App\Models\Product;
use App\Models\ProductImage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Product images: WebP in three sizes, limits, primary image, order and metal link (FR-CAT-10..14).
 */
class ProductImageAdminTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake(ProductImage::DISK);
    }

    public function test_uploads_are_converted_to_webp_in_three_sizes(): void
    {
        $this->actingAsStaff(['catalog' => 'edit']);
        $product = Product::factory()->create();

        $this->post(route('v1.admin.products.images.store', $product), [
            'images' => [UploadedFile::fake()->image('ring.jpg', 2400, 1600), UploadedFile::fake()->image('side.png', 300, 300)],
        ], ['Accept' => 'application/json'])
            ->assertCreated()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.is_primary', true)
            ->assertJsonPath('data.1.is_primary', false);

        $image = $product->images()->first();
        $disk = Storage::disk(ProductImage::DISK);

        foreach (['thumb' => [400, 267], 'gallery' => [1000, 667], 'zoom' => [2000, 1333]] as $size => [$width, $height]) {
            $path = $image->{"path_{$size}"};
            $this->assertStringEndsWith('.webp', $path);
            $this->assertSame([$width, $height], array_slice(getimagesizefromstring($disk->get($path)), 0, 2));
        }

        $small = $product->images()->where('is_primary', false)->sole();
        $this->assertSame([300, 300], array_slice(getimagesizefromstring($disk->get($small->path_zoom)), 0, 2), 'Never upscaled.');
    }

    public function test_a_product_has_at_most_ten_images(): void
    {
        $this->actingAsAdmin();
        $product = Product::factory()->create();
        ProductImage::factory()->count(9)->for($product)->create();

        $this->post(route('v1.admin.products.images.store', $product), [
            'images' => [UploadedFile::fake()->image('a.jpg'), UploadedFile::fake()->image('b.jpg')],
        ], ['Accept' => 'application/json'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('images');
    }

    public function test_only_jpg_png_and_webp_up_to_ten_megabytes_are_accepted(): void
    {
        $this->actingAsAdmin();
        $product = Product::factory()->create();

        $this->post(route('v1.admin.products.images.store', $product), [
            'images' => [UploadedFile::fake()->create('doc.pdf', 100, 'application/pdf')],
        ], ['Accept' => 'application/json'])->assertJsonValidationErrors('images.0');

        $this->post(route('v1.admin.products.images.store', $product), [
            'images' => [UploadedFile::fake()->image('huge.jpg')->size(10241)],
        ], ['Accept' => 'application/json'])->assertJsonValidationErrors('images.0');
    }

    public function test_setting_a_primary_image_clears_the_previous_one_and_links_a_metal(): void
    {
        $this->actingAsAdmin();
        $product = Product::factory()->create();
        $first = ProductImage::factory()->for($product)->create(['is_primary' => true]);
        $second = ProductImage::factory()->for($product)->create();
        $rose = OptionValue::factory()->create();

        $this->patchJson(route('v1.admin.products.images.update', [$product, $second]), [
            'is_primary' => true,
            'metal_id' => $rose->id,
            'alt_ar' => 'خاتم روز',
        ])
            ->assertOk()
            ->assertJsonPath('data.is_primary', true)
            ->assertJsonPath('data.metal_id', $rose->id);

        $this->assertFalse($first->refresh()->is_primary);
    }

    public function test_images_are_reordered_and_deleting_the_primary_promotes_the_next(): void
    {
        $this->actingAsAdmin();
        $product = Product::factory()->create();
        $first = ProductImage::factory()->for($product)->create(['is_primary' => true, 'sort_order' => 0]);
        $second = ProductImage::factory()->for($product)->create(['sort_order' => 1]);
        $third = ProductImage::factory()->for($product)->create(['sort_order' => 2]);
        Storage::disk(ProductImage::DISK)->put($first->path_thumb, 'x');

        $this->putJson(route('v1.admin.products.images.reorder', $product), ['image_ids' => [$third->id, $first->id, $second->id]])
            ->assertOk()
            ->assertJsonPath('data.0.id', $first->id)
            ->assertJsonPath('data.1.id', $third->id);

        $this->deleteJson(route('v1.admin.products.images.destroy', [$product, $first]))->assertNoContent();

        Storage::disk(ProductImage::DISK)->assertMissing($first->path_thumb);
        $this->assertTrue($third->refresh()->is_primary);
    }

    public function test_reordering_requires_every_image_of_the_product(): void
    {
        $this->actingAsAdmin();
        $product = Product::factory()->create();
        $image = ProductImage::factory()->for($product)->create();
        ProductImage::factory()->for($product)->create();
        $foreign = ProductImage::factory()->create();

        $this->putJson(route('v1.admin.products.images.reorder', $product), ['image_ids' => [$image->id, $foreign->id]])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('image_ids.1');
    }
}
