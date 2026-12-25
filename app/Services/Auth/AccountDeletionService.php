<?php

namespace App\Services\Auth;

use App\Enums\ShopVerificationStatus;
use App\Enums\UserStatus;
use App\Models\AppNotification;
use App\Models\Cart;
use App\Models\CustomerAddress;
use App\Models\DeviceToken;
use App\Models\ShopVerification;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class AccountDeletionService
{
    /**
     * Delete account-held personal data while retaining order and payment
     * records that the business may need for tax, fraud, and dispute purposes.
     */
    public function delete(User $user): void
    {
        DB::transaction(function () use ($user): void {
            $user = User::query()->lockForUpdate()->findOrFail($user->id);
            $userId = $user->id;
            $originalEmail = $user->email;
            $photoPath = $user->profile_photo_path;
            $shopPhotoPaths = ShopVerification::query()->where('user_id', $userId)->pluck('photo_path')->all();

            Cart::query()->where('user_id', $userId)->delete();
            CustomerAddress::query()->where('user_id', $userId)->delete();
            DeviceToken::query()->where('user_id', $userId)->delete();
            ShopVerification::query()->where('user_id', $userId)->delete();
            AppNotification::query()->where('user_id', $userId)->delete();
            DB::table('sessions')->where('user_id', $userId)->delete();

            if (is_string($originalEmail) && $originalEmail !== '') {
                DB::table('password_reset_tokens')->where('email', $originalEmail)->delete();
            }

            $user->forceFill([
                'name' => 'Deleted customer',
                'phone' => 'deleted-'.$userId,
                'email' => 'deleted-'.$userId.'@deleted.local',
                'area' => null,
                'shop_name' => null,
                'password' => Hash::make(Str::random(64)),
                'status' => UserStatus::Inactive,
                'remember_token' => null,
                'profile_photo_path' => null,
                'shop_verification_status' => ShopVerificationStatus::Unverified,
                'shop_verified_at' => null,
            ])->save();

            $user->delete();

            if ($photoPath !== null) {
                DB::afterCommit(fn () => Storage::disk('local')->delete($photoPath));
            }

            if ($shopPhotoPaths !== []) {
                DB::afterCommit(fn () => Storage::disk('local')->delete($shopPhotoPaths));
            }
        });
    }
}
