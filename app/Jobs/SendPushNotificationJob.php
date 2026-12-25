<?php

namespace App\Jobs;

use App\Enums\NotificationType;
use App\Enums\TokenStatus;
use App\Jobs\Concerns\UsesPushQueue;
use App\Models\AppNotification;
use App\Models\DeviceToken;
use App\Services\FcmPushService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class SendPushNotificationJob implements ShouldQueue
{
    use Queueable;
    use UsesPushQueue;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [30, 120];

    /** @param array<string, mixed> $data */
    public function __construct(
        public int $userId,
        public string $title,
        public string $body,
        public array $data = [],
        public ?int $notificationId = null,
    ) {
        $this->usePushQueue();
    }

    public function handle(FcmPushService $fcmPushService): void
    {
        if (! $fcmPushService->isEnabled()) {
            return;
        }

        if ($this->notificationId !== null) {
            $notification = AppNotification::query()->where('user_id', $this->userId)->find($this->notificationId);
            if ($notification === null || ($notification->data['push_sent'] ?? false) === true) {
                return;
            }
        }

        $data = $this->data;
        $data['recipient_user_id'] = $this->userId;
        if ($this->notificationId !== null) {
            $data['notification_id'] = $this->notificationId;
        }

        $body = ($data['type'] ?? null) === NotificationType::Payment->value
            ? 'Open the app to view your payment update.'
            : $this->body;

        $devices = DeviceToken::query()->where('user_id', $this->userId)
            ->where('status', TokenStatus::Active)->lazyById();

        foreach ($devices as $device) {
            if (str_starts_with($device->device_token, 'install_')) {
                continue;
            }

            SendPushToDeviceJob::dispatch(
                $this->userId,
                $device->id,
                $this->title,
                $body,
                $data,
                $this->notificationId,
            );
        }
    }
}
