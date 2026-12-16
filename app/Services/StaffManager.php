<?php

namespace App\Services;

use App\Enums\DashboardSection;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Exceptions\ApiException;
use App\Models\User;
use App\Services\Clerk\ClerkClient;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\DB;

/**
 * Staff accounts (FR-USR-01..04): at most three active staff, invited through Clerk, with one permission
 * level per dashboard section (SRS §6.2). Disabling or deleting keeps the staff member's history.
 */
class StaffManager
{
    public const MAX_ACTIVE_STAFF = 3;

    public function __construct(
        private readonly ClerkClient $clerk,
        private readonly AuditLogger $auditLogger,
    ) {}

    /**
     * @param  array<string, string>  $levels  section => level, e.g. ['catalog' => 'edit']
     */
    public function invite(string $name, string $email, array $levels, User $admin): User
    {
        return DB::transaction(function () use ($name, $email, $levels, $admin): User {
            $this->ensureSeatAvailable();

            $staff = new User(['name' => $name, 'email' => $email]);
            $staff->forceFill(['role' => UserRole::Staff, 'status' => UserStatus::Active])->save();
            $staff->syncPermissions($this->permissionsFor($levels));

            $this->auditLogger->record($admin, 'staff.invited', $staff, ['new' => ['email' => $email, 'levels' => $levels]]);

            // Last, so a Clerk failure rolls the local account back.
            try {
                $this->clerk->createInvitation($email, config('services.clerk.staff_invitation_redirect_url'));
            } catch (RequestException|ConnectionException $exception) {
                report($exception);

                throw new ApiException('invitation_failed', __('The invitation email could not be sent. Please try again.'), 502);
            }

            return $staff;
        });
    }

    /**
     * @param  array<string, string>  $levels
     */
    public function updateLevels(User $staff, array $levels, User $admin): void
    {
        $old = $this->levels($staff);

        DB::transaction(function () use ($staff, $levels, $admin, $old): void {
            $staff->syncPermissions($this->permissionsFor($levels));
            $this->auditLogger->record($admin, 'staff.permissions_updated', $staff, ['old' => $old, 'new' => $levels]);
        });
    }

    public function setStatus(User $staff, UserStatus $status, User $admin): void
    {
        if ($staff->status === $status) {
            return;
        }

        DB::transaction(function () use ($staff, $status, $admin): void {
            if ($status === UserStatus::Active) {
                $this->ensureSeatAvailable();
            }

            $staff->forceFill(['status' => $status]);
            $this->auditLogger->recordChanges($admin, 'staff.status_changed', $staff);
            $staff->save();
        });
    }

    /**
     * Soft delete: the account can no longer sign in, but its audit trail and order history stay intact.
     */
    public function remove(User $staff, User $admin): void
    {
        DB::transaction(function () use ($staff, $admin): void {
            $this->auditLogger->record($admin, 'staff.removed', $staff);
            $staff->delete();
        });
    }

    /**
     * The staff member's level per section, derived from their permissions. Sections without access are omitted.
     *
     * @return array<string, string>
     */
    public function levels(User $staff): array
    {
        $granted = $staff->getPermissionNames()->all();
        $levels = [];

        foreach (DashboardSection::cases() as $section) {
            foreach (array_reverse($section->staffLevels(), true) as $level => $permissions) {
                if (array_diff($permissions, $granted) === []) {
                    $levels[$section->value] = $level;

                    break;
                }
            }
        }

        return $levels;
    }

    /**
     * @param  array<string, string>  $levels
     * @return list<string>
     */
    private function permissionsFor(array $levels): array
    {
        $permissions = [];

        foreach ($levels as $section => $level) {
            if ($level === 'none') {
                continue;
            }

            array_push($permissions, ...DashboardSection::from($section)->staffLevels()[$level]);
        }

        return array_values(array_unique($permissions));
    }

    private function ensureSeatAvailable(): void
    {
        $activeStaff = User::query()
            ->where('role', UserRole::Staff)
            ->where('status', UserStatus::Active)
            ->lockForUpdate()
            ->count();

        if ($activeStaff >= self::MAX_ACTIVE_STAFF) {
            throw new ApiException('staff_limit_reached', __('The store can have at most :max active staff members.', ['max' => self::MAX_ACTIVE_STAFF]), 422);
        }
    }
}
