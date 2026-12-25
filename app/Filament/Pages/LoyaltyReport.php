<?php

namespace App\Filament\Pages;

use App\Enums\AdminRole;
use App\Enums\AdminStatus;
use App\Models\Admin;
use App\Services\DashboardService;
use App\Services\LoyaltyReportService;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Section;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Forms\Form;
use Filament\Pages\Page;

class LoyaltyReport extends Page implements HasForms
{
    use InteractsWithForms;

    protected static ?string $navigationIcon = 'heroicon-o-presentation-chart-line';

    protected static ?string $navigationGroup = 'Marketing';

    protected static ?int $navigationSort = 5;

    protected static ?string $title = 'Loyalty report';

    protected static string $view = 'filament.pages.loyalty-report';

    /** @var array<string, mixed>|null */
    public ?array $filters = [];

    public static function canAccess(): bool
    {
        $admin = auth('admin')->user();

        return $admin instanceof Admin
            && $admin->status === AdminStatus::Active
            && $admin->role === AdminRole::Admin;
    }

    public function mount(): void
    {
        $this->form->fill([
            'start_date' => now()->subDays(29)->toDateString(),
            'end_date' => now()->toDateString(),
        ]);
    }

    public function form(Form $form): Form
    {
        return $form
            ->statePath('filters')
            ->schema([
                Section::make('Date range')
                    ->columns(2)
                    ->schema([
                        DatePicker::make('start_date')->label('From')->native(false)->live(),
                        DatePicker::make('end_date')->label('To')->native(false)->live(),
                    ]),
            ]);
    }

    /**
     * @return array<string, int|float>
     */
    public function getSummary(): array
    {
        [$start, $end] = app(DashboardService::class)->resolveDateRange(array_filter($this->filters ?? []));

        return app(LoyaltyReportService::class)->summary($start, $end);
    }
}
