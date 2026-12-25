<?php

namespace App\Filament\Forms\Components;

use Carbon\CarbonInterface;
use Closure;
use Filament\Forms\Components\Field;
use Illuminate\Support\Carbon;

class MultiDatePicker extends Field
{
    protected string $view = 'filament.forms.components.multi-date-picker';

    protected CarbonInterface|string|Closure|null $maxDate = null;

    public function maxDate(CarbonInterface|string|Closure|null $date): static
    {
        $this->maxDate = $date;

        return $this;
    }

    public function getMaxDate(): ?string
    {
        $date = $this->evaluate($this->maxDate);

        if (blank($date)) {
            return null;
        }

        return Carbon::parse($date)->toDateString();
    }
}
