<?php

namespace App\Filament\Resources\OrderResource\Pages;

use App\Filament\Actions\CancelOrderAction;
use App\Filament\Actions\MarkCodReceivedAction;
use App\Filament\Actions\UpdateOrderStatusAction;
use App\Filament\Resources\OrderResource;
use App\Filament\Support\CustomerIdentity;
use Filament\Actions;
use Filament\Resources\Pages\ViewRecord;

class ViewOrder extends ViewRecord
{
    protected static string $resource = OrderResource::class;

    public function getHeading(): string
    {
        $identity = CustomerIdentity::forRecord($this->getRecord());

        return collect([$identity['shop'], $identity['name']])->filter(fn ($value) => filled($value))->implode(' — ');
    }

    protected function getHeaderActions(): array
    {
        return [
            Actions\Action::make('printOrder')
                ->label('Print')
                ->icon('heroicon-o-printer')
                ->url(fn (): string => route('filament.admin.orders.slip.print', $this->getRecord()))
                ->openUrlInNewTab(),
            Actions\Action::make('downloadOrder')
                ->label('Download')
                ->icon('heroicon-o-arrow-down-tray')
                ->url(fn (): string => route('filament.admin.orders.slip.download', $this->getRecord()))
                ->openUrlInNewTab(),
            Actions\Action::make('map')
                ->label('Google Maps')
                ->icon('heroicon-o-map-pin')
                ->visible(fn (): bool => $this->getRecord()->delivery_latitude !== null && $this->getRecord()->delivery_longitude !== null)
                ->url(fn (): string => 'https://www.google.com/maps/search/?api=1&query='.rawurlencode($this->getRecord()->delivery_latitude.','.$this->getRecord()->delivery_longitude))
                ->openUrlInNewTab(),
            MarkCodReceivedAction::make(),
            UpdateOrderStatusAction::make(),
            CancelOrderAction::make(),
            Actions\EditAction::make()
                ->label(fn (): string => OrderResource::canCorrect($this->getRecord()) ? 'Edit order' : 'Edit admin note'),
        ];
    }
}
