<?php

namespace App\Filament\Resources\OrderResource\Pages;

use App\Filament\Forms\Components\MultiDatePicker;
use App\Filament\Resources\OrderResource;
use Filament\Actions;
use Filament\Forms;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Livewire\Attributes\Url;

class ListOrders extends ListRecords
{
    protected static string $resource = OrderResource::class;

    /** @var list<string> */
    #[Url(as: 'dates', history: true)]
    public array $selectedDates = [];

    public function mount(): void
    {
        parent::mount();

        $this->selectedDates = $this->normaliseSelectedDates($this->selectedDates);
    }

    protected function getHeaderActions(): array
    {
        return [
            Actions\Action::make('selectOrderDates')
                ->label(fn (): string => $this->selectedDatesLabel())
                ->icon('heroicon-o-calendar-days')
                ->tooltip('Choose one or more order dates')
                ->form([
                    MultiDatePicker::make('dates')
                        ->label('Order dates')
                        ->maxDate(now('Asia/Karachi')->toDateString())
                        ->default([]),
                ])
                ->fillForm(fn (): array => ['dates' => $this->selectedDates])
                ->modalHeading('Choose order dates')
                ->modalDescription('Orders from every selected date are shown together.')
                ->modalSubmitActionLabel('Apply dates')
                ->action(function (array $data): void {
                    $this->selectedDates = $this->normaliseSelectedDates($data['dates'] ?? []);
                    $this->resetPage();
                }),
            Actions\Action::make('showToday')
                ->label('Today')
                ->icon('heroicon-o-arrow-uturn-left')
                ->color('gray')
                ->visible(fn (): bool => $this->selectedDates !== [now('Asia/Karachi')->toDateString()])
                ->action(function (): void {
                    $this->selectedDates = [now('Asia/Karachi')->toDateString()];
                    $this->resetPage();
                }),
        ];
    }

    public function selectedDatesLabel(): string
    {
        $dates = $this->normaliseSelectedDates($this->selectedDates);

        if (count($dates) > 1) {
            return count($dates).' dates';
        }

        $date = $this->dateObject($dates[0]);

        return $date->isToday() ? 'Today' : $date->translatedFormat('M j, Y');
    }

    protected function getTableQuery(): ?Builder
    {
        $dates = $this->normaliseSelectedDates($this->selectedDates);

        return parent::getTableQuery()
            ?->where(function (Builder $query) use ($dates): void {
                foreach ($dates as $date) {
                    $selectedDate = $this->dateObject($date);

                    $query->orWhereBetween('created_at', [
                        $selectedDate->copy()->startOfDay()->utc(),
                        $selectedDate->copy()->endOfDay()->utc(),
                    ]);
                }
            });
    }

    private function dateObject(string $date): Carbon
    {
        return Carbon::createFromFormat('!Y-m-d', $date, 'Asia/Karachi');
    }

    /**
     * @param  mixed  $dates
     * @return list<string>
     */
    private function normaliseSelectedDates(mixed $dates): array
    {
        $normalisedDates = collect(is_array($dates) ? $dates : [])
            ->filter(fn (mixed $date): bool => is_string($date))
            ->map(function (string $date): ?string {
                try {
                    $parsed = Carbon::createFromFormat('!Y-m-d', $date, 'Asia/Karachi');
                } catch (\Throwable) {
                    return null;
                }

                if ($parsed->format('Y-m-d') !== $date || $parsed->isFuture()) {
                    return null;
                }

                return $parsed->toDateString();
            })
            ->filter()
            ->unique()
            ->sort()
            ->values()
            ->all();

        return $normalisedDates === []
            ? [now('Asia/Karachi')->toDateString()]
            : $normalisedDates;
    }
}
