<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Enums\DashboardSection;
use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * What the signed-in dashboard user may do, so the dashboard can hide what the API would refuse (FR-USR-02).
 */
class AccessController extends Controller
{
    public function me(Request $request): JsonResponse
    {
        $user = $request->user();

        return response()->json(['data' => [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'role' => $user->role,
            'locale' => $user->locale,
            'permissions' => $user->role === UserRole::Admin
                ? DashboardSection::allPermissions()
                : $user->getPermissionNames()->sort()->values()->all(),
        ]]);
    }

    /**
     * The permission matrix of SRS §6.2: the levels the admin can grant staff in each section.
     */
    public function matrix(): JsonResponse
    {
        $sections = collect(DashboardSection::cases())->map(fn (DashboardSection $section): array => [
            'section' => $section->value,
            'admin_only' => $section->staffLevels() === [],
            'levels' => ['none', ...array_keys($section->staffLevels())],
        ]);

        return response()->json(['data' => $sections->values()]);
    }
}
