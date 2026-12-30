<?php

use App\Models\Setting;
use App\Models\User;
use Database\Seeders\DemoCatalogSeeder;
use Database\Seeders\SettingsSeeder;
use Illuminate\Support\Facades\Queue;

beforeEach(function (): void {
    Queue::fake();
    $this->seed([SettingsSeeder::class, DemoCatalogSeeder::class]);
    gateSetting('shop_verification_required', '1');
});

function gateSetting(string $key, string $value): void
{
    Setting::query()->where('key', $key)->firstOrFail()->update(['value' => $value]);
}

function gateHeaders(string $status = 'unverified', string $accountType = 'shop'): array
{
    $user = User::factory()->create();
    $user->forceFill(['account_type' => $accountType, 'shop_verification_status' => $status])->save();

    return authApiHeaders($user);
}

it('blocks shops that are not verified', function (string $status): void {
    $headers = gateHeaders($status);

    foreach (['/api/v1/cart', '/api/v1/orders', '/api/v1/home', '/api/v1/addresses'] as $url) {
        $this->getJson($url, $headers)->assertForbidden()->assertJsonPath('code', 'shop_verification_required');
    }
})->with(['unverified', 'pending', 'rejected', 'revoked']);

it('lets verified shops and customers through', function (string $status, string $accountType): void {
    $this->getJson('/api/v1/cart', gateHeaders($status, $accountType))->assertOk();
})->with([
    ['verified', 'shop'],
    ['unverified', 'customer'],
    ['rejected', 'customer'],
]);

it('leaves guests alone', function (): void {
    $this->getJson('/api/v1/home')->assertOk();
});

it('does nothing when the setting is off', function (): void {
    gateSetting('shop_verification_required', '0');

    $this->getJson('/api/v1/cart', gateHeaders())->assertOk();
});

it('keeps the exempt routes open', function (): void {
    $headers = gateHeaders();

    // Empty bodies may fail validation; that still proves the gate let them through.
    foreach ([
        ['GET', 'auth/profile'],
        ['PATCH', 'auth/profile'],
        ['GET', 'auth/phone-verification'],
        ['GET', 'shop-verification'],
        ['POST', 'shop-verification'],
        ['GET', 'settings'],
        ['POST', 'devices/token'],
        ['DELETE', 'devices/token'],
        ['GET', 'webhooks/whatsapp'],
        ['POST', 'payments/callback/jazzcash'],
    ] as [$method, $uri]) {
        $response = $this->json($method, "/api/v1/{$uri}", [], $headers);

        expect($response->json('code'))->not->toBe('shop_verification_required', "{$method} {$uri}");
    }

    $this->postJson('/api/v1/auth/logout', [], $headers)->assertOk();
});

it('lets an unverified shop delete its account', function (): void {
    $this->deleteJson('/api/v1/auth/account', [], gateHeaders())->assertOk();
});

it('asks for phone verification first', function (): void {
    gateSetting('phone_verification_required', '1');

    $this->getJson('/api/v1/cart', gateHeaders())
        ->assertForbidden()
        ->assertJsonPath('code', 'phone_verification_required');
});
