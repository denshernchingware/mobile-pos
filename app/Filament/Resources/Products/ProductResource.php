<?php

namespace App\Filament\Resources\Products;

use App\Actions\SaveProduct;
use App\Filament\Resources\Products\Pages\ManageProducts;
use App\Models\Product;
use App\Models\ShopSetting;
use Filament\Actions\EditAction;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Validation\ValidationException;

class ProductResource extends Resource
{
    protected static string | \UnitEnum | null $navigationGroup = \App\Filament\SidebarGroups::STOCK;

    protected static string | \BackedEnum | null $navigationIcon = \Filament\Support\Icons\Heroicon::OutlinedCube;

    protected static ?int $navigationSort = 10;

    protected static ?string $navigationLabel = 'Products';

    protected static ?string $model = Product::class;

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('sku')->label('SKU')->required()->maxLength(64),
            TextInput::make('name')->required()->maxLength(160),
            TextInput::make('unit')->required()->maxLength(40)->placeholder('Each, pack, bottle'),
            TextInput::make('sale_price_minor')->label('Default sale price (minor units)')->integer()->minValue(0)
                ->maxValue(999999999999)->required()
                ->helperText(fn (): string => 'Use whole minor units. For a two-decimal currency, 1250 means 12.50. Configured currency: '.(ShopSetting::find(ShopSetting::ID)?->currency ?? 'not set').'.'),
            TextInput::make('low_stock_threshold')->integer()->minValue(0)->maxValue(2147483647)->default(0)->required(),
            Toggle::make('is_active')->label('Active')->default(true)->helperText('Turn off to archive this product.'),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('sku')->label('SKU')->searchable()->sortable(),
            TextColumn::make('name')->searchable()->sortable(),
            TextColumn::make('unit'),
            TextColumn::make('stock_movements_sum_quantity_delta')->sum('stockMovements', 'quantity_delta')
                ->label('Stock Balance')->placeholder('Not opened'),
            TextColumn::make('sale_price_minor')->label('Sale price (minor units)')->numeric(decimalPlaces: 0),
            TextColumn::make('low_stock_threshold')->numeric(decimalPlaces: 0),
            IconColumn::make('is_active')->boolean()->label('Active'),
        ])->filters([
            TernaryFilter::make('is_active')->label('Status')->trueLabel('Active')->falseLabel('Archived'),
        ])->recordActions([
            EditAction::make()->using(fn (Product $record, array $data, ManageProducts $livewire): Product => self::saveProduct($livewire, $data, $record)),
        ]);
    }

    public static function saveProduct(ManageProducts $livewire, array $data, ?Product $product = null): Product
    {
        try {
            return app(SaveProduct::class)->handle(filament()->auth()->user(), $data, $product);
        } catch (ValidationException $exception) {
            throw ValidationException::withMessages(collect($exception->errors())->mapWithKeys(
                fn ($errors, $field) => ['mountedActions.'.(count((array) $livewire->mountedActions) - 1).'.data.'.$field => $errors],
            )->all());
        }
    }

    public static function getPages(): array
    {
        return ['index' => ManageProducts::route('/')];
    }
}
