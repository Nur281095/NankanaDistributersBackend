<?php

namespace App\Filament\Resources\RewardResource\Pages;

use App\Filament\Concerns\RedirectsToResourceIndex;
use App\Filament\Resources\RewardResource;
use Filament\Resources\Pages\CreateRecord;

class CreateReward extends CreateRecord
{
    use RedirectsToResourceIndex;

    protected static string $resource = RewardResource::class;
}
