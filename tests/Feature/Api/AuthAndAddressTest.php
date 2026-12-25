<?php

use App\Enums\UserStatus;
use App\Models\CustomerAddress;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

describe('Auth API', function (): void {
    it('registers a new customer', function (): void {
        $response = $this->postJson('/api/v1/auth/register', [
            'name' => 'Ali Khan',
            'phone' => '03001234567',
            'email' => 'ali@example.com',
            'password' => 'password1',
            'password_confirmation' => 'password1',
        ]);

        $response->assertCreated()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.user.phone', '03001234567')
            ->assertJsonPath('data.user.area', null)
            ->assertJsonPath('data.user.shop_name', null)
            ->assertJsonStructure([
                'success',
                'message',
                'data' => [
                    'token',
                    'token_type',
                    'user' => ['id', 'name', 'phone', 'email', 'area', 'shop_name'],
                ],
            ]);

        $this->assertDatabaseHas('users', [
            'phone' => '03001234567',
            'status' => UserStatus::Active->value,
        ]);
    });

    it('returns customer details consistently after registration and login', function (?string $shopName, ?string $expectedShopName): void {
        $registration = [
            'name' => 'Ali Khan',
            'phone' => '03001234567',
            'area' => 'guru-bazar',
            'password' => 'password1',
            'password_confirmation' => 'password1',
        ];

        if ($shopName !== null) {
            $registration['shop_name'] = $shopName;
        }

        $registered = $this->postJson('/api/v1/auth/register', $registration)
            ->assertCreated()
            ->assertJsonPath('data.user.area', 'guru-bazar')
            ->assertJsonPath('data.user.shop_name', $expectedShopName);

        $this->postJson('/api/v1/auth/logout', [], ['Authorization' => 'Bearer '.$registered->json('data.token')])
            ->assertOk();
        Auth::forgetGuards();

        $login = $this->postJson('/api/v1/auth/login', [
            'phone' => $registration['phone'],
            'password' => $registration['password'],
        ])->assertOk()
            ->assertJsonPath('data.user.area', 'guru-bazar')
            ->assertJsonPath('data.user.shop_name', $expectedShopName);

        $this->getJson('/api/v1/auth/profile', ['Authorization' => 'Bearer '.$login->json('data.token')])
            ->assertOk()
            ->assertJsonPath('data.area', 'guru-bazar')
            ->assertJsonPath('data.shop_name', $expectedShopName);
    })->with([
        'surrounding spaces' => ['  Ali & Sons  ', 'Ali & Sons'],
        'omitted shop name' => [null, null],
        'blank shop name' => ['   ', null],
    ]);

    it('accepts every area advertised by the signup settings', function (): void {
        $areas = $this->getJson('/api/v1/settings')->assertOk()->json('data.customer_areas');

        expect($areas)->toHaveCount(13);

        foreach ($areas as $index => $area) {
            $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.'.($index + 1)])
                ->postJson('/api/v1/auth/register', [
                    'name' => 'Signup area test',
                    'phone' => '0300123'.str_pad((string) $index, 4, '0', STR_PAD_LEFT),
                    'area' => $area['value'],
                    'password' => 'password1',
                    'password_confirmation' => 'password1',
                ])->assertCreated()->assertJsonPath('data.user.area', $area['value']);
        }
    });

    it('rejects invalid customer details at registration', function (): void {
        $this->postJson('/api/v1/auth/register', [
            'name' => 'Ali Khan',
            'phone' => '03001234567',
            'area' => 'unknown-area',
            'shop_name' => str_repeat('a', 151),
            'password' => 'password1',
            'password_confirmation' => 'password1',
        ])->assertUnprocessable()->assertJsonValidationErrors(['area', 'shop_name']);

        $this->assertDatabaseMissing('users', ['phone' => '03001234567']);
    });

    it('logs in with valid credentials', function (): void {
        $user = User::factory()->create([
            'phone' => '03007654321',
            'password' => Hash::make('password1'),
            'status' => UserStatus::Active,
        ]);

        $response = $this->postJson('/api/v1/auth/login', [
            'phone' => '03007654321',
            'password' => 'password1',
        ]);

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.user.id', $user->id)
            ->assertJsonStructure(['data' => ['token']]);
    });

    it('rejects login for a customer deleted from the admin panel', function (): void {
        $user = User::factory()->create([
            'phone' => '03003334444',
            'password' => Hash::make('password1'),
            'status' => UserStatus::Active,
        ]);

        $user->delete();

        $response = $this->postJson('/api/v1/auth/login', [
            'phone' => '03003334444',
            'password' => 'password1',
        ]);

        $response->assertForbidden()
            ->assertJsonPath('success', false)
            ->assertJsonPath(
                'message',
                'Your account is disabled. Please contact support or create a new account to use the app.',
            );
    });

    it('lets a deleted customer register a new account with the same phone', function (): void {
        $user = User::factory()->create([
            'phone' => '03005556666',
            'email' => 'old@example.com',
            'password' => Hash::make('password1'),
            'status' => UserStatus::Active,
        ]);

        $user->delete();

        $this->postJson('/api/v1/auth/register', [
            'name' => 'New Account',
            'phone' => '03005556666',
            'email' => 'old@example.com',
            'password' => 'password1',
            'password_confirmation' => 'password1',
        ])->assertCreated()
            ->assertJsonPath('data.user.name', 'New Account');
    });

    it('rejects login for blocked users', function (): void {
        User::factory()->create([
            'phone' => '03001112222',
            'password' => Hash::make('password1'),
            'status' => UserStatus::Blocked,
        ]);

        $response = $this->postJson('/api/v1/auth/login', [
            'phone' => '03001112222',
            'password' => 'password1',
        ]);

        $response->assertForbidden()
            ->assertJsonPath('success', false);
    });

    it('returns profile for authenticated users', function (): void {
        $user = User::factory()->create(['status' => UserStatus::Active]);

        $response = $this->getJson('/api/v1/auth/profile', authApiHeaders($user));

        $response->assertOk()
            ->assertJsonPath('data.id', $user->id);
    });

    it('updates profile', function (): void {
        $user = User::factory()->create([
            'name' => 'Old Name',
            'status' => UserStatus::Active,
        ]);

        $response = $this->patchJson('/api/v1/auth/profile', [
            'name' => 'New Name',
        ], authApiHeaders($user));

        $response->assertOk()
            ->assertJsonPath('data.name', 'New Name');

        $this->assertDatabaseHas('users', [
            'id' => $user->id,
            'name' => 'New Name',
        ]);
    });

    it('updates customer details independently and clears the optional shop name', function (?string $emptyShopName): void {
        $user = User::factory()->create([
            'status' => UserStatus::Active,
            'area' => 'guru-bazar',
            'shop_name' => 'Ali & Sons',
        ]);
        $headers = authApiHeaders($user);

        $this->patchJson('/api/v1/auth/profile', ['area' => 'railway-road'], $headers)
            ->assertOk()
            ->assertJsonPath('data.area', 'railway-road')
            ->assertJsonPath('data.shop_name', 'Ali & Sons');

        $this->putJson('/api/v1/auth/profile', ['shop_name' => $emptyShopName], $headers)
            ->assertOk()
            ->assertJsonPath('data.area', 'railway-road')
            ->assertJsonPath('data.shop_name', null);

        $this->assertDatabaseHas('users', [
            'id' => $user->id,
            'area' => 'railway-road',
            'shop_name' => null,
        ]);
    })->with([
        'null shop name' => [null],
        'blank shop name' => ['   '],
    ]);

    it('preserves the stored details when the profile update contains an invalid area or shop name', function (): void {
        $user = User::factory()->create([
            'status' => UserStatus::Active,
            'area' => 'main-bazar',
            'shop_name' => 'Ali & Sons',
        ]);
        $headers = authApiHeaders($user);

        $this->patchJson('/api/v1/auth/profile', [
            'area' => 'unknown-area',
            'shop_name' => str_repeat('a', 151),
        ], $headers)->assertUnprocessable()->assertJsonValidationErrors(['area', 'shop_name']);

        $this->patchJson('/api/v1/auth/profile', [
            'area' => null,
            'shop_name' => 'Should not be saved',
        ], $headers)->assertUnprocessable()->assertJsonValidationErrors('area');

        $this->assertDatabaseHas('users', [
            'id' => $user->id,
            'area' => 'main-bazar',
            'shop_name' => 'Ali & Sons',
        ]);
    });

    it('uploads and replaces a private profile photo using the mobile save request', function (): void {
        $disk = Storage::fake('local');
        $user = User::factory()->create(['status' => UserStatus::Active, 'email' => 'before@example.com']);
        $headers = authApiHeaders($user);
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+cXJ0AAAAASUVORK5CYII=');
        $firstPhoto = UploadedFile::fake()->createWithContent('photo.png', $png);

        $this->post('/api/v1/auth/profile', [
            '_method' => 'PATCH',
            'name' => 'Updated Name',
            'email' => '',
            'area' => 'housing-colony',
            'shop_name' => '  Ali & Sons  ',
            'photo' => $firstPhoto,
        ], $headers)->assertOk()
            ->assertJsonPath('data.name', 'Updated Name')
            ->assertJsonPath('data.email', null)
            ->assertJsonPath('data.area', 'housing-colony')
            ->assertJsonPath('data.shop_name', 'Ali & Sons')
            ->assertJsonPath('data.profile_photo', $firstPhoto->hashName());

        $oldPath = $user->fresh()->profile_photo_path;
        $oldUrl = '/api/v1/auth/profile/photo/'.basename($oldPath);
        $disk->assertExists($oldPath);
        Auth::forgetGuards();
        $servedPhoto = $this->get($oldUrl, $headers)
            ->assertOk()
            ->assertHeader('Content-Type', 'image/png');
        expect($servedPhoto->streamedContent())->toBe($disk->get($oldPath));

        Auth::forgetGuards();
        $otherUser = User::factory()->create(['status' => UserStatus::Active]);
        $this->get($oldUrl, authApiHeaders($otherUser))->assertNotFound();
        Auth::forgetGuards();
        $this->getJson($oldUrl)->assertUnauthorized();

        Auth::forgetGuards();
        $this->post('/api/v1/auth/profile', [
            '_method' => 'PATCH',
            'name' => 'Should not be saved',
            'area' => 'main-bazar',
            'shop_name' => 'Should not be saved',
            'photo' => UploadedFile::fake()->create('document.txt', 1, 'text/plain'),
        ], $headers)->assertUnprocessable()->assertJsonValidationErrors('photo');
        expect($user->fresh()->profile_photo_path)->toBe($oldPath)
            ->and($user->fresh()->name)->toBe('Updated Name');

        $replacement = UploadedFile::fake()->createWithContent('replacement.png', $png);
        $this->post('/api/v1/auth/profile', [
            '_method' => 'PATCH',
            'photo' => $replacement,
        ], $headers)->assertOk()
            ->assertJsonPath('data.area', 'housing-colony')
            ->assertJsonPath('data.shop_name', 'Ali & Sons')
            ->assertJsonPath('data.profile_photo', $replacement->hashName());

        $newPath = $user->fresh()->profile_photo_path;
        $disk->assertMissing($oldPath)->assertExists($newPath);
        Auth::forgetGuards();
        $this->getJson('/api/v1/auth/profile', $headers)
            ->assertOk()->assertJsonPath('data.profile_photo', basename($newPath));

        $this->deleteJson('/api/v1/auth/account', [], $headers)->assertOk();
        $disk->assertMissing($newPath);
    });

    it('logs out and revokes token', function (): void {
        $user = User::factory()->create(['status' => UserStatus::Active]);
        $headers = authApiHeaders($user);
        $tokenId = $user->tokens()->first()?->id;

        $this->postJson('/api/v1/auth/logout', [], $headers)
            ->assertOk()
            ->assertJsonPath('success', true);

        $this->assertDatabaseMissing('personal_access_tokens', [
            'id' => $tokenId,
        ]);

        Auth::forgetGuards();

        $this->getJson('/api/v1/auth/profile', $headers)
            ->assertUnauthorized()
            ->assertJsonPath('success', false);
    });

    it('deletes account-held personal data while retaining a tombstone', function (): void {
        $user = User::factory()->create([
            'email' => 'delete-me@example.com',
            'phone' => '03001239999',
            'status' => UserStatus::Active,
            'area' => 'guru-bazar',
            'shop_name' => 'Ali & Sons',
        ]);

        CustomerAddress::query()->create([
            'user_id' => $user->id,
            'name' => 'Delete Me',
            'phone' => $user->phone,
            'address' => 'Private address',
            'is_default' => true,
        ]);

        DB::table('sessions')->insert([
            'id' => 'delete-account-session',
            'user_id' => $user->id,
            'payload' => 'test',
            'last_activity' => now()->timestamp,
        ]);
        DB::table('password_reset_tokens')->insert([
            'email' => $user->email,
            'token' => Hash::make('unused-token'),
            'created_at' => now(),
        ]);

        $this->deleteJson('/api/v1/auth/account', [], authApiHeaders($user))
            ->assertOk()
            ->assertJsonPath('success', true);

        $this->assertDatabaseMissing('customer_addresses', ['user_id' => $user->id]);
        $this->assertDatabaseMissing('sessions', ['user_id' => $user->id]);
        $this->assertDatabaseMissing('password_reset_tokens', [
            'email' => 'delete-me@example.com',
        ]);
        $this->assertSoftDeleted('users', ['id' => $user->id]);
        $this->assertDatabaseHas('users', [
            'id' => $user->id,
            'name' => 'Deleted customer',
            'phone' => 'deleted-'.$user->id,
            'area' => null,
            'shop_name' => null,
        ]);
    });

    it('accepts forgot password without revealing account existence', function (): void {
        $response = $this->postJson('/api/v1/auth/forgot-password', [
            'phone' => '03009998888',
        ]);

        $response->assertOk()
            ->assertJsonPath('success', true);
    });

    it('resets password with a valid token', function (): void {
        $user = User::factory()->create([
            'phone' => '03005556666',
            'email' => null,
            'password' => Hash::make('oldpassword1'),
            'status' => UserStatus::Active,
        ]);

        $this->postJson('/api/v1/auth/forgot-password', [
            'phone' => '03005556666',
        ])->assertOk();

        $token = 'test-reset-token-1234567890123456789012345678901234567890123456789012345678901234';

        DB::table('password_reset_tokens')->updateOrInsert(
            ['email' => $user->phone],
            [
                'token' => Hash::make($token),
                'created_at' => now(),
            ],
        );

        $this->postJson('/api/v1/auth/reset-password', [
            'phone' => '03005556666',
            'token' => $token,
            'password' => 'newpassword1',
            'password_confirmation' => 'newpassword1',
        ])->assertOk();

        $this->postJson('/api/v1/auth/login', [
            'phone' => '03005556666',
            'password' => 'newpassword1',
        ])->assertOk();
    });

    it('rejects inactive authenticated users via middleware', function (): void {
        $user = User::factory()->create(['status' => UserStatus::Active]);
        $headers = authApiHeaders($user);

        $user->update(['status' => UserStatus::Inactive]);

        $this->getJson('/api/v1/auth/profile', $headers)
            ->assertForbidden();
    });
});

