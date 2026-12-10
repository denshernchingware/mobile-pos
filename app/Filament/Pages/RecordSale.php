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

    #[Locked]
    public ?array $tenderPreview = null;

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
        $this->tenderPreview = null;
        $timezone = ShopSetting::find(ShopSetting::ID)?->timezone;
        $this->form->fill($timezone ? ['local_time' => now($timezone)->format('Y-m-d H:i'), 'lines' => [[]], 'tender_currency' => 'USD'] : null);
    }

    public function form(Schema $schema): Schema
    {
        return $schema->components([
            Select::make('payment_method')->label('Declared payment method')->options(fn () => PaymentMethod::optionsForPosting($this->showsNativeTender()))->required()->live(),
            Select::make('tender_currency')->label('Currency actually paid')->options(['USD'=>'USD','ZWG'=>'ZiG (ZWG)'])
                ->helperText('Item prices remain in USD. A ZiG sale uses the effective rate on the sale date.')
                ->required()->live()->visible(fn (): bool => $this->showsNativeTender()),
            TextInput::make('local_time')->label('Date and time (YYYY-MM-DD HH:mm)')->required()->live(onBlur: true)
                ->helperText(fn () => 'Shop timezone: '.(ShopSetting::find(ShopSetting::ID)?->timezone ?? 'not configured')),
            Repeater::make('lines')->label('Items sold')->minItems(1)->maxItems(50)->defaultItems(1)->schema([
                Select::make('product_id')->label('Product')->options(fn () => Product::query()->where('is_active', true)
                    ->orderBy('name')->get()->mapWithKeys(fn (Product $p) => [$p->id => "$p->name ($p->sku)"])->all())
                    ->searchable()->required()->live()
                    ->afterStateUpdated(fn (Set $set, $state) => $set('unit_price_minor', Product::find($state)?->sale_price_minor)),
                TextInput::make('quantity')->integer()->minValue(1)->maxValue(1000000)->required()->default(1)->live(onBlur: true),
                TextInput::make('unit_price_minor')->label(fn (): string => $this->showsNativeTender() ? 'Selling price (USD minor units)' : 'Selling price (minor units)')->integer()->minValue(0)->maxValue(999999999999)->required()->live(onBlur: true),
            ])->columns(3),
            \Filament\Schemas\Components\View::make('filament.pages.sale-tender-quote')
                ->viewData(fn (): array => ['tenderPreview' => $this->tenderPreview])
                ->visible(fn (): bool => $this->showsNativeTender() && ($this->data['tender_currency'] ?? null) === 'ZWG'),
            TextInput::make('confirmed_tender_minor')->label('Confirm actual ZiG received (minor units)')->integer()->minValue(0)->maxValue(PHP_INT_MAX)
                ->helperText('For example, 875 minor units means 8.75 ZiG. It must exactly match the quote.')
                ->visible(fn (): bool => ($this->data['tender_currency'] ?? null) === 'ZWG' && $this->tenderPreview !== null),
        ])->statePath('data');
    }

    private function showsNativeTender(): bool
    {
        return \App\Support\NativeTill::enabled(ShopSetting::find(ShopSetting::ID));
    }

    public function updatedData(mixed $state, ?string $key = null): void
    {
        if ($key !== 'confirmed_tender_minor') {
            $this->clearQuote();
        }
    }

    private function clearQuote(): void
    {
        $this->tenderPreview = null;
        $this->data['confirmed_tender_minor'] = null;
    }

    public function previewTender(PostSale $action): void
    {
        abort_unless(static::canAccess(), 403);
        $this->clearQuote();
        $state = $this->form->getState();
        $state['lines'] = array_values($state['lines']);
        try {
            $this->tenderPreview = $action->previewZwg(filament()->auth()->user(), $state + ['submission_id' => $this->submissionId]);
        } catch (ValidationException $exception) {
            throw $this->formError($exception);
        }
    }

    private function formError(ValidationException $exception): ValidationException
    {
        return ValidationException::withMessages(collect($exception->errors())->mapWithKeys(
            fn ($errors, $key) => [str_starts_with($key, 'lines.') ? 'data.lines' : 'data.'.$key => $errors],
        )->all());
    }

    public function save(PostSale $action): void
    {
        abort_unless(static::canAccess(), 403);
        try {
            $state = $this->form->getState();
            $state['lines'] = array_values($state['lines']);
            $sale = $action->handle(filament()->auth()->user(), $state + ['submission_id' => $this->submissionId,
                'tender_quote_token' => $this->tenderPreview['token'] ?? null]);
        } catch (ValidationException $exception) {
            if (isset($exception->errors()['tender_currency'])) {
                $this->clearQuote();
            }
            throw $this->formError($exception);
        }

        $this->resetEntry();
        $this->receiptSaleId = $sale->id;
        Notification::make()->title("Sale {$sale->reference} recorded")->success()->send();
    }
}
