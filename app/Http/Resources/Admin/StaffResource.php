<?php

namespace App\Http\Resources\Admin;

use App\Models\User;
use App\Services\StaffManager;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin User
 */
class StaffResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'email' => $this->email,
            'status' => $this->status,
            'invitation_accepted' => $this->clerk_id !== null,
            'permissions' => (object) app(StaffManager::class)->levels($this->resource),
            'created_at' => $this->created_at,
        ];
    }
}
