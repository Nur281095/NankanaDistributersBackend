<?php

namespace App\Filament\Resources;

use App\Filament\Forms\Components\PublicImageUpload;
use App\Filament\Resources\RewardResource\Pages;
use App\Models\Reward;
use App\Services\SettingsService;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;

class RewardResource extends Resource
{
    protected static ?string $model = Reward::class;

    protected static ?string $navigationIcon = 'heroicon-o-gift';

    protected static ?string $navigationGroup = 'Marketing';

    protected static ?int $navigationSort = 4;

    protected static ?string $recordTitleAttribute = 'name';

    public static function form(Form $form): Form
    {
        return $form
            ->schema([
                Forms\Components\Section::make('Reward details')
                    ->columns(2)
                    ->schema([
                        Forms\Components\TextInput::make('name')
                            ->required()
                            ->maxLength(255),
                        Forms\Components\Select::make('product_id')
                            ->label('Linked product')
                            ->relationship('product', 'name')
                            ->searchable()
                            ->preload()
                            ->helperText('Optional. Redeeming the gift takes one from this product\'s stock.'),
                        Forms\Components\TextInput::make('points')
                            ->label('Points needed')
                            ->integer()
                            ->minValue(1)
                            ->maxValue(1000000)
                            ->required()
                            ->live(onBlur: true),
                        Forms\Components\TextInput::make('cost_price')
                            ->label('Cost price')
                            ->prefix('Rs')
                            ->numeric()
                            ->minValue(0)
                            ->maxValue(99999999)
                            ->default(0)
                            ->required()
                            ->live(onBlur: true),
                        Forms\Components\Placeholder::make('cost_warning')
                            ->label('Warning')
                            ->content(fn (Forms\Get $get): string => (string) self::costWarning($get('points'), $get('cost_price')))
                            ->visible(fn (Forms\Get $get): bool => self::costWarning($get('points'), $get('cost_price')) !== null)
                            ->columnSpanFull(),
                        PublicImageUpload::make('image')
                            ->directory('loyalty/rewards')
                            ->columnSpanFull(),
                        Forms\Components\TextInput::make('sort_order')
                            ->integer()
                            ->minValue(0)
                            ->default(0)
                            ->required()
                            ->helperText('Lower numbers appear first in the list.'),
                        Forms\Components\Toggle::make('is_active')
                            ->label('Active')
                            ->default(true),
                    ]),
            ]);
    }

    /** A warning only: the admin may still save a gift that costs more than its points are worth. */
    public static function costWarning(mixed $points, mixed $costPrice): ?string
    {
        if (! is_numeric($points) || ! is_numeric($costPrice)) {
            return null;
        }

        $worth = (int) $points * app(SettingsService::class)->pointsRedeemValue();

        return (float) $costPrice > $worth
            ? 'Cost price Rs '.number_format((float) $costPrice, 2).' is more than these points are worth (Rs '.number_format($worth).').'
            : null;
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('sort_order')
            ->columns([
                Tables\Columns\TextColumn::make('sort_order')
                    ->label('#')
                    ->sortable(),
                Tables\Columns\ImageColumn::make('image')
                    ->disk('public')
                    ->visibility('public')
                    ->checkFileExistence(false),
                Tables\Columns\TextColumn::make('name')
                    ->searchable()
                    ->sortable(),
                Tables\Columns\TextColumn::make('points')
                    ->numeric()
                    ->sortable(),
                Tables\Columns\TextColumn::make('cost_price')
                    ->money('PKR')
                    ->sortable()
                    ->description(fn (Reward $record): ?string => self::costWarning($record->points, $record->cost_price) === null
                        ? null
                        : 'Above points value'),
                Tables\Columns\TextColumn::make('product.name')
                    ->label('Product')
                    ->placeholder('—'),
                Tables\Columns\IconColumn::make('is_active')
                    ->label('Active')
                    ->boolean(),
            ])
            ->filters([
                Tables\Filters\TernaryFilter::make('is_active')
                    ->label('Active'),
            ])
            ->actions([
                Tables\Actions\EditAction::make(),
                Tables\Actions\DeleteAction::make(),
            ])
            ->bulkActions([]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListRewards::route('/'),
            'create' => Pages\CreateReward::route('/create'),
            'edit' => Pages\EditReward::route('/{record}/edit'),
        ];
    }
}
