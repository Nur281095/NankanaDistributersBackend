<?php

namespace App\Filament\Resources;

use App\Enums\AccountType;
use App\Enums\OrderPaymentStatus;
use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\RedemptionStatus;
use App\Enums\RedemptionType;
use App\Exceptions\BusinessException;
use App\Filament\Resources\OrderResource\Pages;
use App\Filament\Resources\OrderResource\RelationManagers;
use App\Filament\Support\CustomerIdentity;
use App\Filament\Support\OrderPresentation;
use App\Models\Admin;
use App\Models\Order;
use App\Models\RewardRedemption;
use App\Services\DashboardService;
use App\Services\LoyaltyService;
use App\Services\OrderService;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Infolists;
use Filament\Infolists\Infolist;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

class OrderResource extends Resource
{
    protected static ?string $model = Order::class;

    protected static ?string $navigationIcon = 'heroicon-o-shopping-cart';

    protected static ?string $navigationGroup = 'Operations';

    protected static ?int $navigationSort = 2;

    protected static ?string $navigationLabel = 'Orders';

    protected static ?string $modelLabel = 'order';

    protected static ?string $recordTitleAttribute = 'order_number';

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canCorrect(Order $record): bool
    {
        $admin = auth('admin')->user();

        return $admin instanceof Admin && Gate::forUser($admin)->allows('correct', $record);
    }

    public static function form(Form $form): Form
    {
        $correctable = fn (Order $record): bool => static::canCorrect($record);
        $hasAccount = fn (Order $record): bool => $record->user !== null && static::canCorrect($record);

        return $form
            ->schema([
                Forms\Components\Section::make('Customer')
                    ->columns(2)
                    ->visible($correctable)
                    ->schema([
                        Forms\Components\TextInput::make('customer_name')
                            ->required()
                            ->maxLength(255),
                        Forms\Components\TextInput::make('customer_phone')
                            ->required()
                            ->maxLength(20),
                        Forms\Components\TextInput::make('customer_email')
                            ->email()
                            ->maxLength(255),
                    ]),
                Forms\Components\Section::make('Delivery')
                    ->columns(2)
                    ->visible($correctable)
                    ->schema([
                        Forms\Components\Textarea::make('delivery_address')
                            ->required()
                            ->maxLength(500)
                            ->columnSpanFull(),
                        Forms\Components\TextInput::make('city')
                            ->maxLength(100),
                        Forms\Components\TextInput::make('area')
                            ->maxLength(100),
                        Forms\Components\DatePicker::make('expected_delivery_date')
                            ->label('Expected delivery date'),
                        Forms\Components\TextInput::make('delivery_charges')
                            ->prefix('PKR')
                            ->numeric()
                            ->required()
                            ->minValue(0)
                            ->maxValue(999999)
                            ->disabled(fn (Order $record, OrderService $orderService): bool => $orderService->deliveryChargesLocked($record))
                            ->helperText(fn (Order $record, OrderService $orderService): string => $orderService->deliveryChargesLocked($record)
                                ? 'Locked: the order is closed or already paid online.'
                                : 'Tax and grand total are recalculated on save.'),
                    ]),
                Forms\Components\Section::make('Account')
                    ->description('Changes here update the customer account and show on all of their orders.')
                    ->columns(2)
                    ->visible($hasAccount)
                    ->schema([
                        Forms\Components\TextInput::make('user_name')
                            ->label('Account name')
                            ->required()
                            ->maxLength(255),
                        Forms\Components\TextInput::make('user_shop_name')
                            ->label('Shop name')
                            ->maxLength(150),
                    ]),
                Forms\Components\Section::make('Notes')
                    ->schema([
                        Forms\Components\Textarea::make('notes')
                            ->label('Customer note')
                            ->rows(3)
                            ->maxLength(500)
                            ->visible($correctable),
                        Forms\Components\Textarea::make('admin_note')
                            ->label('Admin note')
                            ->rows(4)
                            ->maxLength(500),
                    ]),
            ]);
    }

