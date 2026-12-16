<?php

namespace Tests\Feature;

use App\Enums\DashboardSection;
use App\Models\Region;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The permission matrix of SRS §6.2 enforced in the API (FR-USR-02, NFR-SEC-04, TS-16).
 */
class DashboardAccessTest extends TestCase
{
    use RefreshDatabase;

    public function test_customers_cannot_enter_the_dashboard(): void
    {
        $this->actingAsCustomer();

        $this->getJson(route('v1.admin.me'))
            ->assertForbidden()
            ->assertJsonPath('code', 'forbidden');
    }

    public function test_guests_must_sign_in(): void
    {
        $this->getJson(route('v1.admin.me'))->assertUnauthorized();
    }

    public function test_staff_without_a_section_permission_is_refused(): void
    {
        $this->actingAsStaff(['catalog' => 'edit']);

        $this->getJson(route('v1.admin.regions.index'))
            ->assertForbidden()
            ->assertJsonPath('code', 'forbidden');
    }

    public function test_a_view_level_reads_but_cannot_write(): void
    {
        $region = Region::factory()->create();
        $this->actingAsStaff(['shipping' => 'view']);

        $this->getJson(route('v1.admin.regions.index'))->assertOk();
        $this->patchJson(route('v1.admin.regions.update', $region), ['shipping_fee_cents' => 500])->assertForbidden();
    }

    public function test_an_edit_level_includes_viewing(): void
    {
        $region = Region::factory()->create();
        $this->actingAsStaff(['shipping' => 'edit']);

        $this->getJson(route('v1.admin.regions.index'))->assertOk();
        $this->patchJson(route('v1.admin.regions.update', $region), ['shipping_fee_cents' => 500])->assertOk();
    }

    public function test_admin_only_sections_are_closed_to_staff_with_every_level(): void
    {
        $this->actingAsStaff(collect(DashboardSection::cases())
            ->filter(fn (DashboardSection $section): bool => $section->staffLevels() !== [])
            ->mapWithKeys(fn (DashboardSection $section): array => [$section->value => array_key_last($section->staffLevels())])
            ->all());

        $this->getJson(route('v1.admin.settings.show'))->assertForbidden();
        $this->getJson(route('v1.admin.staff.index'))->assertForbidden();
        $this->getJson(route('v1.admin.currencies.index'))->assertForbidden();
    }

    public function test_the_admin_passes_every_check(): void
    {
        $this->actingAsAdmin();

        $this->getJson(route('v1.admin.settings.show'))->assertOk();
        $this->getJson(route('v1.admin.staff.index'))->assertOk();
        $this->getJson(route('v1.admin.regions.index'))->assertOk();
        $this->getJson(route('v1.admin.me'))
            ->assertOk()
            ->assertJsonPath('data.role', 'admin')
            ->assertJsonCount(count(DashboardSection::allPermissions()), 'data.permissions');
    }

    public function test_staff_see_their_own_permissions(): void
    {
        $this->actingAsStaff(['orders' => 'update_status']);

        $this->getJson(route('v1.admin.me'))
            ->assertOk()
            ->assertJsonPath('data.role', 'staff')
            ->assertJsonPath('data.permissions', ['orders.update-status', 'orders.view']);
    }

    public function test_a_disabled_staff_member_loses_access_immediately(): void
    {
        $staff = $this->actingAsStaff(['shipping' => 'view']);
        $staff->forceFill(['status' => 'disabled'])->save();

        $this->getJson(route('v1.admin.regions.index'))->assertForbidden();
    }
}
