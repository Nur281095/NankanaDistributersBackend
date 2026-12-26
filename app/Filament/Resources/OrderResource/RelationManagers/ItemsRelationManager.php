<?php

namespace App\Filament\Resources\OrderResource\RelationManagers;

use App\Enums\OrderStatus;
use App\Exceptions\BusinessException;
use App\Filament\Resources\OrderResource;
use App\Models\Admin;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Services\OrderService;
use Closure;
use Filament\Forms;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Gate;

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
            ->headerActions([
                Tables\Actions\Action::make('addItem')
                    ->label('Add item')
                    ->icon('heroicon-o-plus')
                    ->visible(fn (): bool => $this->canEditItems())
                    ->form([
                        Forms\Components\Select::make('product_id')
                            ->label('Product')
                            ->searchable()
                            ->getSearchResultsUsing(fn (string $search): array => Product::query()
                                ->active()
                                ->where(fn ($query) => $query
                                    ->where('name', 'like', "%{$search}%")
                                    ->orWhere('sku_code', 'like', "%{$search}%"))
                                ->orderBy('name')
                                ->limit(50)
                                ->get()
                                ->mapWithKeys(fn (Product $product): array => [$product->id => $this->productLabel($product)])
                                ->all())
                            ->getOptionLabelUsing(function ($value): ?string {
                                $product = Product::query()->find($value);

                                return $product === null ? null : $this->productLabel($product);
                            })
                            ->required(),
                        Forms\Components\TextInput::make('quantity')
                            ->integer()
                            ->minValue(1)
                            ->default(1)
                            ->required(),
                    ])
                    ->action(function (array $data): void {
                        $this->runItemEdit(
                            fn (Order $order, Admin $admin) => app(OrderService::class)
                                ->addItem($order, (int) $data['product_id'], (int) $data['quantity'], $admin),
                            'Item added',
                        );
                    }),
            ])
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
                Tables\Actions\Action::make('editItem')
                    ->label('Edit')
                    ->icon('heroicon-o-pencil-square')
                    ->visible(fn (OrderItem $record): bool => $this->canEditItems() && ! $record->is_out_of_stock)
                    ->fillForm(fn (OrderItem $record): array => [
                        'quantity' => $record->quantity,
                        'unit_price' => $record->unit_price,
                    ])
                    ->form([
                        Forms\Components\TextInput::make('quantity')
                            ->integer()
                            ->minValue(1)
                            ->required(),
                        Forms\Components\TextInput::make('unit_price')
                            ->numeric()
                            ->minValue(0.01)
                            ->prefix('PKR')
                            ->required(),
                    ])
                    ->action(function (OrderItem $record, array $data): void {
                        $this->runItemEdit(
                            fn (Order $order, Admin $admin) => app(OrderService::class)
                                ->updateItem($order, $record, (int) $data['quantity'], (string) $data['unit_price'], $admin),
                            'Item updated',
                        );
                    }),
                Tables\Actions\Action::make('removeItem')
                    ->label('Remove')
                    ->icon('heroicon-o-trash')
                    ->color('danger')
                    ->requiresConfirmation()
                    ->modalHeading('Remove item')
                    ->modalDescription(fn (OrderItem $record): string => "{$record->product_name} will be removed from this order.")
                    ->visible(fn (): bool => $this->canEditItems())
                    ->action(function (OrderItem $record): void {
                        $this->runItemEdit(
                            fn (Order $order, Admin $admin) => app(OrderService::class)
                                ->removeItem($order, $record, $admin),
                            'Item removed',
                        );
                    }),
            ])
            ->bulkActions([]);
    }

    private function canEditItems(): bool
    {
        $order = $this->getOwnerRecord();
        $admin = auth('admin')->user();

        return $order instanceof Order
            && $admin instanceof Admin
            && Gate::forUser($admin)->allows('correct', $order)
            && app(OrderService::class)->itemsEditable($order);
    }

    private function productLabel(Product $product): string
    {
        return "{$product->name} ({$product->sku_code}), stock {$product->stock_quantity}";
    }

    private function runItemEdit(Closure $edit, string $successTitle): void
    {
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
            $edit($order, $admin);
        } catch (BusinessException $exception) {
            Notification::make()
                ->title('Could not change the items')
                ->body($exception->getMessage())
                ->danger()
                ->send();

            return;
        }

        Notification::make()
            ->title($successTitle)
            ->success()
            ->send();

        // Reload so the order form does not keep the old totals and save them back.
        $this->redirect(OrderResource::getUrl('edit', ['record' => $order]));
    }

    public function isReadOnly(): bool
    {
        return false;
    }
}
