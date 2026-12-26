<?php

namespace App\Filament\Pages\Auth;

use Filament\Forms;
use Filament\Forms\Form;
use Filament\Pages\Auth\EditProfile;

class ChangePassword extends EditProfile
{
    public static function getLabel(): string
    {
        return 'Change password';
    }

    /**
     * @return array<string, Form>
     */
    protected function getForms(): array
    {
        return [
            'form' => $this->form(
                $this->makeForm()
                    ->schema([
                        Forms\Components\TextInput::make('current_password')
                            ->label('Current password')
                            ->password()
                            ->revealable(filament()->arePasswordsRevealable())
                            ->autocomplete('current-password')
                            ->required()
                            ->rule('current_password:admin')
                            ->dehydrated(false),
                        $this->getPasswordFormComponent()
                            ->required(),
                        $this->getPasswordConfirmationFormComponent(),
                    ])
                    ->operation('edit')
                    ->model($this->getUser())
                    ->statePath('data')
                    ->inlineLabel(! static::isSimple()),
            ),
        ];
    }

    public function save(): void
    {
        parent::save();

        // Never retain the current password in the Livewire component state
        // after a successful update.
        $this->data['current_password'] = null;
    }
}
