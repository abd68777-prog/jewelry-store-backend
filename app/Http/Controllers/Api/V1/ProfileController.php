<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\UpdateProfileRequest;
use App\Http\Resources\UserResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class ProfileController extends Controller
{
    /**
     * Always 200: the local user may have been created during this very request by the Clerk guard,
     * which would otherwise make the resource respond with 201.
     */
    public function show(Request $request): JsonResponse
    {
        return (new UserResource($request->user()->loadMissing('lastMarket')))->response()->setStatusCode(Response::HTTP_OK);
    }

    public function update(UpdateProfileRequest $request): UserResource
    {
        $user = $request->user();
        $user->update($request->profileAttributes());

        return new UserResource($user->load('lastMarket'));
    }
}
