<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\UpdateProfileRequest;
use App\Http\Resources\UserResource;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class ProfileController extends Controller
{
    public function show(Request $request): JsonResponse
    {
        return $this->respond($request->user());
    }

    public function update(UpdateProfileRequest $request): JsonResponse
    {
        $user = $request->user();
        $user->update($request->profileAttributes());

        return $this->respond($user);
    }

    /**
     * Always 200: the local user may have been created during this very request by the Clerk guard,
     * which would otherwise make the resource respond with 201.
     */
    private function respond(User $user): JsonResponse
    {
        return (new UserResource($user->load('lastMarket')))->response()->setStatusCode(Response::HTTP_OK);
    }
}
