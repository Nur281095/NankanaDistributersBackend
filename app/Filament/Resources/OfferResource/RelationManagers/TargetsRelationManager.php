<?php

namespace App\Filament\Resources\OfferResource\RelationManagers;

use App\Enums\OfferTargetType;
use App\Filament\Support\OfferFormHelper;
use App\Models\OfferTarget;
use Filament\Forms\Form;
use Filament\Forms\Get;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Unique;

class TargetsRelationManager extends RelationManager
{
    protected static string $relationship = 'targets';

    protected static ?string $title = 'Offer targets';

    public function form(Form $form): Form
    {
        return $form
            ->schema([
                OfferFormHelper::targetTypeField(),
                OfferFormHelper::targetIdField()
                    ->unique(
                        table: OfferTarget::class,
                        column: 'target_id',
                        ignoreRecord: true,
                        modifyRuleUsing: function (Unique $rule, Get $get): Unique {
                            return $rule
                                ->where('offer_id', $this->getOwnerRecord()->getKey())
                                ->where('target_type', (string) $get('target_type'));
                        },
                    )
                    ->validationMessages([
                        'unique' => 'This target is already attached to the offer.',
                    ]),
            ]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('target_type')
                    ->badge()
                    ->formatStateUsing(fn (OfferTargetType $state): string => Str::headline($state->value)),
                Tables\Columns\TextColumn::make('target_label')
                    ->label('Target')
                    ->state(fn ($record): string => OfferFormHelper::targetLabel(
                        $record->target_type,
                        $record->target_id,
                    )),
                Tables\Columns\TextColumn::make('created_at')
                    ->dateTime()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->headerActions([
                Tables\Actions\CreateAction::make(),
            ])
            ->actions([
                Tables\Actions\EditAction::make(),
                Tables\Actions\DeleteAction::make(),
            ])
            ->bulkActions([
                Tables\Actions\BulkActionGroup::make([
                    Tables\Actions\DeleteBulkAction::make(),
                ]),
            ]);
    }
}
