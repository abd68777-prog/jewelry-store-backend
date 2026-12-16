<?php

namespace App\Models;

use App\Enums\CustomerType;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Spatie\Permission\Traits\HasRoles;

/**
 * A local mirror of a Clerk user. Clerk owns credentials; this row owns store data such as role and market.
 */
#[Fillable(['clerk_id', 'name', 'email', 'email_verified_at', 'phone', 'locale', 'last_market_id'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, HasRoles, Notifiable, SoftDeletes;

    /**
     * Staff permissions (SRS §6.2) are checked through the Clerk API guard.
     */
    protected string $guard_name = 'clerk';

    /**
     * Mirrors the column defaults so freshly created users are complete without a refresh.
     *
     * @var array<string, string>
     */
    protected $attributes = [
        'role' => 'customer',
        'customer_type' => 'retail',
        'status' => 'active',
        'locale' => 'ar',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'role' => UserRole::class,
            'status' => UserStatus::class,
            'customer_type' => CustomerType::class,
        ];
    }

    /**
     * @return BelongsTo<Market, $this>
     */
    public function lastMarket(): BelongsTo
    {
        return $this->belongsTo(Market::class, 'last_market_id');
    }

    /**
     * @return HasOne<TraderProfile, $this>
     */
    public function traderProfile(): HasOne
    {
        return $this->hasOne(TraderProfile::class);
    }

    /**
     * @return HasMany<Address, $this>
     */
    public function addresses(): HasMany
    {
        return $this->hasMany(Address::class);
    }

    /**
     * @return HasMany<Order, $this>
     */
    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }

    public function isActive(): bool
    {
        return $this->status === UserStatus::Active;
    }

    /**
     * Admins and staff may use the dashboard; customers may not (FR-AUTH-09).
     */
    public function isDashboardUser(): bool
    {
        return in_array($this->role, [UserRole::Admin, UserRole::Staff], true);
    }

    public function isApprovedTrader(): bool
    {
        return $this->customer_type === CustomerType::Trader;
    }
}
