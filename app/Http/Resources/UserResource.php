<?php

namespace App\Http\Resources;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin User */
class UserResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'email' => $this->email,
            'phone' => $this->phone,
            'phone_verified' => $this->phone_verified_at !== null,
            'area' => $this->area,
            'shop_name' => $this->shop_name,
            'profile_photo' => $this->profile_photo_path === null ? null : basename($this->profile_photo_path),
            'status' => $this->status?->value,
            'account_type' => $this->account_type?->value,
            'must_change_password' => $this->must_change_password,
            'shop_verification_status' => $this->shop_verification_status?->value,
            'can_edit_home_layout' => $this->canEditHomeLayout(),
            'email_verified_at' => $this->email_verified_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
