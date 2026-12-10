<?php

namespace App\Filament\Pages;

use App\Actions\PostOperatingExpense;
use App\Enums\{PaymentMethod, ShopRole};
use App\Models\ShopSetting;
use App\Models\User;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;

class RecordExpense extends Page
{
    protected static string | \UnitEnum | null $navigationGroup = \App\Filament\SidebarGroups::SALES;

    protected static string | \BackedEnum | null $navigationIcon = \Filament\Support\Icons\Heroicon::OutlinedReceiptPercent;

    protected static ?int $navigationSort = 20;

    protected static ?string $navigationLabel = 'Record Expense';

    protected string $view = 'filament.pages.record-expense';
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
        $timezone = ShopSetting::find(ShopSetting::ID)?->timezone;
        $this->form->fill($timezone ? ['local_time' => now($timezone)->format('Y-m-d H:i'), 'payment_currency' => 'USD'] : null);
    }

    public function form(Schema $schema): Schema
    {
        return $schema->components([
            Select::make('category')->options(PostOperatingExpense::CATEGORIES)->required(),
            Select::make('payment_source')->options(PostOperatingExpense::SOURCES)->required(),
            Select::make('payment_currency')->label('Currency actually paid')->options(['USD'=>'USD','ZWG'=>'ZiG (ZWG)'])
                ->required()->visible(fn (): bool => $this->showsNativeTender()),
            Select::make('payment_channel')->label('Payment channel')->options(fn () => PaymentMethod::optionsForPosting($this->showsNativeTender()))
                ->required()->visible(fn (): bool => $this->showsNativeTender()),
            TextInput::make('amount_minor')->label(fn (): string => $this->showsNativeTender() ? 'Actual amount paid (selected currency minor units)' : 'Amount (minor units)')->integer()->minValue(1)->maxValue(999999999999999)->required(),
            TextInput::make('local_time')->label('Paid at (YYYY-MM-DD HH:mm)')->required()
                ->helperText(fn () => 'Shop timezone: '.(ShopSetting::find(ShopSetting::ID)?->timezone ?? 'not configured')),
            TextInput::make('description')->required()->maxLength(250),
        ])->statePath('data');
    }

    private function showsNativeTender(): bool
    {
        return \App\Support\NativeTill::enabled(ShopSetting::find(ShopSetting::ID));
    }

    public function save(PostOperatingExpense $action): void
    {
        abort_unless(static::canAccess(), 403);
        try {
            $expense = $action->handle(filament()->auth()->user(), $this->form->getState() + ['submission_id' => $this->submissionId]);
        } catch (ValidationException $exception) {
            throw ValidationException::withMessages(collect($exception->errors())->mapWithKeys(
                fn ($errors, $key) => ['data.'.$key => $errors],
            )->all());
        }
        $this->resetEntry();
        Notification::make()->title("Expense #{$expense->id} recorded")->success()->send();
    }
}
