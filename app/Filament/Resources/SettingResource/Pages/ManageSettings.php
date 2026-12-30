<?php

namespace App\Filament\Resources\SettingResource\Pages;

use App\Enums\SettingType;
use App\Filament\Resources\SettingResource;
use App\Filament\Support\SettingsFormHelper;
use App\Models\Setting;
use App\Services\SettingsService;
use Filament\Actions\Action;
use Filament\Forms;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\Page;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;

class ManageSettings extends Page implements HasForms
{
    use InteractsWithForms;

    /** Switches that block people when turned on, with who gets blocked. */
    private const BLOCKING_WARNINGS = [
        'phone_verification_required' => 'Phone verification: logged-in users who have not verified their phone will be blocked from using the app and ordering. Guests are not affected. Turn on only after the updated app is released.',
        'shop_verification_required' => 'Shop verification: shop accounts without an approved shop will be blocked from using the app and ordering. Customers and guests are not affected. Turn on only after the updated app is released.',
        'delivery_area_enforced' => 'Delivery area: all guests, and anyone without a saved location inside an active delivery zone or an approved coverage request, will be blocked from ordering. With no active zone, only approved requests can order.',
        'block_guest_orders' => 'Block guest orders: people without an account will be blocked from ordering until they log in.',
    ];

    protected static string $resource = SettingResource::class;

    protected static string $view = 'filament.pages.manage-settings';

    protected static ?string $title = 'Settings';

    /** @var array<string, mixed>|null */
    public ?array $data = [];

    /** Values as they were when the page was filled, to save only what the admin changed. */
    #[Locked]
    public array $loaded = [];

    public function mount(): void
    {
        abort_unless(SettingResource::canViewAny(), 403);

        $this->fillFromDatabase();
    }

    public function form(Form $form): Form
    {
        $settings = $this->settings();
        $tabs = [];

        foreach (SettingsFormHelper::groups() as $group => $sections) {
            $schema = [];

            foreach ($sections as $heading => $keys) {
                $fields = [];

                foreach ($keys as $key) {
                    if ($setting = $settings->get($key)) {
                        $fields[] = $this->field($setting);
                    }
                }

                if ($fields !== []) {
                    $schema[] = Forms\Components\Section::make($heading)
                        ->columns(2)
                        ->schema($fields);
                }
            }

            $tabs[] = Forms\Components\Tabs\Tab::make($group)->schema($schema);
        }

        return $form
            ->statePath('data')
            ->schema([
                Forms\Components\Tabs::make('Settings')
                    ->tabs($tabs)
                    ->persistTabInQueryString(),
            ]);
    }

    public function saveAction(): Action
    {
        return Action::make('save')
            ->label('Save')
            ->requiresConfirmation()
            ->modalHeading('This will block some people')
            ->modalDescription(fn (): HtmlString => new HtmlString(
                implode('<br><br>', array_map('e', $this->blockingWarnings()))
            ))
            ->modalSubmitActionLabel('Yes, save')
            ->modalHidden(fn (): bool => $this->blockingWarnings() === [])
            ->mountUsing(function (Action $action): void {
                try {
                    $this->form->validate();
                } catch (ValidationException $exception) {
                    // The field may be on another tab, so say what is wrong.
                    $this->setErrorBag($exception->validator->errors());

                    Notification::make()
                        ->title('Settings not saved')
                        ->body(e($exception->getMessage()))
                        ->danger()
                        ->send();

                    $action->cancel();
                }
            })
            ->action(fn () => $this->save());
    }

    private function save(): void
    {
        $state = $this->form->getState();
        $settings = $this->settings();
        $service = app(SettingsService::class);

        $changed = $settings->filter(fn (Setting $setting): bool => array_key_exists($setting->key, $state)
            && $service->serializeValue($setting->type, $state[$setting->key])
                !== $service->serializeValue($setting->type, $this->loaded[$setting->key] ?? null));

        DB::transaction(function () use ($changed, $state, $service): void {
            foreach ($changed as $setting) {
                abort_unless(SettingResource::canEdit($setting), 403);

                $service->updateValue($setting, $state[$setting->key]);
            }
        });

        // updateValue() clears the cache before the transaction commits.
        $service->clearCache();

        $this->fillFromDatabase();

        Notification::make()
            ->title($changed->isEmpty() ? 'Nothing changed' : 'Settings saved')
            ->success()
            ->send();
    }

    /**
     * @return list<string>
     */
    private function blockingWarnings(): array
    {
        return array_values(array_filter(
            self::BLOCKING_WARNINGS,
            fn (string $key): bool => ! ($this->loaded[$key] ?? false)
                && filter_var($this->data[$key] ?? false, FILTER_VALIDATE_BOOLEAN),
            ARRAY_FILTER_USE_KEY,
        ));
    }

    private function fillFromDatabase(): void
    {
        $this->loaded = $this->settings()
            ->map(fn (Setting $setting): mixed => $setting->type === SettingType::Boolean
                ? filter_var($setting->value, FILTER_VALIDATE_BOOLEAN)
                : $setting->value)
            ->all();

        $this->form->fill($this->loaded);
    }

    /**
     * @return Collection<string, Setting>
     */
    private function settings(): Collection
    {
        return Setting::query()->get()->keyBy('key');
    }

    private function field(Setting $setting): Forms\Components\Component
    {
        $key = $setting->key;
        $label = SettingsFormHelper::label($key);

        if ($setting->type === SettingType::Boolean) {
            return Forms\Components\Toggle::make($key)
                ->label($label)
                ->helperText(SettingsFormHelper::helper($key))
                ->columnSpanFull()
                ->required();
        }

        $input = Forms\Components\TextInput::make($key)
            ->label($label)
            ->validationAttribute(Str::lower($label))
            ->helperText(SettingsFormHelper::helper($key))
            ->suffix(SettingsFormHelper::suffix($key))
            ->required();

        if ($key === 'tax_percent' || $key === 'customer_markup_percent') {
            return $input
                ->numeric()
                ->minValue(0)
                ->maxValue($key === 'tax_percent' ? 100 : 500)
                ->step(0.01)
                ->rule('regex:/^\d+(\.\d{1,2})?$/');
        }

        if ($key === 'delivery_cutoff_time') {
            return $input
                ->placeholder('16:00')
                ->rule('regex:'.SettingsService::TIME_PATTERN);
        }

        if (in_array($key, SettingsService::POSITIVE_KEYS, true)) {
            return $input->integer()->minValue(1)->maxValue(9999999);
        }

        return $setting->type === SettingType::Integer
            ? $input->numeric()->minValue(0)
            : $input->maxLength(255);
    }
}
