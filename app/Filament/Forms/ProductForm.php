<?php

namespace App\Filament\Forms;

use App\Enums\CatalogStatus;
use App\Filament\Forms\Components\PublicImageUpload;
use App\Services\SettingsService;
use Filament\Forms;
use Filament\Forms\Components\Component;
use Filament\Forms\Get;
use Filament\Forms\Set;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

final class ProductForm
{
    /**
     * Shared product fields for ProductResource and Brand → Products.
     *
     * @return list<Component>
     */
    public static function schema(bool $includeCatalogPlacement = true): array
    {
        $sections = [];

        if ($includeCatalogPlacement) {
            $sections[] = Forms\Components\Section::make('Catalog placement')
                ->columns(2)
                ->schema([
                    Forms\Components\Select::make('company_id')
                        ->relationship('company', 'name')
                        ->searchable()
                        ->preload()
                        ->required()
                        ->live()
                        ->afterStateUpdated(fn (Set $set) => $set('brand_id', null)),
                    Forms\Components\Select::make('brand_id')
                        ->relationship(
                            name: 'brand',
                            titleAttribute: 'name',
                            modifyQueryUsing: fn (Builder $query, Get $get): Builder => $query
                                ->when(
                                    filled($get('company_id')),
                                    fn (Builder $builder): Builder => $builder->where('company_id', $get('company_id')),
                                ),
                        )
                        ->searchable()
                        ->preload()
                        ->required()
                        ->disabled(fn (Get $get): bool => blank($get('company_id'))),
                ]);
        }

        $sections[] = Forms\Components\Section::make('Product details')
            ->columns(2)
            ->schema([
                Forms\Components\TextInput::make('name')
                    ->required()
                    ->maxLength(255),
                Forms\Components\TextInput::make('sku_code')
                    ->label('SKU')
                    ->required()
                    ->maxLength(100)
                    ->alphaDash()
                    ->helperText('SKU can be reused across products.'),
                Forms\Components\TextInput::make('unit')
                    ->maxLength(50),
                Forms\Components\TextInput::make('sort_order')
                    ->numeric()
                    ->minValue(0)
                    ->default(0)
                    ->required()
                    ->helperText('Lower numbers appear first in the list.'),
                Forms\Components\Textarea::make('description')
                    ->rows(4)
                    ->columnSpanFull(),
                PublicImageUpload::make('image')
                    ->label('Primary image')
                    ->directory('catalog/products')
                    ->columnSpanFull(),
            ]);

        $sections[] = Forms\Components\Section::make('Pricing')
            ->description('Customer prices are optional: when empty, the customer markup is added to the shop price. Purchase price is admin-only and never exposed on the customer API.')
            ->columns(2)
            ->schema([
                Forms\Components\Toggle::make('is_on_sale')
                    ->label('On sale')
                    ->default(false)
                    ->live()
                    ->afterStateUpdated(function (Set $set, bool $state): void {
                        if (! $state) {
                            $set('sale_price', null);
                        }
                    })
                    ->helperText('Only enabled products appear in the On Sale section.')
                    ->columnSpanFull(),
                Forms\Components\TextInput::make('regular_price')
                    ->label('Shop price')
                    ->numeric()
                    ->required()
                    ->prefix('PKR')
                    ->minValue(0)
                    ->step(0.01)
                    ->live(onBlur: true),
                Forms\Components\TextInput::make('sale_price')
                    ->label('Shop sale price')
                    ->numeric()
                    ->required(fn (Get $get): bool => (bool) $get('is_on_sale'))
                    ->visible(fn (Get $get): bool => (bool) $get('is_on_sale'))
                    ->prefix('PKR')
                    ->minValue(0)
                    ->step(0.01)
                    ->lt('regular_price')
                    ->live(onBlur: true)
                    ->helperText('Must be lower than the shop price.'),
                Forms\Components\TextInput::make('customer_price')
                    ->numeric()
                    ->prefix('PKR')
                    ->minValue(0)
                    ->step(0.01)
                    ->gte('regular_price')
                    ->live(onBlur: true)
                    ->dehydrateStateUsing(fn (mixed $state): mixed => filled($state) ? $state : null)
                    ->helperText('Cannot be lower than the shop price.'),
                Forms\Components\TextInput::make('customer_sale_price')
                    ->numeric()
                    ->prefix('PKR')
                    ->minValue(0)
                    ->step(0.01)
                    ->rules([fn (Get $get): \Closure => function (string $attribute, mixed $value, \Closure $fail) use ($get): void {
                        $price = $get('customer_price');

                        if (blank($price)) {
                            $fail('Enter a customer price before adding a customer sale price.');
                        } elseif ((float) $value >= (float) $price) {
                            $fail('The customer sale price must be lower than the customer price.');
                        }
                    }])
                    ->live(onBlur: true)
                    ->dehydrateStateUsing(fn (mixed $state): mixed => filled($state) ? $state : null)
                    ->helperText('Must be lower than the customer price. Customers never pay less than shops.'),
                Forms\Components\TextInput::make('purchase_price')
                    ->numeric()
                    ->prefix('PKR')
                    ->minValue(0)
                    ->step(0.01)
                    ->live(onBlur: true)
                    ->columnSpanFull(),
                Forms\Components\Placeholder::make('shop_margin')
                    ->content(fn (Get $get): string => self::margin(self::shopSellingPrice($get), $get('purchase_price'))),
                Forms\Components\Placeholder::make('customer_margin')
                    ->content(fn (Get $get): string => self::margin(self::customerSellingPrice($get), $get('purchase_price'))),
                Forms\Components\Placeholder::make('markup_customer_price')
                    ->label('Customer price from markup')
                    ->content(function (Get $get): string {
                        $derived = self::markupPrice($get('regular_price'));

                        if ($derived === null) {
                            return 'No markup price: without a customer price, this product is hidden from customers.';
                        }

                        $markup = app(SettingsService::class)->customerMarkupPercent();

                        return 'PKR '.number_format($derived, 2)." (shop price + {$markup}%)"
                            .(filled($get('customer_price')) ? ', not used while a customer price is set' : '');
                    })
                    ->columnSpanFull(),
            ]);

        $sections[] = Forms\Components\Section::make('Inventory & visibility')
            ->columns(3)
            ->schema([
                Forms\Components\TextInput::make('stock_quantity')
                    ->numeric()
                    ->required()
                    ->minValue(0)
                    ->default(0),
                Forms\Components\TextInput::make('low_stock_threshold')
                    ->numeric()
                    ->required()
                    ->minValue(0)
                    ->default(10),
                Forms\Components\Select::make('status')
                    ->enum(CatalogStatus::class)
                    ->options(collect(CatalogStatus::cases())->mapWithKeys(
                        fn (CatalogStatus $status): array => [$status->value => Str::headline($status->value)]
                    )->all())
                    ->required()
                    ->default(CatalogStatus::Active),
                Forms\Components\Toggle::make('is_featured')
                    ->default(false)
                    ->helperText('Shows this product in the Featured home section.'),
                Forms\Components\Toggle::make('is_new_arrival')
                    ->label('New arrival')
                    ->default(false)
                    ->helperText('Shows this product in the New Arrivals home section.'),
                Forms\Components\Toggle::make('is_suggested')
                    ->default(false)
                    ->helperText('Shows this product in Suggested for You on the mobile search screen.'),
            ]);

        $sections[] = Forms\Components\Section::make('Packing (carton / box)')
            ->description('Optional shortcut for adding multiple pieces at once. Stock and orders remain in pieces.')
            ->columns(2)
            ->schema([
                Forms\Components\TextInput::make('items_per_carton')
                    ->label('Items per carton')
                    ->integer()
                    ->minValue(2)
                    ->required(fn (Get $get): bool => filled($get('pack_label')))
                    ->live(onBlur: true)
                    ->afterStateUpdated(function (Get $get, Set $set, mixed $state): void {
                        if (blank($state)) {
                            $set('pack_label', null);

                            return;
                        }

                        if (blank($get('pack_label'))) {
                            $set('pack_label', 'Carton');
                        }
                    })
                    ->helperText('Enter the number of pieces in one pack. For example, 2 cartons × 12 items per carton = 24 pieces in the cart. Leave empty if this product is sold only as single items.'),
                Forms\Components\Select::make('pack_label')
                    ->label('Pack name')
                    ->options([
                        'Carton' => 'Carton',
                        'Box' => 'Box',
                        'Case' => 'Case',
                    ])
                    ->required(fn (Get $get): bool => filled($get('items_per_carton')))
                    ->visible(fn (Get $get): bool => filled($get('items_per_carton'))),
            ]);

        return $sections;
    }

