<?php

namespace App\Filament\Support;

use App\Enums\OfferTargetType;
use App\Models\Brand;
use App\Models\Company;
use App\Models\Product;
use Filament\Forms\Components\Select;
use Filament\Forms\Get;
use Filament\Forms\Set;
use Illuminate\Support\Str;

class OfferFormHelper
{
    public static function targetTypeField(): Select
    {
        return Select::make('target_type')
            ->label('Target type')
            ->enum(OfferTargetType::class)
            ->options(collect(OfferTargetType::cases())->mapWithKeys(
                fn (OfferTargetType $type): array => [$type->value => Str::headline($type->value)]
            )->all())
            ->required()->live()->native(false)
            ->afterStateUpdated(fn (Set $set) => $set('target_id', null));
    }

    public static function targetIdField(): Select
    {
        return Select::make('target_id')->label('Target')
            ->options(function (Get $get): array {
                $type = OfferTargetType::tryFrom((string) $get('target_type'));

                return $type === null ? [] : self::targetOptions($type);
            })
            ->searchable()->required()->native(false)
            ->disabled(fn (Get $get): bool => blank($get('target_type')));
    }

    public static function targetLabel(OfferTargetType $type, int $targetId): string
    {
        return match ($type) {
            OfferTargetType::Company => Company::query()->find($targetId)?->name ?? "Company #{$targetId}",
            OfferTargetType::Brand => Brand::query()->find($targetId)?->name ?? "Brand #{$targetId}",
            OfferTargetType::Product => Product::query()->find($targetId)?->name ?? "Product #{$targetId}",
        };
    }

    /**
     * @return array<int, string>
     */
    public static function targetOptions(OfferTargetType $type): array
    {
        return match ($type) {
            OfferTargetType::Company => Company::query()->orderBy('name')->pluck('name', 'id')->all(),
            OfferTargetType::Brand => Brand::query()->orderBy('name')->pluck('name', 'id')->all(),
            OfferTargetType::Product => Product::query()->orderBy('name')->pluck('name', 'id')->all(),
        };
    }
}