    public static function infolist(Infolist $infolist): Infolist
    {
        return $infolist
            ->schema([
                Infolists\Components\Section::make('Order summary')
                    ->columns(3)
                    ->schema([
                        Infolists\Components\TextEntry::make('order_number'),
                        Infolists\Components\TextEntry::make('order_status')
                            ->badge()
                            ->color(fn (OrderStatus $state): string => OrderPresentation::orderStatusColor($state))
                            ->formatStateUsing(fn (OrderStatus $state): string => $state->label()),
                        Infolists\Components\TextEntry::make('payment_status')
                            ->badge()
                            ->color(fn (OrderPaymentStatus $state): string => OrderPresentation::orderPaymentStatusColor($state))
                            ->formatStateUsing(fn (OrderPaymentStatus $state): string => Str::headline($state->value)),
                        Infolists\Components\TextEntry::make('payment_method')
                            ->badge()
                            ->color(fn (PaymentMethod $state): string => OrderPresentation::paymentMethodColor($state))
                            ->formatStateUsing(fn (PaymentMethod $state): string => Str::headline($state->value)),
                        Infolists\Components\TextEntry::make('account_type')
                            ->badge()
                            ->color(fn (AccountType $state): string => UserResource::accountTypeColor($state))
                            ->formatStateUsing(fn (AccountType $state): string => Str::headline($state->value))
                            ->placeholder('—'),
                        Infolists\Components\IconEntry::make('is_guest')
                            ->label('Guest order')
                            ->boolean(),
                        Infolists\Components\TextEntry::make('created_at')
                            ->dateTime(),
                        Infolists\Components\TextEntry::make('cancellation_deadline')
                            ->dateTime()
                            ->placeholder('—'),
                        Infolists\Components\TextEntry::make('delivered_at')
                            ->dateTime()
                            ->placeholder('—'),
                        Infolists\Components\TextEntry::make('cancelled_at')
                            ->dateTime()
                            ->placeholder('—'),
                    ]),
                Infolists\Components\Section::make('Customer')
                    ->columns(2)
                    ->schema([
                        CustomerIdentity::entry('customer_identity')->label('Customer')->columnSpanFull(),
                        Infolists\Components\TextEntry::make('customer_name')
                            ->label('Name at checkout')
                            ->visible(fn (Order $record): bool => $record->user !== null && $record->user->name !== $record->customer_name),
                        Infolists\Components\TextEntry::make('customer_phone'),
                        Infolists\Components\TextEntry::make('customer_email')
                            ->placeholder('—'),
                        CustomerIdentity::entry('guestCustomer.name', fn (Order $record) => $record->guestCustomer)
                            ->label('Guest profile')
                            ->visible(fn (Order $record): bool => $record->guestCustomer !== null && $record->guestCustomer->name !== $record->customer_name),
                    ]),
                Infolists\Components\Section::make('Delivery')
                    ->columns(2)
                    ->schema([
                        Infolists\Components\TextEntry::make('delivery_address')
                            ->columnSpanFull(),
                        Infolists\Components\TextEntry::make('city')
                            ->placeholder('—'),
                        Infolists\Components\TextEntry::make('area')
                            ->placeholder('—'),
                        Infolists\Components\TextEntry::make('expected_delivery_date')
                            ->label('Expected delivery date')
                            ->date()
                            ->placeholder('—'),
                    ]),
                Infolists\Components\Section::make('Totals')
                    ->columns(3)
                    ->schema([
                        Infolists\Components\TextEntry::make('subtotal')
                            ->money('PKR'),
                        Infolists\Components\TextEntry::make('delivery_charges')
                            ->money('PKR'),
                        Infolists\Components\TextEntry::make('discount_amount')
                            ->money('PKR'),
                        Infolists\Components\TextEntry::make('tax_percent')
                            ->label('Tax percent')
                            ->suffix('%'),
                        Infolists\Components\TextEntry::make('tax_amount')
                            ->label('Tax')
                            ->money('PKR'),
                        Infolists\Components\TextEntry::make('grand_total')
                            ->money('PKR')
                            ->weight('bold'),
                        Infolists\Components\TextEntry::make('refund_due')
                            ->label('Refund due')
                            ->money('PKR')
                            ->visible(fn (Order $record): bool => (float) $record->refund_due > 0),
                    ]),
                Infolists\Components\Section::make('Loyalty points')
                    ->columns(3)
                    ->visible(fn (Order $record): bool => $record->account_type === AccountType::Shop)
                    ->schema([
                        Infolists\Components\TextEntry::make('points_earned')
                            ->label('Points earned')
                            ->state(fn (Order $record): int => app(LoyaltyService::class)->earnedForOrder($record)),
                        Infolists\Components\TextEntry::make('points_redeemed')
                            ->label('Points redeemed'),
                        Infolists\Components\TextEntry::make('gift_name')
                            ->label('Gift')
                            ->state(fn (Order $record): ?string => $record->redemptions()
                                ->where('type', RedemptionType::Gift)
                                ->latest('id')
                                ->get()
                                ->map(fn (RewardRedemption $redemption): string => $redemption->status === RedemptionStatus::Returned
                                    ? "{$redemption->reward_name} (returned)"
                                    : (string) $redemption->reward_name)
                                ->first())
                            ->placeholder('—'),
                    ]),
                Infolists\Components\Section::make('Notes')
                    ->columns(1)
                    ->schema([
                        Infolists\Components\TextEntry::make('notes')
                            ->label('Customer note')
                            ->placeholder('—'),
                        Infolists\Components\TextEntry::make('admin_note')
                            ->placeholder('—'),
                    ]),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('created_at', 'desc')
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with('user'))
            ->columns([
                Tables\Columns\TextColumn::make('order_number')
                    ->searchable()
                    ->sortable(),
                CustomerIdentity::column('customer_name')
                    ->label('Customer')
                    ->searchable(query: CustomerIdentity::searchOrder(...))
                    ->sortable(),
                Tables\Columns\TextColumn::make('customer_phone')
                    ->searchable()
                    ->toggleable(isToggledHiddenByDefault: true),
                Tables\Columns\TextColumn::make('account_type')
                    ->badge()
                    ->color(fn (AccountType $state): string => UserResource::accountTypeColor($state))
                    ->formatStateUsing(fn (AccountType $state): string => Str::headline($state->value))
                    ->placeholder('—'),
                Tables\Columns\SelectColumn::make('order_status')
                    ->label('Order status')
                    ->options(fn (Order $record, OrderService $orderService): array => collect([$record->order_status])
                        ->filter()
                        // Cancelling needs confirmation, so it is a row action instead.
                        ->merge(collect($orderService->allowedNextStatuses($record))
                            ->reject(fn (OrderStatus $status): bool => $status === OrderStatus::Cancelled))
                        ->unique()
                        ->mapWithKeys(fn (OrderStatus $status): array => [
                            $status->value => $status->label(),
                        ])
                        ->all())
                    ->selectablePlaceholder(false)
                    ->disabled(fn (Order $record, OrderService $orderService): bool => $orderService->allowedNextStatuses($record) === [])
                    ->updateStateUsing(function (Order $record, string $state, OrderService $orderService): string {
                        $current = $record->order_status?->value ?? '';

                        if ($state === $current) {
                            return $current;
                        }

                        $admin = auth('admin')->user();

                        if (! $admin instanceof Admin) {
                            Notification::make()
                                ->title('Authentication required')
                                ->danger()
                                ->send();

                            return $current;
                        }

                        try {
                            $updated = $orderService->advanceOrderStatus(
                                order: $record,
                                newStatus: OrderStatus::from($state),
                                admin: $admin,
                            );
                        } catch (BusinessException $exception) {
                            Notification::make()
                                ->title('Status update failed')
                                ->body($exception->getMessage())
                                ->danger()
                                ->send();

                            return $current;
                        }

                        Notification::make()
                            ->title('Order status updated')
                            ->body('Status is now '.$updated->order_status->label().'.')
                            ->success()
                            ->send();

                        return $updated->order_status->value;
                    }),
                Tables\Columns\TextColumn::make('payment_status')
                    ->badge()
                    ->color(fn (OrderPaymentStatus $state): string => OrderPresentation::orderPaymentStatusColor($state))
                    ->formatStateUsing(fn (OrderPaymentStatus $state): string => Str::headline($state->value)),
                Tables\Columns\TextColumn::make('payment_method')
                    ->badge()
                    ->formatStateUsing(fn (PaymentMethod $state): string => Str::headline($state->value))
                    ->toggleable(isToggledHiddenByDefault: true),
                Tables\Columns\TextColumn::make('grand_total')
                    ->money('PKR')
                    ->sortable(),
                Tables\Columns\IconColumn::make('is_guest')
                    ->label('Guest')
                    ->boolean(),
                Tables\Columns\TextColumn::make('items_count')
                    ->counts('items')
                    ->label('Items'),
                Tables\Columns\TextColumn::make('expected_delivery_date')
                    ->label('Expected delivery')
                    ->date()
                    ->placeholder('—')
                    ->sortable(),
                Tables\Columns\TextColumn::make('created_at')
                    ->dateTime()
                    ->sortable(),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('order_status')
                    ->label('Order status')
                    ->placeholder('All order statuses')
                    ->options(collect(OrderStatus::cases())->mapWithKeys(
                        fn (OrderStatus $status): array => [$status->value => match ($status) {
                            OrderStatus::Packed => 'In Packing',
                            OrderStatus::OnWay => 'On the Way',
                            default => $status->label(),
                        }]
                    )->all()),
                Tables\Filters\SelectFilter::make('payment_status')
                    ->options(collect(OrderPaymentStatus::cases())->mapWithKeys(
                        fn (OrderPaymentStatus $status): array => [$status->value => Str::headline($status->value)]
                    )->all()),
                Tables\Filters\SelectFilter::make('account_type')
                    ->options(UserResource::accountTypeOptions()),
                Tables\Filters\SelectFilter::make('payment_method')
                    ->options(collect(PaymentMethod::cases())->mapWithKeys(
                        fn (PaymentMethod $method): array => [$method->value => Str::headline($method->value)]
                    )->all()),
                Tables\Filters\TernaryFilter::make('is_guest')
                    ->label('Guest checkout'),
            ])
            ->actions([
                Tables\Actions\Action::make('printOrder')
                    ->label('Print')
                    ->icon('heroicon-o-printer')
                    ->url(fn (Order $record): string => route('filament.admin.orders.slip.print', $record))
                    ->openUrlInNewTab(),
                Tables\Actions\Action::make('downloadOrder')
                    ->label('Download')
                    ->icon('heroicon-o-arrow-down-tray')
                    ->url(fn (Order $record): string => route('filament.admin.orders.slip.download', $record))
                    ->openUrlInNewTab(),
                Tables\Actions\Action::make('cancelOrder')
                    ->label('Cancel order')
                    ->icon('heroicon-o-x-circle')
                    ->color('danger')
                    ->requiresConfirmation()
                    ->modalHeading('Cancel this order?')
                    ->modalDescription('Stock will be restored and payment records marked as refunded.')
                    ->visible(fn (Order $record, OrderService $orderService): bool => in_array(
                        OrderStatus::Cancelled,
                        $orderService->allowedNextStatuses($record),
                        true,
                    ))
                    ->action(function (Order $record, OrderService $orderService): void {
                        $admin = auth('admin')->user();

                        if (! $admin instanceof Admin) {
                            Notification::make()
                                ->title('Authentication required')
                                ->danger()
                                ->send();

                            return;
                        }

                        Gate::forUser($admin)->authorize('update', $record);

                        try {
                            $orderService->cancelOrderByAdmin($record, $admin);
                        } catch (BusinessException $exception) {
                            Notification::make()
                                ->title('Cancellation failed')
                                ->body($exception->getMessage())
                                ->danger()
                                ->send();

                            return;
                        }

                        Notification::make()
                            ->title('Order cancelled')
                            ->body('Stock has been restored.')
                            ->success()
                            ->send();
                    }),
                Tables\Actions\ViewAction::make(),
                Tables\Actions\EditAction::make()
                    ->label(fn (Order $record): string => static::canCorrect($record) ? 'Edit order' : 'Admin note'),
                Tables\Actions\DeleteAction::make(),
            ])
            ->bulkActions([
                Tables\Actions\BulkActionGroup::make([
                    static::updateStatusBulkAction(),
                    Tables\Actions\DeleteBulkAction::make(),
                ]),
            ]);
    }

    /** Forward statuses only: cancelling stays a one-order-at-a-time action. */
    private static function updateStatusBulkAction(): Tables\Actions\BulkAction
    {
        return Tables\Actions\BulkAction::make('updateStatus')
            ->label('Update status')
            ->icon('heroicon-o-arrow-path')
            ->requiresConfirmation()
            ->modalHeading('Update order status')
            ->form([
                Forms\Components\Select::make('order_status')
                    ->label('New status')
                    ->options(collect([OrderStatus::Packed, OrderStatus::OnWay, OrderStatus::Delivered])
                        ->mapWithKeys(fn (OrderStatus $status): array => [$status->value => $status->label()])
                        ->all())
                    // The options alone do not stop a crafted request from sending "cancelled".
                    ->in([OrderStatus::Packed->value, OrderStatus::OnWay->value, OrderStatus::Delivered->value])
                    ->required()
                    ->native(false),
                Forms\Components\Textarea::make('note')
                    ->label('Note')
                    ->rows(3)
                    ->maxLength(500),
            ])
            ->action(function (Collection $records, array $data, OrderService $orderService): void {
                $admin = auth('admin')->user();

                if ($admin === null) {
                    Notification::make()
                        ->title('Authentication required')
                        ->danger()
                        ->send();

                    return;
                }

                $newStatus = OrderStatus::from($data['order_status']);
                $updated = 0;
                $skipped = [];

                foreach ($records as $record) {
                    Gate::forUser($admin)->authorize('update', $record);

                    if (! in_array($newStatus, $orderService->allowedNextStatuses($record), true)) {
                        $skipped[] = $record->order_number;

                        continue;
                    }

                    try {
                        $orderService->advanceOrderStatus(
                            order: $record,
                            newStatus: $newStatus,
                            admin: $admin,
                            note: $data['note'] ?? null,
                        );
                        $updated++;
                    } catch (BusinessException) {
                        $skipped[] = $record->order_number;
                    }
                }

                $notification = Notification::make()
                    ->title($updated.' '.Str::plural('order', $updated).' updated')
                    ->body($skipped === [] ? null : 'Skipped: '.implode(', ', $skipped));

                if ($skipped === []) {
                    $notification->success();
                } else {
                    $notification->warning()->persistent();
                }

                $notification->send();
            })
            ->deselectRecordsAfterCompletion();
    }

    public static function getRelations(): array
    {
        return [
            RelationManagers\ItemsRelationManager::class,
            RelationManagers\PaymentsRelationManager::class,
            RelationManagers\StatusLogsRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListOrders::route('/'),
            'view' => Pages\ViewOrder::route('/{record}'),
            'edit' => Pages\EditOrder::route('/{record}/edit'),
        ];
    }

    public static function getGloballySearchableAttributes(): array
    {
        return ['order_number', 'customer_name', 'customer_phone', 'customer_email'];
    }

    public static function getNavigationBadge(): ?string
    {
        $count = app(DashboardService::class)->activeOrdersCount();

        return $count > 0 ? (string) $count : null;
    }

    public static function getNavigationBadgeColor(): string|array|null
    {
        return 'warning';
    }

    public static function getNavigationBadgeTooltip(): ?string
    {
        return 'Active orders needing attention';
    }
}
