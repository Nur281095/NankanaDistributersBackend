<?php

use App\Enums\CatalogStatus;
use App\Enums\DevicePlatform;
use App\Enums\DiscountType;
use App\Enums\NotificationType;
use App\Enums\OfferTargetType;
use App\Enums\TokenStatus;
use App\Enums\UserStatus;
use App\Filament\Resources\OfferResource\Pages\CreateOffer;
use App\Jobs\AnnounceOfferJob;
use App\Jobs\SendAppNotificationJob;
use App\Jobs\SendPushToDeviceJob;
use App\Models\Admin;
use App\Models\AppNotification;
use App\Models\Offer;
use App\Models\Product;
use App\Models\PushDelivery;
use App\Models\User;
use App\Services\FcmPushService;
use App\Services\OfferService;
use Database\Seeders\AdminSeeder;
use Database\Seeders\DemoCatalogSeeder;
use Filament\Facades\Filament;
use Filament\Forms\Components\Repeater;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;

beforeEach(function (): void {
    $this->seed(DemoCatalogSeeder::class);
    $this->travelTo(Carbon::parse('2026-12-06 00:01:00', OfferService::TIMEZONE));
});

function announcementOffer(array $attributes = []): Offer
{
    $today = now(OfferService::TIMEZONE);

    return Offer::query()->create($attributes + [
        'title' => 'Wholesale promotion',
        'discount_type' => DiscountType::Percentage,
        'discount_value' => 10,
        'start_date' => $today->toDateString(),
        'end_date' => $today->copy()->addDay()->toDateString(),
        'status' => CatalogStatus::Active,
    ]);
}

function runOfferAnnouncement(Offer $offer): void
{
    app()->call([new AnnounceOfferJob($offer->id), 'handle']);
}

it('publishes an active offer once to opted-in active customers and never resends an edit', function (): void {
    Queue::fake();
    $buyer = User::factory()->create(['offer_notifications_opted_in_at' => now()->subMinute()]);
    User::factory()->create();
    User::factory()->create(['status' => UserStatus::Blocked, 'offer_notifications_opted_in_at' => now()]);
    $offer = announcementOffer();
    $product = Product::query()->where('sku_code', 'NIDO-400G')->firstOrFail();
    $offer->targets()->create(['target_type' => OfferTargetType::Product, 'target_id' => $product->id]);

    runOfferAnnouncement($offer);
    $offer->update(['title' => 'Edited offer title']);
    runOfferAnnouncement($offer);

    $message = AppNotification::query()->where('type', NotificationType::Offer)->sole();
    expect($message->user_id)->toBe($buyer->id)
        ->and($message->announced_offer_id)->toBe($offer->id)
        ->and($message->reference_id)->toBe($offer->id)
        ->and($message->data['event'])->toBe('offer_available')
        ->and($message->title)->toBe('Wholesale promotion')
        ->and($offer->fresh()->announced_at)->not->toBeNull();
    Queue::assertPushed(SendAppNotificationJob::class, 1);
});

it('schedules an offer when its start date arrives in Nankana and skips inactive or expired offers', function (): void {
    Queue::fake();
    $scheduled = announcementOffer(['start_date' => '2026-12-07', 'end_date' => '2026-12-07']);
    announcementOffer(['status' => CatalogStatus::Inactive]);
    announcementOffer(['start_date' => '2026-12-03', 'end_date' => '2026-12-05']);

    $this->artisan('offers:announce')->assertSuccessful();
    Queue::assertNothingPushed();

    $this->travelTo(Carbon::parse('2026-12-07 00:00:00', OfferService::TIMEZONE));
    $this->artisan('offers:announce')->assertSuccessful();
    Queue::assertPushed(AnnounceOfferJob::class, 1);
    Queue::assertPushed(AnnounceOfferJob::class, fn ($job) => $job->offerId === $scheduled->id);
    User::factory()->create(['offer_notifications_opted_in_at' => now()->subMinute()]);
    runOfferAnnouncement($scheduled);
    expect($scheduled->fresh()->announced_at)->not->toBeNull();
});

it('resumes batched announcements and excludes customers who opt in after publication starts', function (): void {
    Queue::fake();
    User::factory()->count(151)->create(['offer_notifications_opted_in_at' => now()->subMinute()]);
    $offer = announcementOffer();

    runOfferAnnouncement($offer);
    expect(AppNotification::query()->count())->toBe(150)
        ->and($offer->fresh()->announced_at)->toBeNull();
    Queue::assertPushed(AnnounceOfferJob::class, 1);

    $this->travel(5)->minutes();
    User::factory()->create(['offer_notifications_opted_in_at' => now()]);
    runOfferAnnouncement($offer);
    runOfferAnnouncement($offer);
    expect(AppNotification::query()->count())->toBe(151)
        ->and($offer->fresh()->announced_at)->not->toBeNull();
    Queue::assertPushed(SendAppNotificationJob::class, 151);
});

