<?php

namespace App\Filament\Pages;

use App\Actions\PostStockCount;
use App\Models\Product;
use App\Models\ShopSetting;
use App\Models\StockCount;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;

class PhysicalStockCount extends Page
{
    protected static string | \UnitEnum | null $navigationGroup = \App\Filament\SidebarGroups::STOCK;

    protected static string | \BackedEnum | null $navigationIcon = \Filament\Support\Icons\Heroicon::OutlinedClipboardDocumentCheck;

    protected static ?int $navigationSort = 40;

    protected static ?string $navigationLabel = 'Physical Stock Count';

    protected string $view = 'filament.pages.physical-stock-count';
    public ?array $data = [];

    #[Locked]
    public string $submissionId;

    public static function canAccess(): bool
    {
        return TillRegister::canAccess();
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
        $this->form->fill($timezone ? ['local_time' => now($timezone)->format('Y-m-d H:i')] : null);
    }

    public function form(Schema $schema): Schema
    {
        return $schema->components([
            Select::make('product_id')->label('Product')->options(fn () => Product::query()->where('is_active', true)
                ->orderBy('name')->get()->mapWithKeys(fn (Product $p) => [$p->id => "$p->name ($p->sku)"])->all())
                ->searchable()->required(),
            TextInput::make('counted_quantity')->integer()->minValue(0)->maxValue(1000000000)->required(),
            TextInput::make('local_time')->label('Count date and time (YYYY-MM-DD HH:mm)')->required()
                ->helperText(fn () => 'Shop timezone: '.(ShopSetting::find(ShopSetting::ID)?->timezone ?? 'not configured')),
        ])->statePath('data');
    }

    public function save(PostStockCount $action): void
    {
        abort_unless(static::canAccess(), 403);
        try {
            $count = $action->handle(filament()->auth()->user(), $this->form->getState() + ['submission_id' => $this->submissionId]);
        } catch (ValidationException $exception) {
            throw ValidationException::withMessages(
                collect($exception->errors())->mapWithKeys(fn ($errors, $key) => ['data.'.$key => $errors])->all(),
            );
        }
        $this->resetEntry();
        Notification::make()->title("Stock count #{$count->id} recorded")->success()->send();
    }

    protected function getViewData(): array
    {
        abort_unless(static::canAccess(), 403);

        return ['recentCounts' => StockCount::query()->with(['product', 'actor'])->latest('id')->limit(15)->get()];
    }
}
