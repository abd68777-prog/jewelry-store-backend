<?php

namespace App\Services;

use App\Models\Setting;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Typed access to the store settings of FR-SET-01..04. Each key has a validation rule and a default;
 * secret keys are encrypted at rest and never returned by publicValues().
 */
class StoreSettings
{
    private const CACHE_KEY = 'store-settings';

    /**
     * @return array<string, array{rules: list<string>, default: mixed, secret?: bool, public?: bool}>
     */
    public static function definitions(): array
    {
        return [
            'store.name_ar' => ['rules' => ['string', 'max:100'], 'default' => 'متجر المجوهرات', 'public' => true],
            'store.name_en' => ['rules' => ['string', 'max:100'], 'default' => 'Jewelry Store', 'public' => true],
            'store.logo_url' => ['rules' => ['nullable', 'url', 'max:500'], 'default' => null, 'public' => true],
            'store.contact_email' => ['rules' => ['nullable', 'email', 'max:255'], 'default' => null, 'public' => true],
            'store.social_links' => ['rules' => ['array'], 'default' => [], 'public' => true],
            'store.social_links.*' => ['rules' => ['nullable', 'url', 'max:500'], 'default' => null],
            'notifications.admin_email' => ['rules' => ['nullable', 'email', 'max:255'], 'default' => null],
            'inventory.low_stock_threshold' => ['rules' => ['integer', 'min:0', 'max:10000'], 'default' => 2],
            'wholesale.default_min_quantity' => ['rules' => ['integer', 'min:1', 'max:10000'], 'default' => 6],
            'sham_cash.account_number' => ['rules' => ['nullable', 'string', 'max:64'], 'default' => null],
            'sham_cash.account_holder' => ['rules' => ['nullable', 'string', 'max:100'], 'default' => null],
            'sham_cash.instructions_ar' => ['rules' => ['nullable', 'string', 'max:2000'], 'default' => null],
            'sham_cash.instructions_en' => ['rules' => ['nullable', 'string', 'max:2000'], 'default' => null],
            'sham_cash.receipt_deadline_hours' => ['rules' => ['integer', 'min:1', 'max:720'], 'default' => 48],
            'stripe.mode' => ['rules' => ['in:test,live'], 'default' => 'test'],
            'stripe.publishable_key' => ['rules' => ['nullable', 'string', 'starts_with:pk_', 'max:255'], 'default' => null],
            'stripe.secret_key' => ['rules' => ['nullable', 'string', 'starts_with:sk_,rk_', 'max:255'], 'default' => null, 'secret' => true],
            'stripe.webhook_secret' => ['rules' => ['nullable', 'string', 'starts_with:whsec_', 'max:255'], 'default' => null, 'secret' => true],
        ];
    }

    /**
     * Validation rules keyed by setting name, for partial updates.
     *
     * @return array<string, list<string>>
     */
    public static function rules(): array
    {
        return collect(self::definitions())
            ->map(fn (array $definition, string $key): array => str_ends_with($key, '.*')
                ? $definition['rules']
                : ['sometimes', ...$definition['rules']])
            ->all();
    }

    public function get(string $key): mixed
    {
        $definition = self::definitions()[$key] ?? throw new InvalidArgumentException("Unknown setting [{$key}].");
        $raw = $this->stored()[$key] ?? null;

        if ($raw === null) {
            return $definition['default'];
        }

        return json_decode(($definition['secret'] ?? false) ? Crypt::decryptString($raw) : $raw, true);
    }

    /**
     * All settings with defaults applied, nested by group (store, sham_cash, ...). Secrets are replaced
     * with whether they are set, unless revealed.
     *
     * @return array<string, mixed>
     */
    public function all(bool $revealSecrets = false): array
    {
        return collect(self::definitions())
            ->reject(fn (array $definition, string $key): bool => str_ends_with($key, '.*'))
            ->map(function (array $definition, string $key) use ($revealSecrets): mixed {
                $value = $this->get($key);

                return ($definition['secret'] ?? false) && ! $revealSecrets ? $value !== null : $value;
            })
            ->undot()
            ->all();
    }

    /**
     * Settings the storefront may see, nested by group.
     *
     * @return array<string, mixed>
     */
    public function publicValues(): array
    {
        return collect(self::definitions())
            ->filter(fn (array $definition): bool => $definition['public'] ?? false)
            ->map(fn (array $definition, string $key): mixed => $this->get($key))
            ->undot()
            ->all();
    }

    /**
     * @param  array<string, mixed>  $values  validated values keyed by setting name
     */
    public function update(array $values, ?User $updatedBy = null): void
    {
        $definitions = self::definitions();

        DB::transaction(function () use ($values, $definitions, $updatedBy): void {
            foreach ($values as $key => $value) {
                if (! isset($definitions[$key]) || str_ends_with($key, '.*')) {
                    throw new InvalidArgumentException("Unknown setting [{$key}].");
                }

                $encoded = $value === null ? null : json_encode($value);

                Setting::updateOrCreate(['key' => $key], [
                    'value' => $encoded !== null && ($definitions[$key]['secret'] ?? false) ? Crypt::encryptString($encoded) : $encoded,
                    'updated_by' => $updatedBy?->id,
                ]);
            }
        });

        Cache::forget(self::CACHE_KEY);
    }

    /**
     * Raw stored values (secrets still encrypted), cached until the next update.
     *
     * @return array<string, ?string>
     */
    private function stored(): array
    {
        return Cache::rememberForever(self::CACHE_KEY, fn (): array => Setting::query()->pluck('value', 'key')->all());
    }
}
