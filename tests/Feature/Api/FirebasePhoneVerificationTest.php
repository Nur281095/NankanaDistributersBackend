<?php

use App\Models\Setting;
use App\Models\User;
use Database\Seeders\SettingsSeeder;
use Firebase\JWT\JWT;
use Illuminate\Support\Facades\Http;

beforeEach(function (): void {
    $this->seed(SettingsSeeder::class);
    config(['services.firebase.project_id' => 'test-project']);

    [$this->privateKey, $certificate] = fakeFirebaseKey();

    Http::preventStrayRequests();
    Http::fake([
        'www.googleapis.com/*' => Http::response(['test-kid' => $certificate], 200, [
            'Cache-Control' => 'public, max-age=3600',
        ]),
    ]);
});

/** @return array{0: string, 1: string} private key and self-signed certificate */
function fakeFirebaseKey(): array
{
    $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    $csr = openssl_csr_new(['commonName' => 'test'], $key, ['digest_alg' => 'sha256']);
    openssl_x509_export(openssl_csr_sign($csr, null, $key, 1, ['digest_alg' => 'sha256']), $certificate);
    openssl_pkey_export($key, $privateKey);

    return [$privateKey, $certificate];
}

function firebaseToken(string $privateKey, array $overrides = []): string
{
    $now = now()->getTimestamp();

    return JWT::encode(array_merge([
        'aud' => 'test-project',
        'iss' => 'https://securetoken.google.com/test-project',
        'sub' => 'firebase-uid',
        'iat' => $now,
        'exp' => $now + 3600,
        'auth_time' => $now,
        'phone_number' => '+923001234567',
    ], $overrides), $privateKey, 'RS256', 'test-kid');
}

function sendFirebaseToken(User $user, string $token)
{
    app('auth')->forgetGuards();

    return test()->postJson('/api/v1/auth/phone-verification/firebase', ['id_token' => $token], authApiHeaders($user));
}

it('verifies the phone from a valid token', function (): void {
    $user = User::factory()->create(['phone' => '03001234567']);

    sendFirebaseToken($user, firebaseToken($this->privateKey))
        ->assertOk()
        ->assertJsonPath('data.verified', true);
    sendFirebaseToken($user, firebaseToken($this->privateKey))->assertOk();

    expect($user->fresh()->phone_verified_method)->toBe('firebase')
        ->and($user->fresh()->phone_verified_at)->not->toBeNull();
    Http::assertSentCount(1);
});

it('rejects a bad token', function (array $overrides): void {
    $user = User::factory()->create(['phone' => '03001234567']);

    sendFirebaseToken($user, firebaseToken($this->privateKey, $overrides))
        ->assertStatus(422)
        ->assertJsonPath('code', 'firebase_token_invalid');

    expect($user->fresh()->phone_verified_at)->toBeNull();
})->with([
    'other project' => [['aud' => 'other']],
    'other issuer' => [['iss' => 'https://securetoken.google.com/other']],
    'expired' => [['exp' => 1]],
    'empty subject' => [['sub' => '']],
    'old sign-in' => [['auth_time' => 1]],
    'no phone' => [['phone_number' => null]],
]);

it('rejects a token signed with another key', function (): void {
    $user = User::factory()->create(['phone' => '03001234567']);
    [$otherKey] = fakeFirebaseKey();

    sendFirebaseToken($user, firebaseToken($otherKey))->assertStatus(422);

    expect($user->fresh()->phone_verified_at)->toBeNull();
});

it('rejects a different phone number', function (): void {
    $user = User::factory()->create(['phone' => '03007654321']);

    sendFirebaseToken($user, firebaseToken($this->privateKey))
        ->assertStatus(422)
        ->assertJsonPath('code', 'phone_mismatch');

    expect($user->fresh()->phone_verified_at)->toBeNull();
});

it('blocks unverified users from user routes only when required', function (): void {
    $user = User::factory()->create(['phone' => '03001234567']);
    $headers = authApiHeaders($user);

    $this->getJson('/api/v1/orders', $headers)->assertOk();

    Setting::query()->where('key', 'phone_verification_required')->update(['value' => '1']);

    foreach (['/api/v1/orders', '/api/v1/cart', '/api/v1/home'] as $url) {
        app('auth')->forgetGuards();
        $this->getJson($url, $headers)
            ->assertForbidden()
            ->assertJsonPath('code', 'phone_verification_required');
    }

    foreach (['/api/v1/auth/profile', '/api/v1/auth/phone-verification', '/api/v1/settings'] as $url) {
        app('auth')->forgetGuards();
        $this->getJson($url, $headers)->assertOk();
    }

    sendFirebaseToken($user, firebaseToken($this->privateKey))->assertOk();
    app('auth')->forgetGuards();
    $this->getJson('/api/v1/orders', $headers)->assertOk();
});

it('leaves guests unchanged when required', function (): void {
    Setting::query()->where('key', 'phone_verification_required')->update(['value' => '1']);

    $this->getJson('/api/v1/home')->assertOk();
});