it('writes the database queue job and inbox entry in the same transaction', function (): void {
    config(['queue.default' => 'sync', 'services.fcm.queue_connection' => 'database']);
    User::factory()->create(['offer_notifications_opted_in_at' => now()->subMinute()]);
    $offer = announcementOffer();

    expect(fn () => DB::transaction(function () use ($offer): void {
        runOfferAnnouncement($offer);
        expect(DB::table('jobs')->count())->toBe(1);
        throw new RuntimeException('Roll back the first announcement');
    }))->toThrow(RuntimeException::class, 'Roll back the first announcement');

    expect(DB::table('jobs')->count())->toBe(0)
        ->and(AppNotification::query()->count())->toBe(0)
        ->and($offer->fresh()->announced_at)->toBeNull();

    runOfferAnnouncement($offer);
    expect(DB::table('jobs')->count())->toBe(1)
        ->and(DB::table('jobs')->sole()->queue)->toBe('push')
        ->and(AppNotification::query()->count())->toBe(1);
});

it('filters the live offer catalog by all three target types and returns an expired offer as unavailable', function (): void {
    $offer = announcementOffer();
    $selected = Product::query()->where('sku_code', 'NIDO-400G')->firstOrFail();
    $other = Product::query()->where('sku_code', 'PEPSI-1.5L')->firstOrFail();
    $offer->targets()->createMany([
        ['target_type' => OfferTargetType::Product, 'target_id' => $selected->id],
        ['target_type' => OfferTargetType::Brand, 'target_id' => $selected->brand_id],
        ['target_type' => OfferTargetType::Company, 'target_id' => $selected->company_id],
    ]);
    $this->getJson("/api/v1/offers/{$offer->id}")->assertOk()->assertJsonPath('data.title', $offer->title);
    $page = $this->getJson("/api/v1/offers/{$offer->id}/products?per_page=50")->assertOk();
    $ids = array_column($page->json('data'), 'id');
    expect(array_count_values($ids)[$selected->id])->toBe(1)->and($ids)->not->toContain($other->id);

    $selected->update(['status' => CatalogStatus::Inactive]);
    $page = $this->getJson("/api/v1/offers/{$offer->id}/products")->assertOk();
    expect(array_column($page->json('data'), 'id'))->not->toContain($selected->id);
    $this->travel(3)->days();
    $this->getJson("/api/v1/offers/{$offer->id}")->assertNotFound();
    $this->getJson("/api/v1/offers/{$offer->id}/products")->assertNotFound();
});

it('persists customer opt-in without resetting its date, then honors opt-out before a queued send', function (): void {
    Queue::fake();
    $this->getJson('/api/v1/notifications/preferences')->assertUnauthorized();
    $user = User::factory()->create();
    $headers = authApiHeaders($user);
    $this->getJson('/api/v1/notifications/preferences', $headers)->assertOk()->assertJsonPath('data.offer_notifications', false);
    $this->patchJson('/api/v1/notifications/preferences', ['offer_notifications' => true], $headers)
        ->assertOk()->assertJsonPath('data.offer_notifications', true);
    $initial = $user->fresh()->offer_notifications_opted_in_at;
    $this->travel(5)->minutes();
    $this->patchJson('/api/v1/notifications/preferences', ['offer_notifications' => true], $headers)->assertOk();
    expect($user->fresh()->offer_notifications_opted_in_at->equalTo($initial))->toBeTrue();

    $offer = announcementOffer();
    runOfferAnnouncement($offer);
    $device = $user->deviceTokens()->create([
        'device_token' => 'c123456789abcdefghijkL',
        'platform' => DevicePlatform::Android,
        'status' => TokenStatus::Active,
    ]);
    $notification = AppNotification::query()->where('announced_offer_id', $offer->id)->sole();
    $delivery = PushDelivery::query()->create([
        'app_notification_id' => $notification->id,
        'device_token_id' => $device->id,
        'status' => PushDelivery::PENDING,
    ]);
    $this->patchJson('/api/v1/notifications/preferences', ['offer_notifications' => false], $headers)
        ->assertOk()->assertJsonPath('data.offer_notifications', false);

    config(['services.fcm.enabled' => true]);
    Http::preventStrayRequests();
    Http::fake();
    (new SendPushToDeviceJob(
        $user->id, $device->id, $notification->title, $notification->message, $notification->data, $notification->id,
    ))->handle(app(FcmPushService::class));
    Http::assertNothingSent();
    expect($user->fresh()->offer_notifications_opted_in_at)->toBeNull()
        ->and($delivery->fresh()->status)->toBe(PushDelivery::SKIPPED);
});

it('saves targets with an immediate offer before queuing the announcement', function (): void {
    $this->seed(AdminSeeder::class);
    $this->actingAs(Admin::query()->firstOrFail(), 'admin');
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    Queue::fake();
    $product = Product::query()->firstOrFail();
    $undoFake = Repeater::fake();

    try {
        Livewire::test(CreateOffer::class)->fillForm([
            'title' => 'Targeted admin offer',
            'discount_type' => 'percentage',
            'discount_value' => 10,
            'start_date' => '2026-12-06',
            'end_date' => '2026-12-07',
            'status' => 'active',
            'targets' => [['target_type' => 'product', 'target_id' => $product->id]],
        ])->call('create')->assertHasNoFormErrors();
    } finally {
        $undoFake();
    }

    $offer = Offer::query()->where('title', 'Targeted admin offer')->sole();
    expect($offer->targets()->sole()->target_id)->toBe($product->id);
    Queue::assertPushed(AnnounceOfferJob::class, fn ($job) => $job->offerId === $offer->id && $job->afterCommit);
});
