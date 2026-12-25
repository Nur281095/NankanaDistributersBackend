<?php

use App\Enums\AdminRole;
use App\Enums\AdminStatus;
use App\Models\Admin;
use Database\Seeders\AdminSeeder;
use Illuminate\Support\Facades\Hash;

it('keeps a changed password, role and status when reseeding', function () {
    config(['admin.seed_password' => null]);
    (new AdminSeeder)->run();

    $admin = Admin::query()->sole();
    $role = collect(AdminRole::cases())->first(fn (AdminRole $case) => $case !== AdminRole::Admin) ?? AdminRole::Admin;
    $status = collect(AdminStatus::cases())->first(fn (AdminStatus $case) => $case !== AdminStatus::Active);
    $admin->update(['password' => 'changed-secret', 'role' => $role, 'status' => $status]);

    config(['admin.seed_password' => 'another-secret']);
    (new AdminSeeder)->run();

    $admin->refresh();

    expect(Admin::query()->count())->toBe(1)
        ->and(Hash::check('changed-secret', $admin->password))->toBeTrue()
        ->and($admin->role)->toBe($role)
        ->and($admin->status)->toBe($status);
});

it('uses the configured password for a new admin', function () {
    config(['admin.seed_password' => 'configured-secret']);

    (new AdminSeeder)->run();

    expect(Hash::check('configured-secret', Admin::query()->sole()->password))->toBeTrue();
});

it('fails in production when no password is configured', function () {
    config(['admin.seed_password' => '']);
    app()->detectEnvironment(fn () => 'production');

    expect(fn () => (new AdminSeeder)->run())
        ->toThrow(RuntimeException::class, 'ADMIN_SEED_PASSWORD');

    expect(Admin::query()->count())->toBe(0);
});
