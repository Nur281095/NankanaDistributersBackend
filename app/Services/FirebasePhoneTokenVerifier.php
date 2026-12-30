<?php

namespace App\Services;

use App\Exceptions\BusinessException;
use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/** Verifies Firebase Auth ID tokens issued after phone OTP sign-in. */
class FirebasePhoneTokenVerifier
{
    private const CERTS_URL = 'https://www.googleapis.com/robot/v1/metadata/x509/securetoken@system.gserviceaccount.com';

    private const CACHE_KEY = 'firebase.securetoken.certs';

    private const MAX_AUTH_AGE_SECONDS = 600;

    private const LEEWAY_SECONDS = 60;

    /** Returns the token's phone number. */
    public function verify(string $idToken): string
    {
        $keys = array_map(fn (string $cert): Key => new Key($cert, 'RS256'), $this->certificates());

        $previousLeeway = JWT::$leeway;
        JWT::$leeway = self::LEEWAY_SECONDS;

        try {
            $claims = JWT::decode($idToken, $keys);
        } catch (Throwable) {
            throw $this->invalidToken();
        } finally {
            JWT::$leeway = $previousLeeway;
        }

        $project = (string) config('services.firebase.project_id');
        $authTime = $claims->auth_time ?? null;
        $subject = $claims->sub ?? null;
        $phone = $claims->phone_number ?? null;
        $age = is_int($authTime) ? now()->getTimestamp() - $authTime : null;

        $valid = ($claims->aud ?? null) === $project
            && ($claims->iss ?? null) === "https://securetoken.google.com/{$project}"
            && isset($claims->exp)
            && is_string($subject) && $subject !== ''
            && $age !== null && $age <= self::MAX_AUTH_AGE_SECONDS && $age >= -self::LEEWAY_SECONDS
            && is_string($phone) && $phone !== '';

        if (! $valid) {
            throw $this->invalidToken();
        }

        return $phone;
    }

    /**
     * Google's signing certificates by key id, cached as long as Google allows.
     *
     * @return array<string, string>
     */
    private function certificates(): array
    {
        $cached = Cache::get(self::CACHE_KEY);

        if (is_array($cached)) {
            return $cached;
        }

        try {
            $response = Http::timeout(10)->get(self::CERTS_URL);
        } catch (Throwable) {
            throw $this->unavailable();
        }

        $certificates = $response->successful() ? $response->json() : null;

        if (! is_array($certificates) || $certificates === []) {
            throw $this->unavailable();
        }

        $ttl = preg_match('/max-age=(\d+)/', (string) $response->header('Cache-Control'), $matches) === 1
            ? (int) $matches[1]
            : 3600;

        Cache::put(self::CACHE_KEY, $certificates, $ttl);

        return $certificates;
    }

    private function invalidToken(): BusinessException
    {
        return new BusinessException(
            'Phone verification failed. Request a new code and try again.',
            errorCode: 'firebase_token_invalid',
        );
    }

    private function unavailable(): BusinessException
    {
        return new BusinessException(
            'Phone verification is not available right now.',
            Response::HTTP_SERVICE_UNAVAILABLE,
            errorCode: 'phone_verification_unavailable',
        );
    }
}
