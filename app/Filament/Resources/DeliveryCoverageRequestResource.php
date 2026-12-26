<?php

namespace App\Filament\Resources;

use App\Exceptions\BusinessException;
use App\Filament\Resources\DeliveryCoverageRequestResource\Pages;
use App\Models\DeliveryCoverageRequest;
use App\Services\CoverageRequestService;
use App\Services\DeliveryCoverageService;
use Filament\Forms;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;

class DeliveryCoverageRequestResource extends Resource
{
    protected static ?string $model = DeliveryCoverageRequest::class;

    protected static ?string $navigationGroup = 'Delivery Management';

    protected static ?string $navigationLabel = 'Coverage Requests';

    protected static ?string $navigationIcon = 'heroicon-o-inbox';

    public static function canViewAny(): bool
    {
        return DeliveryZoneResource::permitted();
    }

    public static function getNavigationBadge(): ?string
    {
        $pending = DeliveryCoverageRequest::query()->where('status', 'pending')->count();

        return $pending > 0 ? (string) $pending : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'warning';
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
        return $table->defaultSort('created_at', 'desc')->columns([
            Tables\Columns\TextColumn::make('contact_name')->label('Name')->searchable(),
            Tables\Columns\TextColumn::make('phone')->searchable(),
            Tables\Columns\TextColumn::make('shop_name')->label('Shop')->searchable(),
            Tables\Columns\TextColumn::make('address')->searchable()->wrap(),
            Tables\Columns\TextColumn::make('landmark')->placeholder('—'),
            Tables\Columns\TextColumn::make('customer_note')->label('Note')->wrap()->placeholder('—'),
            Tables\Columns\TextColumn::make('latitude')->toggleable(isToggledHiddenByDefault: true),
            Tables\Columns\TextColumn::make('longitude')->toggleable(isToggledHiddenByDefault: true),
            Tables\Columns\TextColumn::make('gps_accuracy_m')->label('Accuracy (m)')->placeholder('—'),
            Tables\Columns\TextColumn::make('coverage_reason')->label('Reason')->badge(),
            Tables\Columns\TextColumn::make('current_coverage')->label('Current coverage')->state(fn (DeliveryCoverageRequest $record) => app(DeliveryCoverageService::class)->check((float) $record->latitude, (float) $record->longitude, $record->gps_accuracy_m === null ? null : (float) $record->gps_accuracy_m)['status'])->badge(),
            Tables\Columns\TextColumn::make('distance')->label('Distance from boundary (m)')->state(fn (DeliveryCoverageRequest $record) => app(DeliveryCoverageService::class)->distanceToNearestBoundary((float) $record->latitude, (float) $record->longitude))->placeholder('—'),
            Tables\Columns\TextColumn::make('status')->badge(),
            Tables\Columns\TextColumn::make('decision_note')->label('Decision')->placeholder('—'),
            Tables\Columns\TextColumn::make('created_at')->dateTime(),
        ])->filters([
            Tables\Filters\SelectFilter::make('status')->options(['pending' => 'Pending', 'approved' => 'Approved', 'rejected' => 'Rejected', 'superseded' => 'Superseded']),
        ])->actions([
            Tables\Actions\Action::make('map')->label('Map')->url(fn (DeliveryCoverageRequest $record) => 'https://www.google.com/maps/search/?api=1&query='.rawurlencode($record->latitude.','.$record->longitude))->openUrlInNewTab(),
            static::decision('approve', 'approved'),
            static::decision('reject', 'rejected'),
            static::decision('revoke', 'superseded'),
        ])->bulkActions([]);
    }

    private static function decision(string $name, string $status): Tables\Actions\Action
    {
        return Tables\Actions\Action::make($name)
            ->color($status === 'approved' ? 'success' : 'danger')
            ->visible(fn (DeliveryCoverageRequest $record) => DeliveryZoneResource::permitted() && $record->status === ($status === 'superseded' ? 'approved' : 'pending'))
            ->requiresConfirmation()
            ->form([Forms\Components\Textarea::make('note')->label($status === 'approved' ? 'Decision note' : 'Reason')->maxLength(500)->required($status !== 'approved')])
            ->action(function (DeliveryCoverageRequest $record, array $data) use ($status): void {
                abort_unless(DeliveryZoneResource::permitted(), 403);
                try {
                    app(CoverageRequestService::class)->decide(auth('admin')->user(), $record->id, $status, $data['note'] ?? null);
                    Notification::make()->success()->title('Decision saved')->send();
                } catch (BusinessException $exception) {
                    Notification::make()->danger()->title('Could not save decision')->body($exception->getMessage())->send();
                }
            });
    }

    public static function getPages(): array
    {
        return ['index' => Pages\ListDeliveryCoverageRequests::route('/')];
    }
}
