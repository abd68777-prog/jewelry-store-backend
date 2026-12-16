<?php

namespace Database\Seeders;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Database\Seeder;

/**
 * Seeds the store owner (admin) by email from STORE_OWNER_EMAIL. The account has no Clerk id yet; it is
 * linked automatically the first time the owner signs in with that (verified) email.
 */
class StoreOwnerSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $email = config('app.owner_email');

        if (! $email) {
            $this->command?->warn('STORE_OWNER_EMAIL is not set; skipping the store owner account.');

            return;
        }

        $owner = User::withTrashed()->firstOrNew(['email' => strtolower($email)]);
        $owner->fill(['name' => $owner->name ?? 'Store Owner'])->forceFill(['role' => UserRole::Admin])->save();
    }
}
