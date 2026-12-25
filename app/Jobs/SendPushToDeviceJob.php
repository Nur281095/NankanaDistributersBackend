<?php

namespace App\Jobs;

use App\Enums\TokenStatus;
use App\Exceptions\RetryableFcmException;
use App\Jobs\Concerns\UsesPushQueue;
use App\Models\AppNotification;
use App\Models\DeviceToken;
use App\Models\PushDelivery;
use App\Services\FcmPushService;
use App\Services\OfferService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Throwable;

class SendPushToDeviceJob implements ShouldQueue
{
    use Queueable;
    use UsesPushQueue;

    public int $tries = 4;

    public int $timeout = 65;

    /** @var list<int> */
    public array $backoff = [60, 120, 300];

    /** @param array<string, mixed> $data */
    public function __construct(
        public int $userId,
        public int $deviceId,
        public string $title,
        public string $body,
        public array $data = [],
        public ?int $notificationId = null,
    ) {
        $this->usePushQueue();
    }

    /** @return list<WithoutOverlapping> */
    public function middleware(): array
    {
        return $this->notificationId === null ? [] : [
            (new WithoutOverlapping($this->notificationId.':'.$this->deviceId))
                ->releaseAfter(20)->expireAfter(85),
        ];
    }

    public function handle(FcmPushService $fcmPushService): void
    {
        if (! $fcmPushService->isEnabled()) {
            return;
        }

        if ($this->notificationId !== null && ! AppNotification::query()
            ->whereKey($this->notificationId)->where('user_id', $this->userId)->exists()) {
            return;
        }

        if (($this->data['event'] ?? null) === 'offer_available'
            && ! app(OfferService::class)->maySendAnnouncement($this->userId, (int) ($this->data['offer_id'] ?? 0))) {
            $this->closeUnsentDelivery(PushDelivery::SKIPPED);

            return;
        }

        $device = DeviceToken::query()->where('user_id', $this->userId)
            ->where('status', TokenStatus::Active)->find($this->deviceId);
        if ($device === null) {
            $this->closeUnsentDelivery(PushDelivery::FAILED);

            return;
        }

        $delivery = $this->notificationId === null ? null : $this->deliveryQuery()->firstOrCreate([
            'app_notification_id' => $this->notificationId,
            'device_token_id' => $this->deviceId,
        ], ['status' => PushDelivery::PENDING]);
        if ($delivery !== null && ! in_array($delivery->status, [PushDelivery::PENDING, PushDelivery::RETRY_EXHAUSTED], true)) {
            return;
        }

        try {
            $sent = $fcmPushService->sendToDevice($device, $this->title, $this->body, $this->data);
        } catch (RetryableFcmException $exception) {
            if ($this->job === null || $this->attempts() >= $this->tries) {
                throw $exception;
            }

            $delay = max($this->backoff[$this->attempts() - 1], $exception->retryAfter);
            $this->release($delay + random_int(0, 10));

            return;
        }

        $delivery?->update(['status' => $sent ? PushDelivery::SENT : PushDelivery::FAILED]);
    }

    public function failed(?Throwable $exception): void
    {
        $this->closeUnsentDelivery(PushDelivery::RETRY_EXHAUSTED);
    }

    private function closeUnsentDelivery(string $status): void
    {
        if ($this->notificationId !== null) {
            $this->deliveryQuery()->whereIn('status', [PushDelivery::PENDING, PushDelivery::RETRY_EXHAUSTED])
                ->update(['status' => $status]);
        }
    }

    /** @return Builder<PushDelivery> */
    private function deliveryQuery(): Builder
    {
        return PushDelivery::query()->where('app_notification_id', $this->notificationId)
            ->where('device_token_id', $this->deviceId);
    }
}
