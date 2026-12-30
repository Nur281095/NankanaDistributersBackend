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
use App\Services\PhoneVerificationService;
use Filament\Facades\Filament;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Infolists;
use Filament\Infolists\Infolist;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use Illuminate\Support\Facades\Gate;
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

    public static function phoneVerificationLabel(User $user): string
    {
        if ($user->phone_verified_at === null) {
            return 'Unverified';
        }

        $method = match ($user->phone_verified_method) {
            'whatsapp' => 'WhatsApp',
            'firebase' => 'Firebase',
            default => $user->phone_verified_method,
        };

        return $method === null ? 'Verified' : "Verified ({$method})";
    }

    private static function canManagePhoneVerification(User $user): bool
    {
        return Gate::forUser(Filament::auth()->user())->allows('managePhoneVerification', $user);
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
                Forms\Components\Section::make('Last phone verification attempt')
                    ->columns(3)
                    ->schema([
                        Forms\Components\Placeholder::make('last_attempt_at')
                            ->label('Time')
                            ->content(fn (User $record): string => app(PhoneVerificationService::class)
                                ->lastAttempt($record)?->updated_at?->format('M j, Y H:i:s') ?? '—'),
                        Forms\Components\Placeholder::make('last_attempt_sender')
                            ->label('Sender phone')
                            ->content(fn (User $record): string => app(PhoneVerificationService::class)
                                ->lastAttempt($record)?->sender_phone ?? '—'),
                        Forms\Components\Placeholder::make('last_attempt_failure')
                            ->label('Failure reason')
                            ->content(fn (User $record): string => Str::headline(app(PhoneVerificationService::class)
                                ->lastAttempt($record)?->failure_reason ?? '') ?: '—'),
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
                Infolists\Components\Section::make('Phone verification')
                    ->columns(2)
                    ->schema([
                        Infolists\Components\TextEntry::make('phone_verification')
                            ->label('Status')
                            ->badge()
                            ->state(fn (User $record): string => self::phoneVerificationLabel($record))
                            ->color(fn (User $record): string => $record->phone_verified_at === null ? 'gray' : 'success'),
                        Infolists\Components\TextEntry::make('last_attempt_at')
                            ->label('Last attempt')
                            ->state(fn (User $record) => app(PhoneVerificationService::class)->lastAttempt($record)?->updated_at)
                            ->dateTime()
                            ->placeholder('—'),
                        Infolists\Components\TextEntry::make('last_attempt_sender')
                            ->label('Sender phone')
                            ->state(fn (User $record): ?string => app(PhoneVerificationService::class)->lastAttempt($record)?->sender_phone)
                            ->placeholder('—'),
                        Infolists\Components\TextEntry::make('last_attempt_failure')
                            ->label('Failure reason')
                            ->state(fn (User $record): ?string => app(PhoneVerificationService::class)->lastAttempt($record)?->failure_reason)
                            ->formatStateUsing(fn (string $state): string => Str::headline($state))
                            ->placeholder('—'),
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
                Tables\Columns\TextColumn::make('phone_verification')
                    ->label('Phone verified')
                    ->badge()
                    ->state(fn (User $record): string => self::phoneVerificationLabel($record))
                    ->color(fn (User $record): string => $record->phone_verified_at === null ? 'gray' : 'success'),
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
                Tables\Filters\TernaryFilter::make('phone_verification')
                    ->label('Phone verification')
                    ->trueLabel('Verified')
                    ->falseLabel('Unverified')
                    ->queries(
                        true: fn (Builder $query): Builder => $query->whereNotNull('phone_verified_at'),
                        false: fn (Builder $query): Builder => $query->whereNull('phone_verified_at'),
                        blank: fn (Builder $query): Builder => $query,
                    ),
                Tables\Filters\TrashedFilter::make(),
            ])
            ->actions([
                Tables\Actions\ViewAction::make(),
                Tables\Actions\EditAction::make()
                    ->label('Update status'),
                Tables\Actions\Action::make('markPhoneVerified')
                    ->label('Mark verified')
                    ->icon('heroicon-o-check-badge')
                    ->color('success')
                    ->visible(fn (User $record): bool => $record->phone_verified_at === null && filled($record->phone))
                    ->authorize(fn (User $record): bool => self::canManagePhoneVerification($record))
                    ->requiresConfirmation()
                    ->modalDescription(fn (User $record): string => "Mark {$record->phone} as verified without a WhatsApp message?")
                    ->action(function (User $record): void {
                        app(PhoneVerificationService::class)->markVerified($record);
                        Notification::make()->title('Phone marked verified')->success()->send();
                    }),
                Tables\Actions\Action::make('removePhoneVerification')
                    ->label('Remove verification')
                    ->icon('heroicon-o-x-circle')
                    ->color('danger')
                    ->visible(fn (User $record): bool => $record->phone_verified_at !== null)
                    ->authorize(fn (User $record): bool => self::canManagePhoneVerification($record))
                    ->requiresConfirmation()
                    ->modalDescription('The customer will need to verify their phone again.')
                    ->action(function (User $record): void {
                        app(PhoneVerificationService::class)->removeVerification($record);
                        Notification::make()->title('Phone verification removed')->success()->send();
                    }),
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
