<?php

namespace App\Filament\Pages;

use App\Actions\PostStockReceipt;
use App\Enums\ShopRole;
use App\Models\Product;
use App\Models\Purchase;
use App\Models\ShopSetting;
use App\Models\User;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;

class ReceiveStock extends Page
{
    protected static string | \UnitEnum | null $navigationGroup = \App\Filament\SidebarGroups::STOCK;

    protected static string | \BackedEnum | null $navigationIcon = \Filament\Support\Icons\Heroicon::OutlinedTruck;

    protected static ?int $navigationSort = 30;

    protected static ?string $navigationLabel = 'Receive Stock';

    protected string $view = 'filament.pages.receive-stock';

    public ?array $data = [];

    #[Locked]
    public string $submissionId;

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
        $this->form->fill();
    }

    public function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('reference')->label('Receipt reference')->required()->maxLength(100),
            Select::make('purchase_id')->label('Linked purchase (optional)')->searchable()
                ->options(fn () => Purchase::query()->whereDoesntHave('voidRecord')->with('supplier')->latest('id')->get()
                    ->mapWithKeys(fn (Purchase $purchase) => [$purchase->id => $purchase->supplier->name.' / '.$purchase->reference])),
            TextInput::make('supplier_reference')->label('Supplier or delivery reference')->maxLength(100)
                ->default(fn (): string => 'DLV-'.strtoupper($this->submissionId))
                ->helperText('Use the suggested delivery reference, or replace it with the number on the supplier paperwork.'),
            Select::make('cost_currency')->label('Cost currency (standalone receipt)')->options(['USD'=>'USD','ZWG'=>'ZiG (ZWG)'])
                ->helperText('Leave blank for linked purchases: use the invoice unit cost and currency.')
                ->visible(fn (): bool => \App\Support\NativeTill::enabled(ShopSetting::find(ShopSetting::ID))),
            TextInput::make('local_time')->label('Date and time (YYYY-MM-DD HH:mm)')->required()
                ->helperText(fn () => 'Shop timezone: '.(ShopSetting::find(ShopSetting::ID)?->timezone ?? 'not configured')),
            Repeater::make('lines')->label('Items received')->minItems(1)->maxItems(100)->defaultItems(1)->schema([
                Select::make('product_id')->label('Product')->options(fn () => Product::query()->where('is_active', true)
                    ->orderBy('name')->get()->mapWithKeys(fn (Product $p) => [$p->id => "$p->name ($p->sku)"])->all())
                    ->searchable()->required(),
                TextInput::make('quantity')->integer()->minValue(1)->maxValue(1000000000)->required(),
                TextInput::make('unit_cost_minor')->label('Unit cost (minor units)')->integer()->minValue(0)->maxValue(1000000000)->required(),
            ])->columns(3),
        ])->statePath('data');
    }

    public function save(PostStockReceipt $action): void
    {
        abort_unless(static::canAccess(), 403);
        try {
            $state = $this->form->getState();
            $state['lines'] = array_values($state['lines']);
            $receipt = $action->handle(filament()->auth()->user(), $state + ['submission_id' => $this->submissionId]);
        } catch (ValidationException $exception) {
            throw ValidationException::withMessages(collect($exception->errors())->mapWithKeys(
                fn ($errors, $key) => [str_starts_with($key, 'lines.') ? 'data.lines' : 'data.'.$key => $errors],
            )->all());
        }

        $this->resetEntry();
        Notification::make()->title("Stock receipt #{$receipt->id} posted")->success()->send();
    }
}
