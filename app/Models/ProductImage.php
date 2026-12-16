<?php

namespace App\Models;

use Database\Factories\ProductImageFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;

/**
 * A product image stored as WebP in three sizes (FR-CAT-08..10).
 */
#[Fillable(['metal_id', 'path_thumb', 'path_gallery', 'path_zoom', 'alt_ar', 'alt_en', 'sort_order', 'is_primary'])]
class ProductImage extends Model
{
    /** @use HasFactory<ProductImageFactory> */
    use HasFactory;

    public const DISK = 'public';

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_primary' => 'boolean',
            'sort_order' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<Product, $this>
     */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    /**
     * @return array{thumb: string, gallery: string, zoom: string}
     */
    public function urls(): array
    {
        $disk = Storage::disk(self::DISK);

        return [
            'thumb' => $disk->url($this->path_thumb),
            'gallery' => $disk->url($this->path_gallery),
            'zoom' => $disk->url($this->path_zoom),
        ];
    }
}
