<?php

namespace App\Filament\Resources\OrderResource\Pages;

use App\Exceptions\BusinessException;
use App\Filament\Actions\CancelOrderAction;
use App\Filament\Actions\MarkCodReceivedAction;
use App\Filament\Actions\UpdateOrderStatusAction;
use App\Filament\Resources\OrderResource;
use App\Services\OrderService;
use Filament\Actions;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Filament\Support\Exceptions\Halt;
use Illuminate\Database\Eloquent\Model;

class EditOrder extends EditRecord
{
    protected static string $resource = OrderResource::class;

    protected function getHeaderActions(): array
    {
        return [
            MarkCodReceivedAction::make(),
            UpdateOrderStatusAction::make(),
            CancelOrderAction::make(),
            Actions\ViewAction::make(),
        ];
    }

    protected function mutateFormDataBeforeFill(array $data): array
    {
        $user = $this->getRecord()->user;

        $data['user_name'] = $user?->name;
        $data['user_shop_name'] = $user?->shop_name;

        return $data;
    }

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        $orderService = app(OrderService::class);

        // Other staff keep the admin note only.
        if (! OrderResource::canCorrect($record)) {
            return $orderService->updateAdminNote($record, $data['admin_note'] ?? null);
        }

        try {
            return $orderService->correctDetails($record, $data, auth('admin')->user());
        } catch (BusinessException $exception) {
            Notification::make()
                ->title('Order not saved')
                ->body($exception->getMessage())
                ->danger()
                ->send();

            throw new Halt;
        }
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('view', ['record' => $this->getRecord()]);
    }
}