describe('Address API', function (): void {
    it('creates and lists addresses', function (): void {
        $user = User::factory()->create(['status' => UserStatus::Active]);
        $headers = authApiHeaders($user);

        $create = $this->postJson('/api/v1/addresses', [
            'label' => 'Home',
            'name' => 'Ali Khan',
            'phone' => '03001234567',
            'address' => '123 Main Street',
            'city' => 'Lahore',
            'area' => 'Gulberg',
            'is_default' => true,
        ], $headers);

        $create->assertCreated()
            ->assertJsonPath('data.is_default', true);

        $this->getJson('/api/v1/addresses', $headers)
            ->assertOk()
            ->assertJsonCount(1, 'data');
    });

    it('prevents accessing another users address', function (): void {
        $owner = User::factory()->create(['status' => UserStatus::Active]);
        $other = User::factory()->create(['status' => UserStatus::Active]);

        $address = CustomerAddress::query()->create([
            'user_id' => $owner->id,
            'name' => 'Owner',
            'phone' => '03001234567',
            'address' => 'Secret address',
            'is_default' => true,
        ]);

        $this->getJson('/api/v1/addresses/'.$address->id, authApiHeaders($other))
            ->assertForbidden();
    });

    it('forbids updating another users address', function (): void {
        $owner = User::factory()->create(['status' => UserStatus::Active]);
        $other = User::factory()->create(['status' => UserStatus::Active]);

        $address = CustomerAddress::query()->create([
            'user_id' => $owner->id,
            'name' => 'Owner',
            'phone' => '03001234567',
            'address' => 'Secret address',
            'is_default' => true,
        ]);

        $this->patchJson('/api/v1/addresses/'.$address->id, [
            'name' => 'Intruder',
            'phone' => '03001234567',
            'address' => 'Hacked address',
        ], authApiHeaders($other))->assertForbidden();
    });

    it('forbids deleting another users address', function (): void {
        $owner = User::factory()->create(['status' => UserStatus::Active]);
        $other = User::factory()->create(['status' => UserStatus::Active]);

        $address = CustomerAddress::query()->create([
            'user_id' => $owner->id,
            'name' => 'Owner',
            'phone' => '03001234567',
            'address' => 'Secret address',
            'is_default' => true,
        ]);

        $this->deleteJson('/api/v1/addresses/'.$address->id, [], authApiHeaders($other))
            ->assertForbidden();

        expect(CustomerAddress::query()->whereKey($address->id)->exists())->toBeTrue();
    });

    it('deletes an address and promotes another default', function (): void {
        $user = User::factory()->create(['status' => UserStatus::Active]);
        $headers = authApiHeaders($user);

        $first = CustomerAddress::query()->create([
            'user_id' => $user->id,
            'name' => 'Ali',
            'phone' => '03001234567',
            'address' => 'First',
            'is_default' => true,
        ]);

        $second = CustomerAddress::query()->create([
            'user_id' => $user->id,
            'name' => 'Ali',
            'phone' => '03001234567',
            'address' => 'Second',
            'is_default' => false,
        ]);

        $this->deleteJson('/api/v1/addresses/'.$first->id, [], $headers)
            ->assertOk();

        expect($second->fresh()->is_default)->toBeTrue();
    });
});
