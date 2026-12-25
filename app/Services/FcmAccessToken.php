<?php

namespace App\Services;

use App\Exceptions\RetryableFcmException;
use Google\Auth\Credentials\ServiceAccountCredentials;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;
use Throwable;

class FcmAccessToken
{
    private const SCOPE = 'https://www.googleapis.com/auth/firebase.messaging';

    public function get(string $projectId, ?string $rejectedToken = null): string
    {
        $path = config('services.fcm.credentials_path');
        if (! is_string($path) || ! str_starts_with($path, '/') || ! File::isReadable($path)) {
            throw new RuntimeException('FCM requires a readable absolute service-account credential path.');
        }

        try {
            $contents = File::get($path);
            $key = json_decode($contents, true, flags: JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            throw new RuntimeException('FCM service-account credentials could not be read.');
        }

        if (($key['type'] ?? null) !== 'service_account'
            || ($key['project_id'] ?? null) !== $projectId
            || ! is_string($key['client_email'] ?? null)
            || ! is_string($key['private_key'] ?? null)) {
            throw new RuntimeException('FCM service-account credentials do not match the configured project.');
        }

        $cacheKey = 'fcm:oauth:'.hash('sha256', $contents);
        $cached = Cache::get($cacheKey);
        if (is_string($cached) && $cached !== $rejectedToken) {
            return $cached;
        }

        try {
            return Cache::lock($cacheKey.':refresh', 25)->block(12, function () use ($cacheKey, $key, $rejectedToken): string {
                $cached = Cache::get($cacheKey);
                if (is_string($cached) && $cached !== $rejectedToken) {
                    return $cached;
                }

                $credentials = new ServiceAccountCredentials(self::SCOPE, [
                    'client_email' => $key['client_email'],
                    'private_key' => $key['private_key'],
                    'token_uri' => 'https://oauth2.googleapis.com/token',
                ]);

                try {
                    $payload = $credentials->fetchAuthToken($this->exchange(...));
                } catch (RetryableFcmException $exception) {
                    throw $exception;
                } catch (Throwable) {
                    throw new RuntimeException('Google OAuth could not authorize the FCM service account.');
                }

                $token = $payload['access_token'] ?? null;
                $expiresIn = (int) ($payload['expires_in'] ?? 0);
                if (! is_string($token) || $token === '' || $expiresIn <= 0) {
                    throw new RuntimeException('Google OAuth did not return a valid FCM access token.');
                }

                if ($expiresIn > 90) {
                    Cache::put($cacheKey, $token, $expiresIn - 90);
                }

                return $token;
            });
        } catch (LockTimeoutException) {
            throw new RetryableFcmException('Timed out waiting for the Firebase access token refresh.');
        }
    }

    private function exchange(RequestInterface $request): ResponseInterface
    {
        try {
            $response = Http::connectTimeout(3)
                ->timeout(8)
                ->withOptions(['allow_redirects' => false])
                ->withBody((string) $request->getBody(), 'application/x-www-form-urlencoded')
                ->post('https://oauth2.googleapis.com/token');
        } catch (ConnectionException) {
            throw new RetryableFcmException('Could not connect to Google OAuth.');
        }

        if ($response->status() === 429 || $response->serverError()) {
            throw RetryableFcmException::fromResponse($response);
        }

        if (! $response->successful()) {
            throw new RuntimeException('Google OAuth rejected the Firebase service account.');
        }

        return $response->toPsrResponse();
    }
}
