<?php

namespace App\Filament\Resources;

use App\Filament\Resources\ShopLocationResource\Pages;
use App\Models\CustomerAddress;
use App\Services\DeliveryCoverageService;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class ShopLocationResource extends Resource
{
    protected static ?string $model = CustomerAddress::class;

    protected static ?string $navigationGroup = 'Delivery Management';

    protected static ?string $navigationLabel = 'Shop Locations';

    protected static ?string $navigationIcon = 'heroicon-o-map-pin';

    public static function canViewAny(): bool
    {
        return DeliveryZoneResource::permitted();
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canEdit($record): bool
    {
        return false;
    }

    public static function canDelete($record): bool
    {
        return false;
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with('user')->whereNotNull('latitude')->whereNotNull('longitude');
    }

    public static function table(Table $table): Table
    {
        return $table->defaultSort('location_saved_at', 'desc')->columns([
            Tables\Columns\TextColumn::make('user.shop_name')->label('Shop')->placeholder('—')->searchable(),
            Tables\Columns\TextColumn::make('name')->label('Contact')->searchable(),
            Tables\Columns\TextColumn::make('phone')->searchable(),
            Tables\Columns\TextColumn::make('address')->wrap()->searchable(),
            Tables\Columns\TextColumn::make('area')->placeholder('—'),
            Tables\Columns\TextColumn::make('coverage_status')->label('Coverage')->state(fn (CustomerAddress $record) => app(DeliveryCoverageService::class)->forAddress($record)['status'])->badge(),
            Tables\Columns\TextColumn::make('zone')->label('Zone')->state(fn (CustomerAddress $record) => app(DeliveryCoverageService::class)->forAddress($record)['zone']['name'] ?? '—'),
            Tables\Columns\TextColumn::make('gps_accuracy_m')->label('Accuracy (m)')->placeholder('—'),
            Tables\Columns\TextColumn::make('location_saved_at')->dateTime()->placeholder('—'),
        ])->actions([
            Tables\Actions\Action::make('map')->label('Open location')->url(fn (CustomerAddress $record) => 'https://www.google.com/maps/search/?api=1&query='.rawurlencode($record->latitude.','.$record->longitude))->openUrlInNewTab(),
        ])->bulkActions([]);
    }

    public static function getPages(): array
    {
        return ['index' => Pages\ListShopLocations::route('/')];
    }
}
