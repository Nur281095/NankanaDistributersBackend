<?php

namespace App\Filament\Resources\OrderResource\RelationManagers;

use App\Enums\OrderStatus;
use App\Exceptions\BusinessException;
use App\Models\Admin;
use App\Models\Order;
use App\Models\OrderItem;
use App\Services\OrderService;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables;
use Filament\Tables\Table;

class ItemsRelationManager extends RelationManager
{
    protected static string $relationship = 'items';

    protected static ?string $title = 'Order items';

    public function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('product_name')
                    ->label('Product'),
                Tables\Columns\TextColumn::make('sku_code')
                    ->label('SKU'),
                Tables\Columns\TextColumn::make('quantity'),
                Tables\Columns\TextColumn::make('unit_price')
                    ->money('PKR'),
                Tables\Columns\TextColumn::make('total_price')
                    ->money('PKR'),
                Tables\Columns\TextColumn::make('is_out_of_stock')
                    ->label('Supply')
                    ->badge()
                    ->formatStateUsing(fn (bool $state): string => $state ? 'Out of stock' : 'Supplied')
                    ->color(fn (bool $state): string => $state ? 'danger' : 'success'),
            ])
            ->headerActions([])
            ->actions([
                Tables\Actions\Action::make('markOutOfStock')
                    ->label('Mark out of stock')
                    ->icon('heroicon-o-no-symbol')
                    ->color('danger')
                    ->requiresConfirmation()
                    ->modalHeading('Mark item out of stock')
                    ->modalDescription(function (OrderItem $record): string {
                        $order = $this->getOwnerRecord();
                        $others = 0;

                        if ($order instanceof Order && $record->product_id !== null) {
                            $others = app(OrderService::class)->otherOpenOrdersForProduct(
                                $record->product_id,
                                $order->id,
                            );
                        }

                        $message = "{$record->product_name} will be marked out of stock on this order. Its shop stock will become 0.";

                        if ($others > 0) {
                            $message .= " {$others} other open "
                                .($others === 1 ? 'order still includes' : 'orders still include')
                                .' it. Those orders are not changed.';
                        }

                        return $message;
                    })
                    ->visible(function (OrderItem $record): bool {
                        $order = $this->getOwnerRecord();

                        return $order instanceof Order
                            && in_array($order->order_status, [
                                OrderStatus::Received,
                                OrderStatus::Packed,
                                OrderStatus::OnWay,
                            ], true)
                            && ! $record->is_out_of_stock;
                    })
                    ->action(function (OrderItem $record): void {
                        $order = $this->getOwnerRecord();
                        $admin = auth('admin')->user();

                        if (! $order instanceof Order || ! $admin instanceof Admin) {
                            Notification::make()
                                ->title('Authentication required')
                                ->danger()
                                ->send();

                            return;
                        }

                        try {
                            app(OrderService::class)->markItemOutOfStock($order, $record, $admin);
                        } catch (BusinessException $exception) {
                            Notification::make()
                                ->title('Could not update this item')
                                ->body($exception->getMessage())
                                ->danger()
                                ->send();

                            return;
                        }

                        Notification::make()
                            ->title('Item marked out of stock')
                            ->body("{$record->product_name} shop stock is now 0.")
                            ->success()
                            ->send();
                    }),
            ])
            ->bulkActions([]);
    }

    public function isReadOnly(): bool
    {
        return false;
    }
}
