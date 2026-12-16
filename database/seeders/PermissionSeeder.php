<?php

namespace Database\Seeders;

use App\Enums\DashboardSection;
use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

/**
 * Creates every permission of the SRS §6.2 matrix for the Clerk guard. Safe to run repeatedly.
 */
class PermissionSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        foreach (DashboardSection::allPermissions() as $permission) {
            Permission::findOrCreate($permission, 'clerk');
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
}
