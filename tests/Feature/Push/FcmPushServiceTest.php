<?php

use App\Enums\DevicePlatform;
use App\Enums\NotificationType;
use App\Enums\TokenStatus;
use App\Exceptions\RetryableFcmException;
use App\Jobs\SendPushNotificationJob;
use App\Jobs\SendPushToDeviceJob;
use App\Models\AppNotification;
use App\Models\DeviceToken;
use App\Models\PushDelivery;
use App\Models\User;
use App\Services\FcmPushService;
use App\Services\NotificationService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

const OAUTH_ENDPOINT = 'https://oauth2.googleapis.com/token';
const PUSH_ENDPOINT = 'https://fcm.googleapis.com/v1/projects/fcm-test-project/messages:send';
const ANDROID_FID = 'c123456789abcdefghijkL';

beforeEach(function (): void {
    $path = tempnam(sys_get_temp_dir(), 'fcm-test-');
    openssl_pkey_export(openssl_pkey_new(['private_key_bits' => 2048]), $key);
    file_put_contents($path, json_encode([
        'type' => 'service_account',
        'project_id' => 'fcm-test-project',
        'client_email' => 'fcm-sender@fcm-test-project.iam.gserviceaccount.com',
        'private_key' => $key,
    ], JSON_THROW_ON_ERROR));
    $this->fcmCredentialPath = $path;

    config([
        'services.fcm.enabled' => true,
        'services.fcm.project_id' => 'fcm-test-project',
        'services.fcm.credentials_path' => $path,
    ]);

    Http::preventStrayRequests();
});

afterEach(function (): void {
    unlink($this->fcmCredentialPath);
});

function fcmTestDevice(User $user, string $target = ANDROID_FID, TokenStatus $status = TokenStatus::Active): DeviceToken
{
    return $user->deviceTokens()->create([
        'device_token' => $target,
        'platform' => DevicePlatform::Android,
        'status' => $status,
    ]);
}

function fcmTestNotification(User $user): AppNotification
{
    return AppNotification::query()->create([
        'user_id' => $user->id,
        'title' => 'Order update',
        'message' => 'Your order has been packed.',
        'type' => NotificationType::Order,
        'reference_type' => 'order',
        'reference_id' => 15,
    ]);
}

it('authenticates with OAuth and sends FIDs and existing tokens using HTTP v1', function (): void {
    Http::fake([
        OAUTH_ENDPOINT => Http::response(['access_token' => 'google-access', 'expires_in' => 3600]),
        PUSH_ENDPOINT => Http::response(['name' => 'projects/fcm-test-project/messages/example']),
    ]);

    $user = User::factory()->create();
    fcmTestDevice($user);
    fcmTestDevice($user, 'previous-registration-token');
    fcmTestDevice($user, 'install_placeholder');
    fcmTestDevice($user, 'inactive-registration-token', TokenStatus::Inactive);
    fcmTestDevice(User::factory()->create(), 'different-account-token');

    $count = app(FcmPushService::class)->sendToUser($user, 'Order update', 'Packed.', [
        'reference_id' => 15,
        'reference_type' => 'order',
    ]);

    expect($count)->toBe(2);
    Http::assertSentCount(3);
    Http::assertSent(fn (Request $request): bool => $request->url() === PUSH_ENDPOINT
        && $request->hasHeader('Authorization', 'Bearer google-access')
        && ($request['message']['fid'] ?? null) === ANDROID_FID
        && $request['message']['notification']['title'] === 'Order update'
        && $request['message']['data']['reference_id'] === '15');
    Http::assertSent(fn (Request $request): bool => $request->url() === PUSH_ENDPOINT
        && ($request['message']['token'] ?? null) === 'previous-registration-token');
    Http::assertSent(function (Request $request): bool {
        if ($request->url() !== OAUTH_ENDPOINT) {
            return false;
        }

        parse_str($request->body(), $form);
        $claims = json_decode(base64_decode(strtr(explode('.', $form['assertion'])[1], '-_', '+/')), true);

        return $form['grant_type'] === 'urn:ietf:params:oauth:grant-type:jwt-bearer'
            && $claims['scope'] === 'https://www.googleapis.com/auth/firebase.messaging'
            && $claims['aud'] === OAUTH_ENDPOINT;
    });
});

it('refreshes a rejected bearer token once', function (): void {
    Http::fake([
        OAUTH_ENDPOINT => Http::sequence()
            ->push(['access_token' => 'expired-token', 'expires_in' => 3600])
            ->push(['access_token' => 'fresh-token', 'expires_in' => 3600]),
        PUSH_ENDPOINT => Http::sequence()
            ->push(['error' => ['status' => 'UNAUTHENTICATED']], 401)
            ->push(['name' => 'projects/fcm-test-project/messages/example']),
    ]);

    expect(app(FcmPushService::class)->sendToToken(ANDROID_FID, 'Test', 'Body'))->toBeTrue();
    Http::assertSentCount(4);
    Http::assertSent(fn (Request $request): bool => $request->url() === PUSH_ENDPOINT
        && $request->hasHeader('Authorization', 'Bearer fresh-token'));
});

it('deactivates unregistered devices and preserves devices when the message is malformed', function (): void {
    Http::fake([
        OAUTH_ENDPOINT => Http::response(['access_token' => 'google-access', 'expires_in' => 3600]),
        PUSH_ENDPOINT => Http::sequence()
            ->push(['error' => ['details' => [[
                '@type' => 'type.googleapis.com/google.firebase.fcm.v1.FcmError',
                'errorCode' => 'UNREGISTERED',
            ]]]], 404)
            ->push(['error' => ['status' => 'INVALID_ARGUMENT']], 400),
    ]);

    $user = User::factory()->create();
    $expired = fcmTestDevice($user);
    $valid = fcmTestDevice($user, 'previous-registration-token');
    $fcm = app(FcmPushService::class);

    expect($fcm->sendToDevice($expired, 'Test', 'Body'))->toBeFalse()
        ->and($fcm->sendToDevice($valid, 'Test', 'Body'))->toBeFalse()
        ->and($expired->fresh()->status)->toBe(TokenStatus::Inactive)
        ->and($valid->fresh()->status)->toBe(TokenStatus::Active);
});

