<?php

namespace App\Filament\Resources\UserResource\Pages;

use App\Filament\Resources\UserResource;
use App\Models\User;
use App\Services\Auth\AuthService;
use App\Services\LoyaltyService;
use Filament\Actions;
use Filament\Facades\Filament;
use Filament\Forms;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rules\Password;

class ViewUser extends ViewRecord
{
    protected static string $resource = UserResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Actions\EditAction::make(),
            Actions\Action::make('setTemporaryPassword')
                ->label('Set temporary password')
                ->icon('heroicon-o-key')
                ->authorize(fn (User $record): bool => Gate::forUser(Filament::auth()->user())
                    ->allows('setTemporaryPassword', $record))
                ->modalDescription('The customer is signed out on all devices and must choose a new password after signing in. The password is not shown again.')
                ->form([
                    Forms\Components\TextInput::make('password')
                        ->label('Temporary password')
                        ->password()
                        ->autocomplete('new-password')
                        ->required()
                        ->maxLength(255)
                        ->rule(Password::min(8)->letters()->numbers()),
                ])
                ->action(function (User $record, array $data): void {
                    Gate::forUser(Filament::auth()->user())->authorize('setTemporaryPassword', $record);
                    app(AuthService::class)->setTemporaryPassword($record, $data['password']);
                    Notification::make()->title('Temporary password set')->success()->send();
                }),
            Actions\Action::make('adjustPoints')
                ->label('Adjust points')
                ->icon('heroicon-o-gift')
                ->authorize(fn (User $record): bool => Gate::forUser(Filament::auth()->user())
                    ->allows('adjustPoints', $record))
                ->form([
                    Forms\Components\TextInput::make('points')
                        ->helperText('Use a minus sign to remove points, e.g. -50.')
                        ->required()
                        ->integer()
                        ->minValue(-1000000)
                        ->maxValue(1000000)
                        ->notIn([0]),
                    Forms\Components\Textarea::make('reason')
                        ->required()
                        ->maxLength(500),
                ])
                ->action(function (User $record, array $data): void {
                    $admin = Filament::auth()->user();
                    Gate::forUser($admin)->authorize('adjustPoints', $record);
                    app(LoyaltyService::class)->adjust($record, (int) $data['points'], $data['reason'], $admin);
                    $this->dispatch('pointsAdjusted');
                    Notification::make()->title('Points adjusted')->success()->send();
                }),
            Actions\Action::make('homeLayoutAccess')
                ->label(fn (User $record): string => $record->can_edit_home_layout
                    ? 'Revoke Home layout access'
                    : 'Grant Home layout access')
                ->authorize(fn (User $record): bool => Gate::forUser(Filament::auth()->user())
                    ->allows('manageHomeLayoutAccess', $record))
                ->requiresConfirmation()
                ->action(function (User $record): void {
                    Gate::forUser(Filament::auth()->user())->authorize('manageHomeLayoutAccess', $record);
                    $record->forceFill(['can_edit_home_layout' => ! $record->can_edit_home_layout])->save();
                }),
        ];
    }
}
