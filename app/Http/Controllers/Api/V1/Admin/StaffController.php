<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Admin\StoreStaffRequest;
use App\Http\Requests\Api\V1\Admin\UpdateStaffRequest;
use App\Http\Resources\Admin\StaffResource;
use App\Models\User;
use App\Services\StaffManager;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;

/**
 * Staff management for the admin (FR-USR-01..04).
 */
class StaffController extends Controller
{
    public function __construct(private readonly StaffManager $staffManager) {}

    public function index(): AnonymousResourceCollection
    {
        $staff = User::query()
            ->where('role', UserRole::Staff)
            ->with('permissions')
            ->orderBy('name')
            ->get();

        return StaffResource::collection($staff)->additional(['meta' => ['max_active_staff' => StaffManager::MAX_ACTIVE_STAFF]]);
    }

    public function store(StoreStaffRequest $request): JsonResponse
    {
        $staff = $this->staffManager->invite(
            $request->validated('name'),
            $request->validated('email'),
            $request->validated('permissions'),
            $request->user(),
        );

        return (new StaffResource($staff->load('permissions')))->response()->setStatusCode(Response::HTTP_CREATED);
    }

    public function update(UpdateStaffRequest $request, User $staff): StaffResource
    {
        $this->ensureStaff($staff);

        if ($request->has('name')) {
            $staff->update(['name' => $request->validated('name')]);
        }

        if ($request->has('permissions')) {
            $this->staffManager->updateLevels($staff, $request->validated('permissions'), $request->user());
        }

        if ($request->has('status')) {
            $this->staffManager->setStatus($staff, UserStatus::from($request->validated('status')), $request->user());
        }

        return new StaffResource($staff->refresh()->load('permissions'));
    }

    public function destroy(Request $request, User $staff): Response
    {
        $this->ensureStaff($staff);

        $this->staffManager->remove($staff, $request->user());

        return response()->noContent();
    }

    private function ensureStaff(User $user): void
    {
        abort_unless($user->role === UserRole::Staff, Response::HTTP_NOT_FOUND);
    }
}
