<?php

namespace App\Filament\Resources;

use App\Enums\ShopVerificationStatus;
use App\Exceptions\BusinessException;
use App\Filament\Resources\ShopVerificationResource\Pages;
use App\Models\ShopVerification;
use App\Services\ShopVerificationService;
use Filament\Forms;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Support\Str;

class ShopVerificationResource extends Resource
{
    protected static ?string $model = ShopVerification::class;

    protected static ?string $navigationGroup = 'Customers';

    protected static ?int $navigationSort = 3;

    protected static ?string $navigationLabel = 'Shop Verifications';

    protected static ?string $navigationIcon = 'heroicon-o-check-badge';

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

    public static function getNavigationBadge(): ?string
    {
        if (! static::canViewAny()) {
            return null;
        }

        $pending = ShopVerification::query()->where('status', ShopVerificationStatus::Pending)->count();

        return $pending > 0 ? (string) $pending : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'warning';
    }

    public static function table(Table $table): Table
    {
        return $table->defaultSort('created_at', 'desc')->columns([
            Tables\Columns\ImageColumn::make('photo')
                ->state(fn (ShopVerification $record): string => static::photoUrl($record))
                ->checkFileExistence(false)
                ->height(56)
                ->url(fn (ShopVerification $record): string => static::photoUrl($record))
                ->openUrlInNewTab(),
            Tables\Columns\TextColumn::make('shop_name')->searchable(),
            Tables\Columns\TextColumn::make('user.name')->label('Customer')->searchable()->placeholder('—'),
            Tables\Columns\TextColumn::make('user.phone')->label('Phone')->searchable()->placeholder('—'),
            Tables\Columns\TextColumn::make('gps_accuracy_m')->label('Accuracy (m)'),
            Tables\Columns\TextColumn::make('captured_at')->dateTime(),
            Tables\Columns\TextColumn::make('status')
                ->badge()
                ->color(fn (ShopVerificationStatus $state): string => static::statusColor($state))
                ->formatStateUsing(fn (ShopVerificationStatus $state): string => Str::headline($state->value)),
            Tables\Columns\TextColumn::make('reason')->wrap()->placeholder('—'),
            Tables\Columns\TextColumn::make('reviewedBy.name')->label('Reviewed by')->placeholder('—'),
            Tables\Columns\TextColumn::make('reviewed_at')->dateTime()->placeholder('—'),
            Tables\Columns\TextColumn::make('created_at')->label('Submitted')->dateTime()->sortable(),
        ])->filters([
            Tables\Filters\SelectFilter::make('status')->options(['pending' => 'Pending', 'approved' => 'Approved', 'rejected' => 'Rejected', 'revoked' => 'Revoked']),
        ])->actions([
            Tables\Actions\Action::make('map')
                ->label('Google Maps')
                ->icon('heroicon-o-map-pin')
                ->url(fn (ShopVerification $record): string => 'https://www.google.com/maps/search/?api=1&query='.rawurlencode($record->latitude.','.$record->longitude))
                ->openUrlInNewTab(),
            static::decision('approve'),
            static::decision('reject'),
            static::decision('revoke'),
        ])->bulkActions([]);
    }

    public static function statusColor(ShopVerificationStatus $status): string
    {
        return match ($status) {
            ShopVerificationStatus::Approved, ShopVerificationStatus::Verified => 'success',
            ShopVerificationStatus::Pending => 'warning',
            ShopVerificationStatus::Rejected, ShopVerificationStatus::Revoked => 'danger',
            ShopVerificationStatus::Unverified => 'gray',
        };
    }

    private static function photoUrl(ShopVerification $record): string
    {
        return route('filament.admin.shop-verifications.photo', $record);
    }

    /**
     * @param  'approve'|'reject'|'revoke'  $decision
     */
    private static function decision(string $decision): Tables\Actions\Action
    {
        return Tables\Actions\Action::make($decision)
            ->color($decision === 'approve' ? 'success' : 'danger')
            ->visible(fn (ShopVerification $record): bool => DeliveryZoneResource::permitted() && ($decision === 'revoke'
                ? $record->status === ShopVerificationStatus::Approved && $record->user?->shop_verification_status === ShopVerificationStatus::Verified
                : $record->status === ShopVerificationStatus::Pending && $record->user?->shop_verification_status === ShopVerificationStatus::Pending))
            ->requiresConfirmation()
            ->form($decision === 'approve' ? [] : [Forms\Components\Textarea::make('reason')->required()->maxLength(255)])
            ->action(function (ShopVerification $record, array $data) use ($decision): void {
                abort_unless(DeliveryZoneResource::permitted(), 403);
                try {
                    app(ShopVerificationService::class)->decide(auth('admin')->user(), $record->id, $decision, $data['reason'] ?? null);
                    Notification::make()->success()->title('Decision saved')->send();
                } catch (BusinessException $exception) {
                    Notification::make()->danger()->title('Could not save decision')->body($exception->getMessage())->send();
                }
            });
    }

    public static function getPages(): array
    {
        return ['index' => Pages\ListShopVerifications::route('/')];
    }
}
