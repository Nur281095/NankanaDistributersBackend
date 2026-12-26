<?php

namespace App\Filament\Resources\UserResource\RelationManagers;

use App\Enums\AccountType;
use App\Enums\PointTransactionType;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class PointTransactionsRelationManager extends RelationManager
{
    protected static string $relationship = 'pointTransactions';

    protected static ?string $title = 'Points history';

    protected $listeners = ['pointsAdjusted' => '$refresh'];

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return $ownerRecord->account_type === AccountType::Shop;
    }

    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn ($query) => $query->with('admin')->orderByDesc('id'))
            ->columns([
                Tables\Columns\TextColumn::make('created_at')
                    ->label('Date')
                    ->dateTime(),
                Tables\Columns\TextColumn::make('type')
                    ->badge()
                    ->formatStateUsing(fn (PointTransactionType $state): string => Str::headline($state->value)),
                Tables\Columns\TextColumn::make('points')
                    ->color(fn (int $state): string => $state < 0 ? 'danger' : 'success'),
                Tables\Columns\TextColumn::make('note')
                    ->wrap()
                    ->placeholder('—'),
                Tables\Columns\TextColumn::make('admin.name')
                    ->label('Admin')
                    ->placeholder('—'),
            ])
            ->headerActions([])
            ->actions([])
            ->bulkActions([]);
    }

    public function isReadOnly(): bool
    {
        return true;
    }
}