    /** Shop price with the customer markup, or null when there is no markup. */
    public static function markupPrice(mixed $shopPrice): ?float
    {
        $markup = (float) app(SettingsService::class)->customerMarkupPercent();

        return $markup > 0 && is_numeric($shopPrice)
            ? round((float) $shopPrice * (100 + $markup) / 100, 2)
            : null;
    }

    private static function shopSellingPrice(Get $get): ?float
    {
        $regular = $get('regular_price');

        if (! is_numeric($regular)) {
            return null;
        }

        $sale = $get('is_on_sale') ? $get('sale_price') : null;

        return is_numeric($sale) ? min((float) $sale, (float) $regular) : (float) $regular;
    }

    private static function customerSellingPrice(Get $get): ?float
    {
        $shop = self::shopSellingPrice($get);

        if ($shop === null) {
            return null;
        }

        $price = $get('customer_price');

        if (! is_numeric($price)) {
            return self::markupPrice($shop);
        }

        $sale = $get('customer_sale_price');

        return max($shop, is_numeric($sale) ? min((float) $sale, (float) $price) : (float) $price);
    }

    private static function margin(?float $price, mixed $purchase): string
    {
        if ($price === null || ! is_numeric($purchase)) {
            return '—';
        }

        $margin = $price - (float) $purchase;
        $percent = $price > 0 ? ' ('.number_format($margin / $price * 100, 1).'%)' : '';

        return 'PKR '.number_format($margin, 2).$percent;
    }
}