it('skips delivery when fcm is disabled', function (): void {
    config(['services.fcm.enabled' => false]);
    Http::fake();
    $user = User::factory()->create();
    fcmTestDevice($user);

    expect(app(FcmPushService::class)->sendToUser($user, 'Test', 'Body'))->toBe(0);
    Http::assertNothingSent();
});

it('honors rate limits and deduplicates successful device sends across retries', function (): void {
    Http::fake([
        OAUTH_ENDPOINT => Http::response(['access_token' => 'google-access', 'expires_in' => 3600]),
        PUSH_ENDPOINT => Http::sequence()
            ->push(['name' => 'projects/fcm-test-project/messages/first'])
            ->push(['error' => ['status' => 'RESOURCE_EXHAUSTED']], 429, ['Retry-After' => '135'])
            ->push(['name' => 'projects/fcm-test-project/messages/second']),
    ]);
    $user = User::factory()->create();
    $notification = fcmTestNotification($user);
    $first = fcmTestDevice($user);
    $second = fcmTestDevice($user, 'second-device-registration-token');
    $fcm = app(FcmPushService::class);
    $firstJob = new SendPushToDeviceJob($user->id, $first->id, 'Title', 'Body', [], $notification->id);
    $secondJob = new SendPushToDeviceJob($user->id, $second->id, 'Title', 'Body', [], $notification->id);

    $firstJob->handle($fcm);
    try {
        $secondJob->handle($fcm);
        $this->fail('FCM quota failure must retry.');
    } catch (RetryableFcmException $exception) {
        expect($exception->retryAfter)->toBe(135);
    }

    $firstJob->handle($fcm);
    $secondJob->handle($fcm);
    $secondJob->handle($fcm);

    expect(PushDelivery::query()->where('status', PushDelivery::SENT)->count())->toBe(2);
    Http::assertSentCount(4);
});

it('does not send queued notifications after a device changes owner', function (): void {
    Http::fake();
    $user = User::factory()->create();
    $notification = fcmTestNotification($user);
    $device = fcmTestDevice($user);
    $job = new SendPushToDeviceJob($user->id, $device->id, 'Private order', 'Updated', [], $notification->id);
    $device->update(['user_id' => User::factory()->create()->id]);

    $job->handle(app(FcmPushService::class));

    Http::assertNothingSent();
});

it('fans out inbox notifications with a stable push ID and no placeholder registration', function (): void {
    Queue::fake();
    $user = User::factory()->create();
    $device = fcmTestDevice($user);
    fcmTestDevice($user, 'install_placeholder');

    $notification = app(NotificationService::class)->createForUser(
        user: $user,
        title: 'Order update',
        message: 'Your order has been packed.',
        type: NotificationType::Order,
        data: ['order_id' => 9],
        referenceType: 'order',
        referenceId: 9,
    );

    Queue::assertPushed(SendPushNotificationJob::class, 1);
    Queue::pushed(SendPushNotificationJob::class)->sole()->handle(app(FcmPushService::class));

    Queue::assertPushed(SendPushToDeviceJob::class, 1);
    Queue::assertPushed(SendPushToDeviceJob::class, fn (SendPushToDeviceJob $job): bool => $job->deviceId === $device->id
        && $job->userId === $user->id
        && $job->title === 'Order update'
        && $job->body === 'Your order has been packed.'
        && $job->data['notification_id'] === $notification->id
        && $job->data['recipient_user_id'] === $user->id
        && $job->data['type'] === NotificationType::Order->value
        && $job->data['reference_id'] === 9);
});

it('sends the recipient unread count as the Android notification count only when above zero', function (): void {
    Http::fake([
        OAUTH_ENDPOINT => Http::response(['access_token' => 'google-access', 'expires_in' => 3600]),
        PUSH_ENDPOINT => Http::response(['name' => 'projects/fcm-test-project/messages/example']),
    ]);

    $user = User::factory()->create();
    $device = fcmTestDevice($user);
    $notification = fcmTestNotification($user);
    fcmTestNotification($user);
    fcmTestNotification($user)->update(['is_read' => true]);
    fcmTestNotification(User::factory()->create());
    $caughtUp = fcmTestDevice(User::factory()->create(), 'caught-up-registration-token');
    $fcm = app(FcmPushService::class);

    $fcm->sendToDevice($device, 'Order update', 'Packed.', [
        'notification_id' => $notification->id,
        'type' => NotificationType::Order->value,
    ]);
    $fcm->sendToDevice($caughtUp, 'Test', 'Body');
    $fcm->sendToToken('unregistered-registration-token', 'Test', 'Body');

    Http::assertSent(fn (Request $request): bool => $request->url() === PUSH_ENDPOINT
        && ($request['message']['fid'] ?? null) === ANDROID_FID
        && $request['message']['android']['notification'] === [
            'tag' => 'notification-'.$notification->id,
            'channel_id' => 'order_updates',
            'notification_count' => 2,
        ]);
    foreach (['caught-up-registration-token', 'unregistered-registration-token'] as $target) {
        Http::assertSent(fn (Request $request): bool => $request->url() === PUSH_ENDPOINT
            && ($request['message']['token'] ?? null) === $target
            && ! isset($request['message']['android']['notification']['notification_count']));
    }
});
