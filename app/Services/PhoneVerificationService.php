<?php

namespace App\Services;

use App\Exceptions\BusinessException;
use App\Models\PhoneVerification;
use App\Models\User;
use App\Rules\PakistanPhoneNumber;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

class PhoneVerificationService
{
    private const TTL_MINUTES = 10;

    /** No 0/O or 1/I, in case the code is typed by hand. */
    private const ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

    private const CODE_LENGTH = 6;

    /**
     * @return array{wa_url: string, expires_at: Carbon}
     */
    public function create(User $user): array
    {
        $number = preg_replace('/\D+/', '', (string) config('services.whatsapp.business_number'));

        if ($number === '') {
            throw new BusinessException(
                'Phone verification is not available right now.',
                Response::HTTP_SERVICE_UNAVAILABLE,
                errorCode: 'phone_verification_unavailable',
            );
        }

        if (blank($user->phone)) {
            throw new BusinessException(
                'Add a phone number to your profile first.',
                errorCode: 'phone_missing',
            );
        }

        $code = '';

        for ($i = 0; $i < self::CODE_LENGTH; $i++) {
            $code .= self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)];
        }

        $expiresAt = now()->addMinutes(self::TTL_MINUTES);

        DB::transaction(function () use ($user, $code, $expiresAt): void {
            PhoneVerification::query()
                ->where('user_id', $user->id)
                ->whereNull('used_at')
                ->where('expires_at', '>', now())
                ->update(['expires_at' => now()]);

            PhoneVerification::query()->create([
                'user_id' => $user->id,
                'phone' => $user->phone,
                'code_hash' => $this->hash($code),
                'expires_at' => $expiresAt,
            ]);
        });

        return [
            'wa_url' => "https://wa.me/{$number}?text=VERIFY%20{$code}",
            'expires_at' => $expiresAt,
        ];
    }

    public function handleMessage(string $text, ?string $sender): void
    {
        $pattern = '/\bVERIFY\s+(['.self::ALPHABET.']{'.self::CODE_LENGTH.'})\b/i';

        if (preg_match($pattern, $text, $matches) !== 1) {
            return;
        }

        $sender = $sender === null || trim($sender) === '' ? null : PakistanPhoneNumber::normalize($sender);

        DB::transaction(function () use ($matches, $sender): void {
            $verification = PhoneVerification::query()
                ->where('code_hash', $this->hash(strtoupper($matches[1])))
                ->latest('id')
                ->lockForUpdate()
                ->first();

            if ($verification === null || $verification->used_at !== null) {
                return;
            }

            $user = $verification->user;

            if ($user === null) {
                return;
            }

            $failure = match (true) {
                $verification->expires_at->lte(now()) => 'expired',
                $sender === null => 'sender_missing',
                $sender !== PakistanPhoneNumber::normalize($user->phone) => 'sender_mismatch',
                default => null,
            };

            $verification->update([
                'sender_phone' => $sender === null ? null : mb_substr($sender, 0, 32),
                'failure_reason' => $failure,
                'used_at' => $failure === null ? now() : null,
            ]);

            if ($failure === null) {
                $user->forceFill([
                    'phone_verified_at' => now(),
                    'phone_verified_method' => 'whatsapp',
                ])->save();
            }
        });
    }

    public function verifyWithFirebase(User $user, string $tokenPhone): void
    {
        if (blank($user->phone)) {
            throw new BusinessException(
                'Add a phone number to your profile first.',
                errorCode: 'phone_missing',
            );
        }

        if (PakistanPhoneNumber::normalize($tokenPhone) !== PakistanPhoneNumber::normalize($user->phone)) {
            throw new BusinessException(
                'The verified number does not match the phone number on your profile.',
                errorCode: 'phone_mismatch',
            );
        }

        $user->forceFill([
            'phone_verified_at' => now(),
            'phone_verified_method' => 'firebase',
        ])->save();
    }

    public function markVerified(User $user): void
    {
        $user->forceFill([
            'phone_verified_at' => now(),
            'phone_verified_method' => 'admin',
        ])->save();
    }

    public function removeVerification(User $user): void
    {
        $user->forceFill([
            'phone_verified_at' => null,
            'phone_verified_method' => null,
        ])->save();
    }

    /** Latest WhatsApp message matched to one of the user's codes, without the code hash. */
    public function lastAttempt(User $user): ?PhoneVerification
    {
        return PhoneVerification::query()
            ->select(['id', 'user_id', 'sender_phone', 'failure_reason', 'updated_at'])
            ->where('user_id', $user->id)
            ->where(fn ($query) => $query
                ->whereNotNull('used_at')
                ->orWhereNotNull('sender_phone')
                ->orWhereNotNull('failure_reason'))
            ->latest('updated_at')
            ->latest('id')
            ->first();
    }

    /** Failure reported since the newest code was issued. */
    public function lastFailureReason(User $user): ?string
    {
        if ($user->phone_verified_at !== null) {
            return null;
        }

        $latest = PhoneVerification::query()->where('user_id', $user->id)->latest('id')->first();

        if ($latest === null) {
            return null;
        }

        return PhoneVerification::query()
            ->where('user_id', $user->id)
            ->whereNotNull('failure_reason')
            ->where('updated_at', '>=', $latest->created_at)
            ->latest('updated_at')
            ->latest('id')
            ->value('failure_reason');
    }

    private function hash(string $code): string
    {
        return hash_hmac('sha256', $code, (string) config('app.key'));
    }
}
