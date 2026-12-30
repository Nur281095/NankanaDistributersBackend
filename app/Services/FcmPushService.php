<?php

namespace App\Services;

use App\Enums\NotificationType;
use App\Enums\TokenStatus;
use App\Exceptions\RetryableFcmException;
use App\Models\DeviceToken;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

class FcmPushService
{
    public function __construct(
        private readonly FcmAccessToken $accessToken,
        private readonly NotificationService $notifications,
    ) {}

    /** @param array<string, mixed> $data */
    public function sendToUser(User $user, string $title, string $body, array $data = []): int
    {
        if (! $this->isEnabled()) {
            return 0;
        }

        $sentCount = 0;
        foreach ($user->deviceTokens()->where('status', TokenStatus::Active)->lazyById() as $device) {
            if ($this->sendToDevice($device, $title, $body, $data)) {
                $sentCount++;
            }
        }

        return $sentCount;
    }

    /** @param array<string, mixed> $data */
    public function sendToDevice(DeviceToken $device, string $title, string $body, array $data = []): bool
    {
        return $this->send($device->device_token, $title, $body, $data, $device);
    }

    /** @param array<string, mixed> $data */
    public function sendToToken(string $deviceToken, string $title, string $body, array $data = []): bool
    {
        if (! $this->isEnabled()) {
            return false;
        }

        $device = DeviceToken::query()->where('device_token', $deviceToken)->first();

        return $this->send($deviceToken, $title, $body, $data, $device);
    }

    public function isEnabled(): bool
    {
        return (bool) config('services.fcm.enabled');
    }

    /** @param array<string, mixed> $data */
    private function send(string $target, string $title, string $body, array $data, ?DeviceToken $device): bool
    {
        if (! $this->isEnabled() || $target === '' || str_starts_with($target, 'install_')) {
            return false;
        }

        $projectId = config('services.fcm.project_id');
        if (! is_string($projectId) || ! preg_match('/\A[a-z][a-z0-9-]{4,28}[a-z0-9]\z/', $projectId)) {
            throw new RuntimeException('FCM requires a valid Firebase project ID.');
        }

        $url = "https://fcm.googleapis.com/v1/projects/{$projectId}/messages:send";
        $destination = preg_match('/\A[A-Za-z0-9_-]{22}\z/', $target) ? 'fid' : 'token';
        $message = [
            $destination => $target,
            'notification' => ['title' => $title, 'body' => $body],
            'android' => ['ttl' => '900s'],
        ];
        $normalizedData = $this->normalizeData($data);
        if ($normalizedData !== []) {
            $message['data'] = $normalizedData;
        }
        if (ctype_digit($normalizedData['notification_id'] ?? '')) {
            $message['android']['notification']['tag'] = 'notification-'.$normalizedData['notification_id'];
        }
        $channel = match ($normalizedData['type'] ?? null) {
            NotificationType::Order->value => 'order_updates',
            NotificationType::Offer->value => 'offers',
            default => null,
        };
        if ($channel !== null) {
            $message['android']['notification']['channel_id'] = $channel;
        }
        $recipient = $device?->user()->first();
        $unreadCount = $recipient === null ? 0 : $this->notifications->unreadCountForUser($recipient);
        if ($unreadCount > 0) {
            $message['android']['notification']['notification_count'] = $unreadCount;
        }

        $token = $this->accessToken->get($projectId);
        if ($device !== null && ! $this->currentDevice($device)->exists()) {
            return false;
        }

        $response = $this->post($url, $token, $message);
        if ($response->status() === 401 && $this->errorCode($response) !== 'THIRD_PARTY_AUTH_ERROR') {
            $token = $this->accessToken->get($projectId, rejectedToken: $token);
            if ($device !== null && ! $this->currentDevice($device)->exists()) {
                return false;
            }
            $response = $this->post($url, $token, $message);
        }

        if ($response->successful() && is_string($response->json('name'))) {
            return true;
        }
        if ($response->status() === 429 || $response->serverError()) {
            throw RetryableFcmException::fromResponse($response);
        }

        $code = $this->errorCode($response);
        if ($code === 'UNREGISTERED' && $device !== null) {
            $this->currentDevice($device)->update(['status' => TokenStatus::Inactive]);
        }

        Log::warning('FCM rejected a push message.', [
            'http_status' => $response->status(),
            'fcm_code' => $code,
            'device_id' => $device?->id,
        ]);

        return false;
    }

    /** @param array<string, mixed> $message */
    private function post(string $url, string $accessToken, array $message): Response
    {
        try {
            return Http::withToken($accessToken)->connectTimeout(3)->timeout(8)->asJson()
                ->withOptions(['allow_redirects' => false])->post($url, ['message' => $message]);
        } catch (ConnectionException) {
            throw new RetryableFcmException('Could not connect to Firebase Cloud Messaging.');
        }
    }

    private function errorCode(Response $response): ?string
    {
        foreach ((array) $response->json('error.details', []) as $detail) {
            if (is_array($detail) && ($detail['@type'] ?? null) === 'type.googleapis.com/google.firebase.fcm.v1.FcmError') {
                return is_string($detail['errorCode'] ?? null) ? $detail['errorCode'] : null;
            }
        }

        return null;
    }

    /** @return Builder<DeviceToken> */
    private function currentDevice(DeviceToken $device): Builder
    {
        return DeviceToken::query()->whereKey($device->id)
            ->where('user_id', $device->user_id)
            ->where('device_token', $device->device_token)
            ->where('status', TokenStatus::Active);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, string>
     */
    private function normalizeData(array $data): array
    {
        $normalized = [];

        foreach ($data as $key => $value) {
            if (! is_string($key)) {
                continue;
            }

            if (is_scalar($value) || $value === null) {
                $normalized[$key] = (string) $value;

                continue;
            }

            $encoded = json_encode($value);
            $normalized[$key] = $encoded === false ? '' : $encoded;
        }

        return $normalized;
    }
}
