<x-filament-panels::page>
    <x-filament-panels::form wire:submit="mountAction('save')">
        {{ $this->form }}

        <div>
            {{ $this->saveAction }}
        </div>
    </x-filament-panels::form>
</x-filament-panels::page>
