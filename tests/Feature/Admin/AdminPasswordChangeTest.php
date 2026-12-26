<?php

use App\Filament\Pages\Auth\ChangePassword;
use App\Models\Admin;
use Database\Seeders\AdminSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(AdminSeeder::class);
    $this->admin = Admin::query()->where('email', 'admin@nankanadistributors.com')->firstOrFail();

    Filament::setCurrentPanel(Filament::getPanel('admin'));
    $this->actingAs($this->admin, 'admin');
});

it('lets an admin change only their own password after confirming the current password', function (): void {
    Livewire::test(ChangePassword::class)
        ->fillForm([
            'current_password' => 'password',
            'password' => 'NewAdminPassword123!',
            'passwordConfirmation' => 'NewAdminPassword123!',
        ])
        ->call('save')
        ->assertHasNoFormErrors();

    expect(Hash::check('NewAdminPassword123!', $this->admin->fresh()->password))->toBeTrue();
});

it('rejects a password change when the current admin password is incorrect', function (): void {
    Livewire::test(ChangePassword::class)
        ->fillForm([
            'current_password' => 'incorrect-password',
            'password' => 'NewAdminPassword123!',
            'passwordConfirmation' => 'NewAdminPassword123!',
        ])
        ->call('save')
        ->assertHasFormErrors(['current_password']);

    expect(Hash::check('password', $this->admin->fresh()->password))->toBeTrue();
});
