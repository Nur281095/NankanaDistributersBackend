<?php

namespace App\Services;

use App\Enums\AccountType;
use App\Enums\AdminRole;
use App\Enums\AdminStatus;
use App\Enums\NotificationType;
use App\Enums\ShopVerificationStatus;
use App\Exceptions\BusinessException;
use App\Models\Admin;
use App\Models\CustomerAddress;
use App\Models\ShopVerification;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Throwable;

class ShopVerificationService
{
    public function __construct(
        private readonly NotificationService $notificationService,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function submit(User $user, array $data, UploadedFile $photo): ShopVerification
    {
        $path = $photo->store('shop-verifications/'.$user->id, 'local');

        if ($path === false) {
            throw new BusinessException('The photo could not be saved. Please retry.', 500);
        }

        try {
            return DB::transaction(function () use ($user, $data, $path) {
                $user = User::query()->lockForUpdate()->findOrFail($user->id);

                if (in_array($user->shop_verification_status, [ShopVerificationStatus::Pending, ShopVerificationStatus::Verified], true)) {
                    throw new BusinessException('Your shop verification is already pending or approved.');
                }

                $verification = $user->shopVerifications()->create([
                    'shop_name' => $data['shop_name'],
                    'photo_path' => $path,
                    'latitude' => $data['latitude'],
                    'longitude' => $data['longitude'],
                    'gps_accuracy_m' => $data['gps_accuracy_m'],
                    'captured_at' => $data['captured_at'],
                ]);

                $user->forceFill([
                    'shop_verification_status' => ShopVerificationStatus::Pending,
                    'shop_verified_at' => null,
                ])->save();

                $this->notifyAdmins($verification);

                return $verification;
            });
        } catch (Throwable $exception) {
            Storage::disk('local')->delete($path);

            throw $exception;
        }
    }

    /**
     * @param  'approve'|'reject'|'revoke'  $decision
     */
    public function decide(Admin $admin, int $verificationId, string $decision, ?string $reason = null): ShopVerification
    {
        if ($admin->status !== AdminStatus::Active || ! in_array($admin->role, [AdminRole::Admin, AdminRole::Manager], true)) {
            throw new BusinessException('Not authorized.', 403);
        }

        $reason = trim($reason ?? '') ?: null;

        if (! in_array($decision, ['approve', 'reject', 'revoke'], true) || ($decision !== 'approve' && $reason === null) || mb_strlen($reason ?? '') > 255) {
            throw new BusinessException('A valid decision and reason are required.');
        }

        return DB::transaction(function () use ($admin, $verificationId, $decision, $reason) {
            // Lock the user before the submission, the same order as submit().
            $initial = ShopVerification::query()->findOrFail($verificationId);
            $user = User::query()->lockForUpdate()->findOrFail($initial->user_id);
            $verification = ShopVerification::query()->lockForUpdate()->findOrFail($verificationId);

            $actionable = $decision === 'revoke'
                ? $verification->status === ShopVerificationStatus::Approved && $user->shop_verification_status === ShopVerificationStatus::Verified
                : $verification->status === ShopVerificationStatus::Pending && $user->shop_verification_status === ShopVerificationStatus::Pending;

            if (! $actionable) {
                throw new BusinessException('This submission is no longer actionable.', 409);
            }

            [$submissionStatus, $userStatus, $message] = match ($decision) {
                'approve' => [ShopVerificationStatus::Approved, ShopVerificationStatus::Verified, 'Your shop has been verified.'],
                'reject' => [ShopVerificationStatus::Rejected, ShopVerificationStatus::Rejected, 'Your shop verification was rejected: '.$reason],
                'revoke' => [ShopVerificationStatus::Revoked, ShopVerificationStatus::Revoked, 'Your shop verification was revoked: '.$reason],
            };

            $verification->forceFill([
                'status' => $submissionStatus,
                'reason' => $reason,
                'reviewed_by_admin_id' => $admin->id,
                'reviewed_at' => now(),
            ])->save();

            $user->forceFill([
                'shop_verification_status' => $userStatus,
                'shop_verified_at' => $decision === 'approve' ? now() : null,
                ...($decision === 'approve' ? ['account_type' => AccountType::Shop] : []),
            ])->save();

            if ($decision === 'approve') {
                $this->copyLocationToDefaultAddress($verification);
            }

            $this->notificationService->queueForUser(
                $user,
                'Shop verification',
                $message,
                NotificationType::System,
                ['type' => 'shop_verification_changed', 'status' => $userStatus->value],
                'shop_verification',
                $verification->id,
            );

            return $verification->fresh();
        });
    }

    /**
     * Gives the default address the verified shop pin, never replacing a pin it already has.
     * Returns the address that was (or with $dryRun, would be) filled.
     */
    public function copyLocationToDefaultAddress(ShopVerification $verification, bool $dryRun = false): ?CustomerAddress
    {
        return DB::transaction(function () use ($verification, $dryRun) {
            $address = CustomerAddress::query()
                ->where('user_id', $verification->user_id)
                ->where('is_default', true)
                ->lockForUpdate()
                ->first();

            if ($address === null || ($address->latitude !== null && $address->longitude !== null)) {
                return null;
            }

            if (! $dryRun) {
                $address->latitude = $verification->latitude;
                $address->longitude = $verification->longitude;
                $address->gps_accuracy_m = $verification->gps_accuracy_m;
                $address->location_captured_at = $verification->captured_at;
                $address->location_saved_at = now();
                $address->location_revision++;
                $address->save();
            }

            return $address;
        });
    }

    private function notifyAdmins(ShopVerification $verification): void
    {
        $admins = Admin::query()
            ->where('status', AdminStatus::Active)
            ->whereIn('role', [AdminRole::Admin, AdminRole::Manager])
            ->get();

        foreach ($admins as $admin) {
            $this->notificationService->queueForAdmin(
                $admin,
                'Shop verification request',
                $verification->shop_name.' submitted a shop for verification.',
                NotificationType::Admin,
                ['type' => 'shop_verification_changed', 'status' => 'pending'],
                'shop_verification',
                $verification->id,
            );
        }
    }
}
