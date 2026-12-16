<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One use of a coupon by a confirmed order (FR-DSC-04..05). Released, not deleted, when the order is cancelled.
 */
#[Fillable(['coupon_id', 'user_id', 'order_id', 'discount_cents', 'released_at'])]
class CouponRedemption extends Model
{
    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'discount_cents' => 'integer',
            'released_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Coupon, $this>
     */
    public function coupon(): BelongsTo
    {
        return $this->belongsTo(Coupon::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class)->withTrashed();
    }

    /**
     * @param  Builder<CouponRedemption>  $query
     * @return Builder<CouponRedemption>
     */
    #[Scope]
    protected function counted(Builder $query): Builder
    {
        return $query->whereNull('released_at');
    }
}
