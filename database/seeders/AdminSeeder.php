<?php

namespace Database\Seeders;

use App\Enums\AdminRole;
use App\Enums\AdminStatus;
use App\Models\Admin;
use Illuminate\Database\Seeder;
use RuntimeException;

class AdminSeeder extends Seeder
{
    public function run(): void
    {
        $email = 'admin@nankanadistributors.com';

        // Includes soft-deleted admins: they are left untouched, not recreated.
        if (Admin::withTrashed()->where('email', $email)->exists()) {
            return;
        }

        Admin::query()->create([
            'name' => 'System Admin',
            'email' => $email,
            'password' => $this->password(),
            'role' => AdminRole::Admin,
            'status' => AdminStatus::Active,
        ]);
    }

    private function password(): string
    {
        $password = config('admin.seed_password');

        if (filled($password)) {
            return $password;
        }

        if (app()->environment(['local', 'testing'])) {
            return 'password';
        }

        throw new RuntimeException(
            'ADMIN_SEED_PASSWORD must be set to create the admin outside local and testing environments.'
        );
    }
}
