<?php

namespace App\Filament\Resources\OrderResource\Pages;

use App\Filament\Actions\CancelOrderAction;
use App\Filament\Actions\MarkCodReceivedAction;
use App\Filament\Actions\UpdateOrderStatusAction;
use App\Filament\Resources\OrderResource;
use Filament\Actions;
use Filament\Resources\Pages\ViewRecord;

class ViewOrder extends ViewRecord
{
    protected static string $resource = OrderResource::class;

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
            MarkCodReceivedAction::make(),
            UpdateOrderStatusAction::make(),
            CancelOrderAction::make(),
            Actions\EditAction::make()
                ->label('Edit admin note'),
        ];
    }
}
