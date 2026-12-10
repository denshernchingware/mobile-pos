<?php

namespace App\Filament\Pages;

use App\Actions\PostOperatingExpense;
use App\Actions\ReversePosting;
use App\Enums\PaymentMethod;
use App\Models\Product;
use App\Models\ShopSetting;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;

class CorrectPosting extends Page
{
    protected static string | \UnitEnum | null $navigationGroup = \App\Filament\SidebarGroups::REPORTS;

    protected static string | \BackedEnum | null $navigationIcon = \Filament\Support\Icons\Heroicon::OutlinedArrowUturnLeft;

    protected static ?int $navigationSort = 30;

    protected static ?string $navigationLabel = 'Correct Posting';

    protected string $view = 'filament.pages.correct-posting';
    public ?array $data = [];

    #[Locked]
    public string $submissionId;

    public static function canAccess(): bool
    {
        return ShopSettings::canAccess();
    }

    public function mount(): void
    {
        abort_unless(static::canAccess(), 403);
        $this->resetEntry();
    }

    private function resetEntry(): void
    {
        $this->submissionId=(string) Str::uuid();
        $zone=ShopSetting::find(ShopSetting::ID)?->timezone;
        $this->form->fill($zone ? ['local_time'=>now($zone)->format('Y-m-d H:i')] : null);
    }

    public function form(Schema $schema): Schema
    {
        return $schema->components([
            Select::make('original_type')->options(ReversePosting::TYPES)->required()->live(),
            TextInput::make('original_id')->label('Original numeric ID')->integer()->minValue(1)->required(),
            TextInput::make('local_time')->label('Correction date and time (YYYY-MM-DD HH:mm)')->required(),
            Textarea::make('reason')->required()->maxLength(500),
            Toggle::make('confirm_cross_day_cash')->label('Prior-day cash effect is not already reflected in the current opening count'),
            Toggle::make('replace')->label('Post a replacement after reversing')->live(),
            Group::make()->schema([
                Select::make('payment_method')->label('Declared payment method')->options(fn () => PaymentMethod::optionsForPosting($this->showsNativeTender()))
                    ->visible(fn (Get $get) => $get('../original_type') === 'sale')->required(),
                Select::make('tender_currency')->label('Replacement sale tender currency (blank retains the original)')->options(['USD'=>'USD','ZWG'=>'ZiG (ZWG)'])
                    ->helperText('ZiG replacements must keep the original tender currency and USD subtotal. To reprice, reverse first and use Record Sale to confirm a new tender.')
                    ->visible(fn (Get $get) => $get('../original_type') === 'sale' && $this->showsNativeTender()),
                Select::make('payment_currency')->label('Replacement expense currency (blank retains the original)')->options(['USD'=>'USD','ZWG'=>'ZiG (ZWG)'])
                    ->visible(fn (Get $get) => $get('../original_type') === 'operating_expense' && $this->showsNativeTender()),
                Select::make('payment_channel')->label('Replacement expense channel (blank retains the original)')
                    ->options(fn () => PaymentMethod::optionsForPosting($this->showsNativeTender()))
                    ->visible(fn (Get $get) => $get('../original_type') === 'operating_expense' && $this->showsNativeTender()),
                TextInput::make('reference')->label('Receipt reference')->maxLength(100)
                    ->visible(fn (Get $get) => $get('../original_type') === 'stock_receipt')->required(),
                TextInput::make('supplier_reference')->maxLength(100)->visible(fn (Get $get) => $get('../original_type') === 'stock_receipt'),
                Repeater::make('lines')->defaultItems(1)->minItems(1)->maxItems(50)
                    ->visible(fn (Get $get) => in_array($get('../original_type'), ['sale','stock_receipt'], true))->schema([
                        Select::make('product_id')->label('Product')->options(fn () => Product::query()->where('is_active',true)
                            ->get()->mapWithKeys(fn (Product $p) => [$p->id=>"$p->name ($p->sku)"])->all())->required()->searchable(),
                        TextInput::make('quantity')->integer()->minValue(1)->required(),
                        TextInput::make('unit_price_minor')->label(fn (): string => $this->showsNativeTender() ? 'Selling price (USD minor units)' : 'Selling price (minor units)')->integer()->minValue(0)
                            ->visible(fn (Get $get) => $get('../../../original_type') === 'sale')->required(),
                        TextInput::make('unit_cost_minor')->label('Actual unit cost (minor units)')->integer()->minValue(0)
                            ->visible(fn (Get $get) => $get('../../../original_type') === 'stock_receipt')->required(),
                    ])->columns(3),
                Select::make('category')->options(PostOperatingExpense::CATEGORIES)
                    ->visible(fn (Get $get) => $get('../original_type') === 'operating_expense')->required(),
                Select::make('payment_source')->options(PostOperatingExpense::SOURCES)
                    ->visible(fn (Get $get) => $get('../original_type') === 'operating_expense')->required(),
                TextInput::make('amount_minor')->label('Amount (minor units)')->integer()->minValue(1)
                    ->visible(fn (Get $get) => $get('../original_type') === 'operating_expense')->required(),
                TextInput::make('description')->maxLength(250)
                    ->visible(fn (Get $get) => $get('../original_type') === 'operating_expense')->required(),
            ])->statePath('replacement')->visible(fn (Get $get) => (bool) $get('replace')),
        ])->statePath('data');
    }

    private function showsNativeTender(): bool
    {
        return \App\Support\NativeTill::enabled(ShopSetting::find(ShopSetting::ID));
    }

    public function save(ReversePosting $action): void
    {
        abort_unless(static::canAccess(),403);
        try {
            $state=$this->form->getState()+['submission_id'=>$this->submissionId];
            if (isset($state['replacement']['lines'])) {
                $state['replacement']['lines']=array_values($state['replacement']['lines']);
            }
            $result=$action->handle(filament()->auth()->user(),$state);
        } catch (ValidationException $exception) {
            if (collect(array_keys($exception->errors()))->doesntContain(fn (string $key) => str_starts_with($key, 'data.'))) {
                throw ValidationException::withMessages(collect($exception->errors())->mapWithKeys(fn ($errors,$key) => [
                    str_starts_with($key,'replacement.') && str_contains($key,'.lines.') ? 'data.replacement.lines' : 'data.'.$key => $errors,
                ])->all());
            }
            throw $exception;
        }
        $this->resetEntry();
        Notification::make()->title("Reversal #{$result->id} posted")->success()->send();
    }
}
