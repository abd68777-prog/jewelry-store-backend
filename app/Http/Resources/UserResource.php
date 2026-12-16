<?php

namespace App\Http\Resources;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin User
 */
class UserResource extends JsonResource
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
            'phone' => $this->phone,
            'role' => $this->role,
            'customer_type' => $this->customer_type,
            'locale' => $this->locale,
            'market' => $this->whenLoaded('lastMarket', fn () => $this->lastMarket?->code),
            'email_verified' => $this->email_verified_at !== null,
            'profile_complete' => $this->phone !== null,
        ];
    }
}
