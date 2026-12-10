<?php

namespace App\Filament\Pages;

use App\Actions\PostSale;
use App\Enums\PaymentMethod;
use App\Enums\ShopRole;
use App\Models\Product;
use App\Models\ShopSetting;
use App\Models\User;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;

class RecordSale extends Page
{
    protected static string | \UnitEnum | null $navigationGroup = \App\Filament\SidebarGroups::SALES;

    protected static string | \BackedEnum | null $navigationIcon = \Filament\Support\Icons\Heroicon::OutlinedShoppingCart;

    protected static ?int $navigationSort = 10;

    protected static ?string $navigationLabel = 'Record Sale';

    protected string $view = 'filament.pages.record-sale';

    public ?array $data = [];

    #[Locked]
    public string $submissionId;

    #[Locked]
    public ?int $receiptSaleId = null;

    public static function canAccess(): bool
    {
        $actor = filament()->auth()->user();

        return $actor instanceof User && $actor->is_active
            && in_array($actor->role, [ShopRole::Owner, ShopRole::Shopkeeper], true);
    }

    public function mount(): void
    {
        abort_unless(static::canAccess(), 403);
        $this->resetEntry();
    }

    private function resetEntry(): void
    {
        $this->submissionId = (string) Str::uuid();
        $timezone = ShopSetting::find(ShopSetting::ID)?->timezone;
        $this->form->fill($timezone ? ['local_time' => now($timezone)->format('Y-m-d H:i'), 'lines' => [[]]] : null);
    }

    public function form(Schema $schema): Schema
    {
        return $schema->components([
            Select::make('payment_method')->label('Declared payment method')->options(PaymentMethod::options())->required(),
            TextInput::make('local_time')->label('Date and time (YYYY-MM-DD HH:mm)')->required()
                ->helperText(fn () => 'Shop timezone: '.(ShopSetting::find(ShopSetting::ID)?->timezone ?? 'not configured')),
            Repeater::make('lines')->label('Items sold')->minItems(1)->maxItems(50)->defaultItems(1)->schema([
                Select::make('product_id')->label('Product')->options(fn () => Product::query()->where('is_active', true)
                    ->orderBy('name')->get()->mapWithKeys(fn (Product $p) => [$p->id => "$p->name ($p->sku)"])->all())
                    ->searchable()->required()->live()
                    ->afterStateUpdated(fn (Set $set, $state) => $set('unit_price_minor', Product::find($state)?->sale_price_minor)),
                TextInput::make('quantity')->integer()->minValue(1)->maxValue(1000000)->required()->default(1),
                TextInput::make('unit_price_minor')->label('Selling price (minor units)')->integer()->minValue(0)->maxValue(999999999999)->required(),
            ])->columns(3),
        ])->statePath('data');
    }

    public function save(PostSale $action): void
    {
        abort_unless(static::canAccess(), 403);
        try {
            $state = $this->form->getState();
            $state['lines'] = array_values($state['lines']);
            $sale = $action->handle(filament()->auth()->user(), $state + ['submission_id' => $this->submissionId]);
        } catch (ValidationException $exception) {
            throw ValidationException::withMessages(collect($exception->errors())->mapWithKeys(
                fn ($errors, $key) => [str_starts_with($key, 'lines.') ? 'data.lines' : 'data.'.$key => $errors],
            )->all());
        }

        $this->resetEntry();
        $this->receiptSaleId = $sale->id;
        Notification::make()->title("Sale {$sale->reference} recorded")->success()->send();
    }
}
