<?php

namespace App\Services\Auth;

use App\Enums\AccountType;
use App\Enums\UserStatus;
use App\Exceptions\BusinessException;
use App\Models\User;
use App\Services\LoyaltyService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

class AuthService
{
    public function __construct(
        private readonly PasswordResetService $passwordResetService,
        private readonly LoyaltyService $loyaltyService,
    ) {}

    /**
     * @param  array{name: string, phone: string, email?: string|null, area?: string, shop_name?: string|null, account_type?: string, password: string}  $data
     * @return array{user: User, token: string}
     */
    public function register(array $data): array
    {
        $user = DB::transaction(function () use ($data): User {
            $this->releaseDeletedIdentity($data['phone'], $data['email'] ?? null);

            $user = new User([
                'name' => $data['name'],
                'phone' => $data['phone'],
                'email' => $data['email'] ?? null,
                'area' => $data['area'] ?? null,
                'shop_name' => $data['shop_name'] ?? null,
                'password' => $data['password'],
                'status' => UserStatus::Active,
            ]);
            $user->forceFill(['account_type' => $data['account_type'] ?? AccountType::Shop])->save();
            $this->loyaltyService->grantSignupBonus($user);

            return $user;
        });

        return $this->issueToken($user);
    }

    /**
     * @return array{user: User, token: string}
     */
    public function login(string $phone, string $password): array
    {
        $user = User::query()->where('phone', $phone)->first();

        if ($user === null) {
            $deleted = User::onlyTrashed()->where('phone', $phone)->first();

            if ($deleted !== null && Hash::check($password, (string) $deleted->password)) {
                throw new BusinessException(
                    'Your account is disabled. Please contact support or create a new account to use the app.',
                    Response::HTTP_FORBIDDEN,
                );
            }

            throw new BusinessException(
                'Invalid phone number or password.',
                Response::HTTP_UNPROCESSABLE_ENTITY,
            );
        }

        if (! Hash::check($password, (string) $user->password)) {
            throw new BusinessException(
                'Invalid phone number or password.',
                Response::HTTP_UNPROCESSABLE_ENTITY,
            );
        }

        $this->ensureUserCanAuthenticate($user);

        return $this->issueToken($user);
    }

    public function sendPasswordResetLink(string $phone): void
    {
        $this->passwordResetService->sendResetLink($phone);
    }

    public function resetPassword(string $phone, string $token, string $password): void
    {
        $this->passwordResetService->resetPassword($phone, $token, $password);

        User::query()->where('phone', $phone)->first()?->forceFill(['must_change_password' => false])->save();
    }

    /**
     * Signs the user out everywhere; they must choose a new password after signing in.
     */
    public function setTemporaryPassword(User $user, string $password): void
    {
        DB::transaction(function () use ($user, $password): void {
            $user->forceFill(['password' => $password, 'must_change_password' => true])->save();
            $user->tokens()->delete();
        });
    }

    /**
     * @param  array{name?: string, email?: string|null, phone?: string, area?: string, shop_name?: string|null, password?: string, photo?: UploadedFile}  $data
     */
    public function updateProfile(User $user, array $data): User
    {
        $path = ($data['photo'] ?? null)?->store("profile-photos/{$user->id}", 'local');
        if ($path === false) {
            throw new BusinessException('Could not store your profile photo. Please try again.', Response::HTTP_SERVICE_UNAVAILABLE);
        }

        try {
            return DB::transaction(function () use ($user, $data, $path): User {
                $user = User::query()->lockForUpdate()->findOrFail($user->id);
                if ($user->status !== UserStatus::Active) {
                    throw new BusinessException('Your account is not active. Please contact support.', Response::HTTP_FORBIDDEN);
                }

                $previousPath = $user->profile_photo_path;
                if ($path !== null) {
                    $user->profile_photo_path = $path;
                }

                $updated = $this->saveProfileDetails($user, $data);

                if ($path !== null && $previousPath !== null && $previousPath !== $path) {
                    DB::afterCommit(fn () => $this->deleteProfilePhoto($previousPath));
                }

                return $updated;
            });
        } catch (Throwable $exception) {
            if ($path !== null) {
                $this->deleteProfilePhoto($path);
            }

            throw $exception;
        }
    }

    private function deleteProfilePhoto(string $path): void
    {
        try {
            Storage::disk('local')->delete($path);
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    /**
     * @param  array{name?: string, email?: string|null, phone?: string, area?: string, shop_name?: string|null, password?: string}  $data
     */
    private function saveProfileDetails(User $user, array $data): User
    {
        if (isset($data['phone']) && $data['phone'] !== $user->phone) {
            $exists = User::query()
                ->where('phone', $data['phone'])
                ->where('id', '!=', $user->id)
                ->exists();

            if ($exists) {
                throw new BusinessException(
                    'This phone number is already registered.',
                    Response::HTTP_UNPROCESSABLE_ENTITY,
                    ['phone' => ['This phone number is already registered.']],
                );
            }
        }

        if (array_key_exists('email', $data) && $data['email'] !== $user->email) {
            if ($data['email'] !== null) {
                $exists = User::query()
                    ->where('email', $data['email'])
                    ->where('id', '!=', $user->id)
                    ->exists();

                if ($exists) {
                    throw new BusinessException(
                        'This email is already registered.',
                        Response::HTTP_UNPROCESSABLE_ENTITY,
                        ['email' => ['This email is already registered.']],
                    );
                }
            }
        }

        if (isset($data['name'])) {
            $user->name = $data['name'];
        }

        if (array_key_exists('email', $data)) {
            $user->email = $data['email'];
        }

        if (isset($data['phone'])) {
            $user->phone = $data['phone'];
        }

        if (isset($data['area'])) {
            $user->area = $data['area'];
        }

        if (array_key_exists('shop_name', $data)) {
            $user->shop_name = $data['shop_name'];
        }

        if (! empty($data['password'])) {
            $user->password = $data['password'];
            $user->must_change_password = false;
        }

        $user->save();

        return $user->fresh();
    }

    /**
     * A soft-deleted customer still owns the unique phone and email.
     * Move those aside so the same person can register a new account.
     */
    private function releaseDeletedIdentity(string $phone, ?string $email): void
    {
        $deletedAccounts = User::onlyTrashed()
            ->where(function ($query) use ($phone, $email): void {
                $query->where('phone', $phone);

                if ($email !== null && $email !== '') {
                    $query->orWhere('email', $email);
                }
            })
            ->get();

        foreach ($deletedAccounts as $deleted) {
            $deleted->phone = 'del'.$deleted->id;
            $deleted->email = 'deleted-'.$deleted->id.'@disabled.local';
            $deleted->save();
        }
    }

    private function ensureUserCanAuthenticate(User $user): void
    {
        if ($user->status === UserStatus::Blocked) {
            throw new BusinessException(
                'Your account has been blocked. Please contact support.',
                Response::HTTP_FORBIDDEN,
            );
        }

        if ($user->status === UserStatus::Inactive) {
            throw new BusinessException(
                'Your account is inactive. Please contact support.',
                Response::HTTP_FORBIDDEN,
            );
        }

        if ($user->password === null) {
            throw new BusinessException(
                'Password login is not available for this account.',
                Response::HTTP_UNPROCESSABLE_ENTITY,
            );
        }
    }

    /**
     * @return array{user: User, token: string}
     */
    private function issueToken(User $user): array
    {
        $user->tokens()->delete();

        $token = $user->createToken('mobile-api')->plainTextToken;

        return [
            'user' => $user,
            'token' => $token,
        ];
    }
}
