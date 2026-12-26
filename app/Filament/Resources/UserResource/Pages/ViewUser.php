<?php

namespace App\Filament\Resources\UserResource\Pages;

use App\Filament\Resources\UserResource;
use App\Models\User;
use Filament\Actions;
use Filament\Facades\Filament;
use Filament\Resources\Pages\ViewRecord;
use Illuminate\Support\Facades\Gate;

class ViewUser extends ViewRecord
{
    protected static string $resource = UserResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Actions\EditAction::make(),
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
