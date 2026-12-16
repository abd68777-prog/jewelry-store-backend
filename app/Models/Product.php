<?php

namespace App\Models;

use App\Enums\ProductStatus;
use App\Services\ArabicNormalizer;
use Database\Factories\ProductFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * A catalog product (FR-CAT-03). Prices are USD cents and converted per visitor currency (BR-19, BR-20).
 */
#[Fillable([
    'category_id',
    'sku',
    'name_ar',
    'name_en',
    'slug_ar',
    'slug_en',
    'description_ar',
    'description_en',
    'price_cents',
    'compare_at_price_cents',
    'wholesale_price_cents',
    'wholesale_min_quantity',
    'is_featured',
    'low_stock_threshold',
    'seo_title_ar',
    'seo_title_en',
    'seo_description_ar',
    'seo_description_en',
])]
class Product extends Model
{
    /** @use HasFactory<ProductFactory> */
    use HasFactory, SoftDeletes;

    public const NEW_BADGE_DAYS = 30;

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'status' => 'draft',
        'is_featured' => false,
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => ProductStatus::class,
            'price_cents' => 'integer',
            'compare_at_price_cents' => 'integer',
            'wholesale_price_cents' => 'integer',
            'wholesale_min_quantity' => 'integer',
            'is_featured' => 'boolean',
            'low_stock_threshold' => 'integer',
            'published_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (Product $product): void {
            if ($product->isDirty(['name_ar', 'name_en', 'sku']) || $product->search_text === null) {
                $product->search_text = $product->buildSearchText();
            }

            if ($product->status === ProductStatus::Published && $product->published_at === null) {
                $product->published_at = now();
            }
        });
    }

    /**
     * The normalized text the storefront search matches against (FR-SF-08..09): both names, the product SKU
     * and every variant SKU.
     */
    public function buildSearchText(): string
    {
        $variantSkus = $this->exists ? $this->variants()->pluck('sku')->implode(' ') : '';

        return ArabicNormalizer::normalize(implode(' ', [$this->name_ar, $this->name_en, $this->sku, $variantSkus]));
    }

    public function refreshSearchText(): void
    {
        $this->forceFill(['search_text' => $this->buildSearchText()])->saveQuietly();
    }

    /**
     * @return BelongsTo<Category, $this>
     */
    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    /**
     * @return HasMany<ProductVariant, $this>
     */
    public function variants(): HasMany
    {
        return $this->hasMany(ProductVariant::class)->orderBy('sort_order')->orderBy('id');
    }

    /**
     * @return HasManyThrough<StockLevel, ProductVariant, $this>
     */
    public function stockLevels(): HasManyThrough
    {
        return $this->hasManyThrough(StockLevel::class, ProductVariant::class);
    }

    /**
     * @return HasMany<ProductImage, $this>
     */
    public function images(): HasMany
    {
        return $this->hasMany(ProductImage::class)->orderByDesc('is_primary')->orderBy('sort_order')->orderBy('id');
    }

    /**
     * @return HasOne<ProductImage, $this>
     */
    public function primaryImage(): HasOne
    {
        return $this->hasOne(ProductImage::class)->ofMany(['is_primary' => 'max', 'id' => 'min']);
    }

    /**
     * @return HasMany<ProductSpec, $this>
     */
    public function specs(): HasMany
    {
        return $this->hasMany(ProductSpec::class)->orderBy('sort_order')->orderBy('id');
    }

    /**
     * @return BelongsToMany<Collection, $this>
     */
    public function collections(): BelongsToMany
    {
        return $this->belongsToMany(Collection::class)->withPivot('sort_order');
    }

    /**
     * Markets the product is visible in (FR-CAT-14).
     *
     * @return BelongsToMany<Market, $this>
     */
    public function markets(): BelongsToMany
    {
        return $this->belongsToMany(Market::class);
    }

    public function isNew(): bool
    {
        return $this->published_at !== null && $this->published_at->gt(now()->subDays(self::NEW_BADGE_DAYS));
    }

    /**
     * Discount percentage from the compare-at price, rounded down (FR-CAT-13).
     */
    public function discountPercent(): ?int
    {
        if ($this->compare_at_price_cents === null || $this->compare_at_price_cents <= $this->price_cents) {
            return null;
        }

        return intdiv(($this->compare_at_price_cents - $this->price_cents) * 100, $this->compare_at_price_cents);
    }

    /**
     * Published products visible in the market (FR-MKT-05, FR-CAT-12).
     *
     * @param  Builder<Product>  $query
     * @return Builder<Product>
     */
    #[Scope]
    protected function availableIn(Builder $query, Market $market): Builder
    {
        return $query
            ->where('status', ProductStatus::Published)
            ->whereHas('markets', fn (Builder $markets) => $markets->whereKey($market->id));
    }
}
