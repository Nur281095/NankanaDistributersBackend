<?php

use App\Enums\PaymentMethod;
use App\Models\Order;
use App\Models\PhoneVerification;
use App\Models\Product;
use App\Models\Setting;
use App\Models\User;
use Database\Seeders\DemoCatalogSeeder;
use Database\Seeders\SettingsSeeder;
use Illuminate\Support\Facades\Queue;

beforeEach(function (): void {
    Queue::fake();
    $this->seed([SettingsSeeder::class, DemoCatalogSeeder::class]);
    config([
        'services.whatsapp.business_number' => '923331112222',
        'services.whatsapp.verify_token' => 'verify-me',
        'services.whatsapp.app_secret' => 'test-secret',
    ]);
});

function phoneUser(): User
{
    return User::factory()->create(['phone' => '03001234567']);
}

function requestPhoneCode(array $headers): string
{
    $url = test()->postJson('/api/v1/auth/phone-verification', [], $headers)
        ->assertCreated()
        ->json('data.wa_url');

    expect($url)->toStartWith('https://wa.me/923331112222?text=VERIFY%20');

    return substr($url, -6);
}

function sendWhatsapp(string $code, ?string $from = '923001234567', string $secret = 'test-secret')
{
    $message = ['type' => 'text', 'text' => ['body' => "VERIFY {$code}"]];

    if ($from !== null) {
        $message['from'] = $from;
    }

    $body = json_encode(['entry' => [['changes' => [['value' => ['messages' => [$message]]]]]]]);

    return test()->call('POST', '/api/v1/webhooks/whatsapp', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, $secret),
    ], $body);
}

function phoneStatus(array $headers)
{
    // The guard keeps the user from the previous request.
    app('auth')->forgetGuards();

    return test()->getJson('/api/v1/auth/phone-verification', $headers)->assertOk();
}

function placePhoneOrder(array $headers)
{
    $productId = Product::query()->where('sku_code', 'NIDO-400G')->firstOrFail()->id;
    Product::query()->whereKey($productId)->update(['customer_price' => 10000]);

    test()->postJson('/api/v1/cart/items', ['product_id' => $productId, 'quantity' => 1], $headers)
        ->assertCreated();

    return test()->postJson('/api/v1/checkout/place-order', [
        'payment_method' => PaymentMethod::Cod->value,
        'name' => 'Ali Khan',
        'phone' => '03001234567',
        'address' => 'Shop 3, Main Bazaar',
        'city' => 'Lahore',
    ], $headers);
}

it('verifies the phone from a matching WhatsApp message', function (): void {
    $user = phoneUser();
    $headers = authApiHeaders($user);
    $code = requestPhoneCode($headers);

    expect(PhoneVerification::query()->value('code_hash'))->not->toContain($code);

    sendWhatsapp($code)->assertOk();

    expect($user->fresh()->phone_verified_method)->toBe('whatsapp');
    phoneStatus($headers)
        ->assertJsonPath('data.verified', true)
        ->assertJsonPath('data.failure_reason', null);
});

it('does not verify a wrong or missing sender', function (?string $from, string $reason): void {
    $user = phoneUser();
    $headers = authApiHeaders($user);

    sendWhatsapp(requestPhoneCode($headers), $from)->assertOk();

    expect($user->fresh()->phone_verified_at)->toBeNull();
    phoneStatus($headers)->assertJsonPath('data.failure_reason', $reason);
})->with([
    ['923009999999', 'sender_mismatch'],
    [null, 'sender_missing'],
]);

it('does not verify an expired code', function (): void {
    $user = phoneUser();
    $headers = authApiHeaders($user);
    $code = requestPhoneCode($headers);

    $this->travel(11)->minutes();
    sendWhatsapp($code)->assertOk();

    expect($user->fresh()->phone_verified_at)->toBeNull();
    phoneStatus($headers)->assertJsonPath('data.failure_reason', 'expired');
});

it('invalidates the older code when a new one is issued', function (): void {
    $user = phoneUser();
    $headers = authApiHeaders($user);
    $old = requestPhoneCode($headers);
    requestPhoneCode($headers);

    sendWhatsapp($old)->assertOk();

    expect($user->fresh()->phone_verified_at)->toBeNull();
});

it('ignores a reused code', function (): void {
    $user = phoneUser();
    $code = requestPhoneCode(authApiHeaders($user));
    sendWhatsapp($code)->assertOk();
    $verifiedAt = $user->fresh()->phone_verified_at;

    $this->travel(1)->minutes();
    sendWhatsapp($code)->assertOk();
    sendWhatsapp($code, '923009999999')->assertOk();

    expect($user->fresh()->phone_verified_at->equalTo($verifiedAt))->toBeTrue()
        ->and(PhoneVerification::query()->value('failure_reason'))->toBeNull();
});

it('rejects a bad signature or an empty secret', function (): void {
    $user = phoneUser();
    $code = requestPhoneCode(authApiHeaders($user));

    sendWhatsapp($code, secret: 'wrong')->assertForbidden();
    config(['services.whatsapp.app_secret' => '']);
    sendWhatsapp($code, secret: '')->assertForbidden();

    expect($user->fresh()->phone_verified_at)->toBeNull();
});

it('answers the webhook subscription challenge', function (): void {
    $url = '/api/v1/webhooks/whatsapp?hub.mode=subscribe&hub.challenge=12345&hub.verify_token=';

    $response = $this->get($url.'verify-me')->assertOk();
    expect($response->getContent())->toBe('12345');

    $this->get($url.'wrong')->assertForbidden();
});

it('clears verification when the phone changes', function (): void {
    $user = phoneUser();
    $user->forceFill(['phone_verified_at' => now(), 'phone_verified_method' => 'admin'])->save();

    $user->update(['phone' => '03007654321']);

    expect($user->fresh()->phone_verified_at)->toBeNull()
        ->and($user->fresh()->phone_verified_method)->toBeNull();
});

it('blocks unverified users and allows verified ones when required', function (): void {
    Setting::query()->where('key', 'phone_verification_required')->update(['value' => '1']);
    $user = phoneUser();
    $headers = authApiHeaders($user);

    test()->postJson('/api/v1/checkout/place-order', [
        'payment_method' => PaymentMethod::Cod->value,
        'name' => 'Ali Khan',
        'phone' => '03001234567',
        'address' => 'Shop 3, Main Bazaar',
        'city' => 'Lahore',
    ], $headers)
        ->assertForbidden()
        ->assertJsonPath('code', 'phone_verification_required');
    expect(Order::query()->count())->toBe(0);

    sendWhatsapp(requestPhoneCode($headers))->assertOk();
    app('auth')->forgetGuards();

    placePhoneOrder($headers)->assertCreated();
});

it('does not require verification when the switch is off', function (): void {
    placePhoneOrder(authApiHeaders(phoneUser()))->assertCreated();
});
