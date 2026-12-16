<?php

namespace Tests;

use App\Models\User;
use App\Services\StaffManager;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Tests\Concerns\ChecksOpenApiResponses;

abstract class TestCase extends BaseTestCase
{
    use ChecksOpenApiResponses;

    /**
     * Authenticate as the store owner through the Clerk guard (bypasses token verification).
     */
    protected function actingAsAdmin(): User
    {
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin, 'clerk');

        return $admin;
    }

    /**
     * Authenticate as a staff member with the given levels per section, e.g. ['catalog' => 'edit'].
     *
     * @param  array<string, string>  $levels
     */
    protected function actingAsStaff(array $levels = []): User
    {
        $this->seed(PermissionSeeder::class);

        $staff = User::factory()->staff()->create();
        app(StaffManager::class)->updateLevels($staff, $levels, $staff);
        $this->actingAs($staff->refresh(), 'clerk');

        return $staff;
    }

    protected function actingAsCustomer(): User
    {
        $customer = User::factory()->create();
        $this->actingAs($customer, 'clerk');

        return $customer;
    }
}
