<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\AuditLog;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Staff accounts: Clerk invitation, limit of three, permission levels, disabling and removal (FR-USR-01..04).
 */
class StaffManagementTest extends TestCase
{
    use RefreshDatabase;

    private int $clerkInvitationStatus = 200;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PermissionSeeder::class);
        config(['services.clerk.api_url' => 'https://api.clerk.test/v1', 'services.clerk.secret_key' => 'sk_test_secret']);
        Http::preventStrayRequests();
        Http::fake(['https://api.clerk.test/v1/invitations' => fn () => $this->clerkInvitationStatus === 200
            ? Http::response(['id' => 'inv_123', 'status' => 'pending'])
            : Http::response(['errors' => [['code' => 'form_identifier_exists']]], $this->clerkInvitationStatus)]);
    }

    public function test_the_admin_invites_a_staff_member_with_section_levels(): void
    {
        $admin = $this->actingAsAdmin();

        $response = $this->postJson(route('v1.admin.staff.store'), [
            'name' => 'Rami',
            'email' => 'Rami@Example.com',
            'permissions' => ['catalog' => 'edit', 'orders' => 'view', 'reports' => 'none'],
        ]);

        $response->assertCreated()
            ->assertJsonPath('data.email', 'rami@example.com')
            ->assertJsonPath('data.status', 'active')
            ->assertJsonPath('data.invitation_accepted', false)
            ->assertJsonPath('data.permissions', ['catalog' => 'edit', 'orders' => 'view']);

        $staff = User::where('email', 'rami@example.com')->firstOrFail();
        $this->assertSame(UserRole::Staff, $staff->role);
        $this->assertNull($staff->clerk_id);
        $this->assertTrue($staff->can('catalog.edit'));
        $this->assertFalse($staff->can('orders.update-status'));

        Http::assertSent(fn (HttpRequest $request): bool => $request->url() === 'https://api.clerk.test/v1/invitations'
            && $request['email_address'] === 'rami@example.com'
            && $request['notify'] === true);
        $this->assertDatabaseHas('audit_logs', ['action' => 'staff.invited', 'user_id' => $admin->id, 'subject_id' => $staff->id]);
    }

    public function test_at_most_three_active_staff_members(): void
    {
        $this->actingAsAdmin();
        User::factory()->staff()->count(3)->create();

        $this->postJson(route('v1.admin.staff.store'), ['name' => 'Fourth', 'email' => 'fourth@example.com', 'permissions' => []])
            ->assertUnprocessable()
            ->assertJsonPath('code', 'staff_limit_reached');

        $this->assertDatabaseMissing('users', ['email' => 'fourth@example.com']);
        Http::assertNothingSent();
    }

    public function test_disabled_staff_free_a_seat_and_re_enabling_needs_one(): void
    {
        $this->actingAsAdmin();
        [$first] = User::factory()->staff()->count(3)->create();

        $this->patchJson(route('v1.admin.staff.update', $first), ['status' => 'disabled'])
            ->assertOk()
            ->assertJsonPath('data.status', 'disabled');

        $this->postJson(route('v1.admin.staff.store'), ['name' => 'New', 'email' => 'new@example.com', 'permissions' => []])
            ->assertCreated();

        $this->patchJson(route('v1.admin.staff.update', $first), ['status' => 'active'])
            ->assertUnprocessable()
            ->assertJsonPath('code', 'staff_limit_reached');
    }

    public function test_a_clerk_failure_rolls_back_the_invitation(): void
    {
        $this->clerkInvitationStatus = 422;
        $this->actingAsAdmin();

        $this->postJson(route('v1.admin.staff.store'), ['name' => 'Rami', 'email' => 'rami@example.com', 'permissions' => []])
            ->assertStatus(502)
            ->assertJsonPath('code', 'invitation_failed');

        $this->assertDatabaseMissing('users', ['email' => 'rami@example.com']);
    }

    public function test_an_email_that_already_has_an_account_is_rejected(): void
    {
        $this->actingAsAdmin();
        User::factory()->create(['email' => 'customer@example.com']);

        $this->postJson(route('v1.admin.staff.store'), ['name' => 'X', 'email' => 'customer@example.com', 'permissions' => []])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('email');
    }

    public function test_invalid_permission_levels_are_rejected(): void
    {
        $this->actingAsAdmin();

        $this->postJson(route('v1.admin.staff.store'), [
            'name' => 'X',
            'email' => 'x@example.com',
            'permissions' => ['settings' => 'view', 'catalog' => 'delete'],
        ])->assertUnprocessable()->assertJsonValidationErrors('permissions');
    }

    public function test_the_admin_changes_levels_and_the_change_is_audited(): void
    {
        $this->actingAsAdmin();
        $staff = User::factory()->staff()->create();

        $this->patchJson(route('v1.admin.staff.update', $staff), ['permissions' => ['inventory' => 'adjust']])
            ->assertOk()
            ->assertJsonPath('data.permissions', ['inventory' => 'adjust']);

        $this->patchJson(route('v1.admin.staff.update', $staff), ['permissions' => ['inventory' => 'view']])
            ->assertOk()
            ->assertJsonPath('data.permissions', ['inventory' => 'view']);

        $this->assertFalse($staff->refresh()->can('inventory.adjust'));
        $this->assertSame(2, AuditLog::where('action', 'staff.permissions_updated')->count());
    }

    public function test_removing_a_staff_member_keeps_the_record(): void
    {
        $this->actingAsAdmin();
        $staff = User::factory()->staff()->create();

        $this->deleteJson(route('v1.admin.staff.destroy', $staff))->assertNoContent();

        $this->assertSoftDeleted($staff);
        $this->assertDatabaseHas('audit_logs', ['action' => 'staff.removed', 'subject_id' => $staff->id]);
    }

    public function test_customers_and_the_admin_cannot_be_managed_as_staff(): void
    {
        $admin = $this->actingAsAdmin();
        $customer = User::factory()->create();

        $this->patchJson(route('v1.admin.staff.update', $customer), ['status' => 'disabled'])->assertNotFound();
        $this->deleteJson(route('v1.admin.staff.destroy', $admin))->assertNotFound();
        $this->assertSame(UserStatus::Active, $customer->refresh()->status);
    }

    public function test_the_permission_matrix_lists_staff_levels(): void
    {
        $this->actingAsAdmin();

        $this->getJson(route('v1.admin.permission-matrix'))
            ->assertOk()
            ->assertJsonFragment(['section' => 'inventory', 'admin_only' => false, 'levels' => ['none', 'view', 'adjust']])
            ->assertJsonFragment(['section' => 'settings', 'admin_only' => true, 'levels' => ['none']]);
    }
}
