<?php

namespace App\Filament\Resources\OfferResource\Pages;

use App\Exceptions\BusinessException;
use App\Filament\Resources\OfferResource;
use App\Services\OfferService;
use Filament\Actions;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Validation\ValidationException;

class EditOffer extends EditRecord
{
    protected static string $resource = OfferResource::class;

    protected function afterSave(): void
    {
        app(OfferService::class)->queueAnnouncementIfActive($this->getRecord());
    }

    protected function getHeaderActions(): array
    {
        return [
            Actions\ViewAction::make(),
            Actions\DeleteAction::make(),
            Actions\ForceDeleteAction::make(),
            Actions\RestoreAction::make(),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeSave(array $data): array
    {
        try {
            app(OfferService::class)->validate($data);
        } catch (BusinessException $exception) {
            throw ValidationException::withMessages([
                'discount_value' => [$exception->getMessage()],
            ]);
        }

        return $data;
    }
}
