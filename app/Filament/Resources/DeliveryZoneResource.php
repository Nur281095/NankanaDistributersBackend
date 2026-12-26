<?php

namespace App\Filament\Resources;

use App\Enums\AdminRole;
use App\Enums\AdminStatus;
use App\Filament\Resources\DeliveryZoneResource\Pages;
use App\Models\Admin;
use App\Models\DeliveryZone;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;

class DeliveryZoneResource extends Resource
{
    protected static ?string $model = DeliveryZone::class;

    protected static ?string $navigationGroup = 'Delivery Management';

    protected static ?string $navigationLabel = 'Delivery Zones';

    protected static ?string $navigationIcon = 'heroicon-o-map';

    protected static ?string $recordTitleAttribute = 'name';

    public static function permitted(): bool
    {
        $admin = auth('admin')->user();

        return $admin instanceof Admin && $admin->status === AdminStatus::Active && in_array($admin->role, [AdminRole::Admin, AdminRole::Manager], true);
    }

    public static function canViewAny(): bool
    {
        return static::permitted();
    }

    public static function canView($record): bool
    {
        return static::permitted();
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

    public static function table(Table $table): Table
    {
        return $table->columns([
            Tables\Columns\TextColumn::make('name')->searchable()->sortable(),
            Tables\Columns\TextColumn::make('endpoint_label')->label('Endpoint')->placeholder('—'),
            Tables\Columns\TextColumn::make('status')->badge(),
            Tables\Columns\TextColumn::make('geometry_version')->label('Active version'),
            Tables\Columns\IconColumn::make('has_draft')->state(fn (DeliveryZone $record) => $record->draft_geometry !== null)->boolean()->label('Draft'),
            Tables\Columns\TextColumn::make('reviewed_at')->dateTime()->placeholder('—'),
        ])->actions([
            Tables\Actions\Action::make('map')->label('Open map')->url(fn (DeliveryZone $record) => static::getUrl('map', ['record' => $record])),
        ])->bulkActions([]);
    }

    public static function getPages(): array
    {
        return ['index' => Pages\ListDeliveryZones::route('/'), 'map' => Pages\EditDeliveryZoneMap::route('/{record}/map')];
    }
}
