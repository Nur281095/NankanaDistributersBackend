<?php

namespace App\Filament\Resources;

use App\Enums\AccountType;
use App\Enums\ShopVerificationStatus;
use App\Enums\UserStatus;
use App\Filament\Resources\UserResource\Pages;
use App\Filament\Resources\UserResource\RelationManagers;
use App\Filament\Support\CustomerIdentity;
use App\Models\User;
use App\Services\LoyaltyService;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Infolists;
use Filament\Infolists\Infolist;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use Illuminate\Support\Str;

class UserResource extends Resource
{
    protected static ?string $model = User::class;

    protected static ?string $navigationIcon = 'heroicon-o-users';

    protected static ?string $navigationGroup = 'Customers';

    protected static ?int $navigationSort = 1;

    protected static ?string $navigationLabel = 'Customers';

    protected static ?string $modelLabel = 'customer';

    protected static ?string $recordTitleAttribute = 'name';

    /**
     * @return array<string, string>
     */
    public static function accountTypeOptions(): array
    {
        return collect(AccountType::cases())->mapWithKeys(
            fn (AccountType $type): array => [$type->value => Str::headline($type->value)]
        )->all();
    }

    public static function accountTypeColor(AccountType $type): string
    {
        return match ($type) {
            AccountType::Shop => 'info',
            AccountType::Customer => 'warning',
        };
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function form(Form $form): Form
    {
        return $form
            ->schema([
                Forms\Components\Placeholder::make('customer_identity')
                    ->hiddenLabel()
                    ->content(fn (User $record): Htmlable => CustomerIdentity::title($record)),
                Forms\Components\Section::make('Account status')
                    ->schema([
                        Forms\Components\Select::make('status')
                            ->enum(UserStatus::class)
                            ->options(collect(UserStatus::cases())->mapWithKeys(
                                fn (UserStatus $status): array => [$status->value => Str::headline($status->value)]
                            )->all())
                            ->required()
                            ->native(false),
                    ]),
            ]);
    }

    public static function infolist(Infolist $infolist): Infolist
    {
        return $infolist
            ->schema([
                Infolists\Components\Section::make('Customer profile')
                    ->columns(2)
                    ->schema([
                        CustomerIdentity::entry('name')->label('Customer')->columnSpanFull(),
                        Infolists\Components\TextEntry::make('phone'),
                        Infolists\Components\TextEntry::make('account_type')
                            ->badge()
                            ->color(fn (AccountType $state): string => self::accountTypeColor($state))
                            ->formatStateUsing(fn (AccountType $state): string => Str::headline($state->value)),
                        Infolists\Components\TextEntry::make('email')
                            ->placeholder('—'),
                        Infolists\Components\TextEntry::make('status')
                            ->badge()
                            ->color(fn (UserStatus $state): string => match ($state) {
                                UserStatus::Active => 'success',
                                UserStatus::Inactive => 'gray',
                                UserStatus::Blocked => 'danger',
                            })
                            ->formatStateUsing(fn (UserStatus $state): string => Str::headline($state->value)),
                        Infolists\Components\TextEntry::make('shop_verification_status')
                            ->label('Shop verification')
                            ->badge()
                            ->color(fn (ShopVerificationStatus $state): string => ShopVerificationResource::statusColor($state))
                            ->formatStateUsing(fn (ShopVerificationStatus $state): string => Str::headline($state->value)),
                        Infolists\Components\TextEntry::make('shop_verified_at')
                            ->label('Shop verified at')
                            ->dateTime()
                            ->placeholder('—'),
                        Infolists\Components\TextEntry::make('orders_count')
                            ->label('Orders')
                            ->state(fn (User $record): int => $record->orders()->count()),
                        Infolists\Components\TextEntry::make('addresses_count')
                            ->label('Saved addresses')
                            ->state(fn (User $record): int => $record->addresses()->count()),
                        Infolists\Components\TextEntry::make('created_at')
                            ->dateTime(),
                        Infolists\Components\TextEntry::make('updated_at')
                            ->dateTime(),
                    ]),
                Infolists\Components\Section::make('Loyalty points')
                    ->visible(fn (User $record): bool => $record->account_type === AccountType::Shop)
                    ->schema([
                        Infolists\Components\TextEntry::make('points_balance')
                            ->label('Balance')
                            ->state(fn (User $record): int => app(LoyaltyService::class)->balance($record)),
                    ]),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('created_at', 'desc')
            ->columns([
                CustomerIdentity::column('name')
                    ->label('Customer')
                    ->searchable(['name', 'shop_name', 'area'])
                    ->sortable(),
                Tables\Columns\TextColumn::make('phone')
                    ->searchable()
                    ->sortable(),
                Tables\Columns\TextColumn::make('account_type')
                    ->badge()
                    ->color(fn (AccountType $state): string => self::accountTypeColor($state))
                    ->formatStateUsing(fn (AccountType $state): string => Str::headline($state->value))
                    ->sortable(),
                Tables\Columns\TextColumn::make('email')
                    ->searchable()
                    ->toggleable(isToggledHiddenByDefault: true),
                Tables\Columns\TextColumn::make('status')
                    ->badge()
                    ->color(fn (UserStatus $state): string => match ($state) {
                        UserStatus::Active => 'success',
                        UserStatus::Inactive => 'gray',
                        UserStatus::Blocked => 'danger',
                    })
                    ->formatStateUsing(fn (UserStatus $state): string => Str::headline($state->value)),
                Tables\Columns\TextColumn::make('shop_verification_status')
                    ->label('Shop verification')
                    ->badge()
                    ->color(fn (ShopVerificationStatus $state): string => ShopVerificationResource::statusColor($state))
                    ->formatStateUsing(fn (ShopVerificationStatus $state): string => Str::headline($state->value))
                    ->sortable(),
                Tables\Columns\TextColumn::make('orders_count')
                    ->counts('orders')
                    ->label('Orders')
                    ->sortable(),
                Tables\Columns\TextColumn::make('addresses_count')
                    ->counts('addresses')
                    ->label('Addresses')
                    ->sortable(),
                Tables\Columns\TextColumn::make('created_at')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('status')
                    ->options(collect(UserStatus::cases())->mapWithKeys(
                        fn (UserStatus $status): array => [$status->value => Str::headline($status->value)]
                    )->all()),
                Tables\Filters\SelectFilter::make('account_type')
                    ->options(self::accountTypeOptions()),
                Tables\Filters\SelectFilter::make('shop_verification_status')
                    ->label('Shop verification')
                    ->options(collect(ShopVerificationStatus::cases())
                        ->reject(fn (ShopVerificationStatus $status): bool => $status === ShopVerificationStatus::Approved)
                        ->mapWithKeys(fn (ShopVerificationStatus $status): array => [$status->value => Str::headline($status->value)])
                        ->all()),
                Tables\Filters\TrashedFilter::make(),
            ])
            ->actions([
                Tables\Actions\ViewAction::make(),
                Tables\Actions\EditAction::make()
                    ->label('Update status'),
                Tables\Actions\DeleteAction::make(),
            ])
            ->bulkActions([
                Tables\Actions\BulkActionGroup::make([
                    Tables\Actions\DeleteBulkAction::make(),
                ]),
            ]);
    }

    public static function getRelations(): array
    {
        return [
            RelationManagers\AddressesRelationManager::class,
            RelationManagers\PointTransactionsRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListUsers::route('/'),
            'view' => Pages\ViewUser::route('/{record}'),
            'edit' => Pages\EditUser::route('/{record}/edit'),
        ];
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->withoutGlobalScopes([
                SoftDeletingScope::class,
            ]);
    }

    public static function getGloballySearchableAttributes(): array
    {
        return ['name', 'shop_name', 'area', 'phone', 'email'];
    }

    public static function getGlobalSearchResultTitle(Model $record): string|Htmlable
    {
        return CustomerIdentity::title($record);
    }
}
