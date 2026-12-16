<?php

namespace App\Models;

use Database\Factories\CartFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/**
 * A shopping cart in one market (FR-CART-01..07, FR-MKT-04). Guests hold it by token for 30 days; a customer's
 * cart is attached to the account and follows them across devices.
 */
#[Fillable(['user_id', 'market_id', 'coupon_id'])]
class Cart extends Model
{
    /** @use HasFactory<CartFactory> */
    use HasFactory, MassPrunable;

    public const GUEST_LIFETIME_DAYS = 30;

    protected static function booted(): void
    {
        static::creating(function (Cart $cart): void {
            $cart->token ??= (string) Str::uuid();
        });
    }

    /**
     * Abandoned guest carts (FR-CART-04).
     *
     * @return Builder<Cart>
     */
    public function prunable(): Builder
    {
        return static::query()->whereNull('user_id')->where('updated_at', '<', now()->subDays(self::GUEST_LIFETIME_DAYS));
    }

    /**
     * @return HasMany<CartItem, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(CartItem::class)->orderBy('id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsTo<Market, $this>
     */
    public function market(): BelongsTo
    {
        return $this->belongsTo(Market::class);
    }

    /**
     * @return BelongsTo<Coupon, $this>
     */
    public function coupon(): BelongsTo
    {
        return $this->belongsTo(Coupon::class);
    }
}
