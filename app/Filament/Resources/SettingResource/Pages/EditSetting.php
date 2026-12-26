<?php

namespace App\Filament\Resources\SettingResource\Pages;

use App\Enums\SettingType;
use App\Filament\Resources\SettingResource;
use App\Filament\Support\SettingsFormHelper;
use App\Models\Setting;
use App\Services\SettingsService;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;

class EditSetting extends EditRecord
{
    protected static string $resource = SettingResource::class;

    protected function getHeaderActions(): array
    {
        return [];
    }

    public function form(Form $form): Form
    {
        /** @var Setting $setting */
        $setting = $this->getRecord();

        return $form
            ->schema([
                Forms\Components\Section::make(SettingsFormHelper::label($setting->key))
                    ->description(SettingsFormHelper::helper($setting->key))
                    ->schema([
                        Forms\Components\TextInput::make('key')
                            ->disabled(),
                        Forms\Components\TextInput::make('type')
                            ->disabled()
                            ->formatStateUsing(fn (string $state): string => ucfirst($state)),
                        Forms\Components\Placeholder::make('visibility')
                            ->label('API visibility')
                            ->content(SettingsFormHelper::isPublic($setting->key)
                                ? 'Exposed via public settings API'
                                : 'Internal admin setting only'),
                        ...$this->valueFields($setting),
                    ]),
            ]);
    }

    /**
     * @return list<Forms\Components\Component>
     */
    private function valueFields(Setting $setting): array
    {
        if ($setting->key === 'tax_percent') {
            return [
                Forms\Components\TextInput::make('value')
                    ->label('Value')
                    ->numeric()
                    ->minValue(0)
                    ->maxValue(100)
                    ->step(0.01)
                    ->required()
                    ->rule('regex:/^\d+(\.\d{1,2})?$/'),
            ];
        }

        if ($setting->key === 'customer_markup_percent') {
            return [
                Forms\Components\TextInput::make('value')
                    ->label('Value')
                    ->numeric()
                    ->minValue(0)
                    ->maxValue(500)
                    ->step(0.01)
                    ->required()
                    ->rule('regex:/^\d+(\.\d{1,2})?$/'),
            ];
        }

        if ($setting->key === 'delivery_cutoff_time') {
            return [
                Forms\Components\TextInput::make('value')
                    ->label('Value')
                    ->placeholder('16:00')
                    ->required()
                    ->rule('regex:'.SettingsService::TIME_PATTERN),
            ];
        }

        if (in_array($setting->key, SettingsService::POSITIVE_KEYS, true)) {
            return [
                Forms\Components\TextInput::make('value')
                    ->label('Value')
                    ->integer()
                    ->minValue(1)
                    ->maxValue(9999999)
                    ->required(),
            ];
        }

        return match ($setting->type) {
            SettingType::Boolean => [
                Forms\Components\Toggle::make('value')
                    ->label('Value')
                    ->required(),
            ],
            SettingType::Integer => [
                Forms\Components\TextInput::make('value')
                    ->label('Value')
                    ->numeric()
                    ->minValue(0)
                    ->required(),
            ],
            SettingType::Json => [
                Forms\Components\Textarea::make('value')
                    ->label('JSON value')
                    ->rows(6)
                    ->required(),
            ],
            default => [
                Forms\Components\TextInput::make('value')
                    ->label('Value')
                    ->required()
                    ->maxLength(255),
            ],
        };
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeFill(array $data): array
    {
        if ($this->record->type === SettingType::Boolean) {
            $data['value'] = filter_var($this->record->value, FILTER_VALIDATE_BOOLEAN);
        }

        return $data;
    }

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        /** @var Setting $record */
        return app(SettingsService::class)->updateValue($record, $data['value']);
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }
}
