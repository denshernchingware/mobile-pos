<?php

namespace App\Filament\Pages;

use App\Actions\PostCashCorrection;
use App\Actions\PostStockAdjustment;
use App\Actions\PostTillEntry;
use App\Models\CashMovement;
use App\Models\Product;
use App\Models\ShopSetting;
use App\Models\StockCount;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;

class RecordAdjustment extends Page
{
    protected static string | \UnitEnum | null $navigationGroup = \App\Filament\SidebarGroups::REPORTS;

    protected static string | \BackedEnum | null $navigationIcon = \Filament\Support\Icons\Heroicon::OutlinedPencilSquare;

    protected static ?int $navigationSort = 40;

    protected static ?string $navigationLabel = 'Record Adjustment';

    protected string $view = 'filament.pages.record-adjustment';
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
        $this->submissionId = (string) Str::uuid();
        $timezone = ShopSetting::find(ShopSetting::ID)?->timezone;
        $this->form->fill($timezone ? ['local_time' => now($timezone)->format('Y-m-d H:i')] : null);
    }

    public function form(Schema $schema): Schema
    {
        $isLoss = fn (Get $get): bool => in_array($get('kind'), ['damaged','missing'], true);
        return $schema->components([
            Select::make('kind')->options(['damaged'=>'Damaged stock', 'missing'=>'Missing stock',
                'count_discrepancy'=>'Confirmed count difference', 'cash'=>'Manual cash correction'])->required()->live(),
            Select::make('product_id')->options(fn () => Product::query()->orderBy('name')
                ->get()->mapWithKeys(fn (Product $p) => [$p->id => "$p->name ($p->sku)"])->all())
                ->searchable()->visible($isLoss)->required($isLoss),
            TextInput::make('quantity')->label('Units to remove')->integer()->minValue(1)->visible($isLoss)->required($isLoss),
            Select::make('stock_count_id')->label('Unresolved count')
                ->options(fn () => StockCount::query()->with('product')->where('variance_quantity', '!=', 0)
                    ->whereNotIn('id', \App\Models\StockAdjustment::query()->whereNotNull('stock_count_id')->select('stock_count_id'))
                    ->latest('id')->limit(100)->get()->mapWithKeys(fn ($count) => [$count->id =>
                        "#{$count->id}: {$count->product->sku}, {$count->business_date}, difference {$count->variance_quantity}"])->all())
                ->searchable()->visible(fn (Get $get) => $get('kind') === 'count_discrepancy')->required(fn (Get $get) => $get('kind') === 'count_discrepancy'),
            TextInput::make('original_movement_id')->label('Original manual movement ID')->integer()->minValue(1)
                ->visible(fn (Get $get) => $get('kind') === 'cash')->required(fn (Get $get) => $get('kind') === 'cash'),
            TextInput::make('correct_amount_minor')->label('Correct absolute amount (minor units)')->integer()->minValue(0)
                ->helperText('Enter the corrected amount in the original movement currency. Use 0 to cancel it. Do not include cash already reflected in the opening count.')
                ->visible(fn (Get $get) => $get('kind') === 'cash')->required(fn (Get $get) => $get('kind') === 'cash'),
            TextInput::make('local_time')->label('Adjustment date and time (YYYY-MM-DD HH:mm)')->required(),
            Textarea::make('reason')->required()->maxLength(500),
        ])->statePath('data');
    }

    public function save(PostStockAdjustment $stock, PostCashCorrection $cash): void
    {
        abort_unless(static::canAccess(), 403);
        try {
            $state = $this->form->getState() + ['submission_id' => $this->submissionId];
            $adjustment = $state['kind'] === 'cash' ? $cash->handle(filament()->auth()->user(), $state)
                : $stock->handle(filament()->auth()->user(), $state);
        } catch (ValidationException $exception) {
            throw ValidationException::withMessages(
                collect($exception->errors())->mapWithKeys(fn ($errors, $key) => ['data.'.$key => $errors])->all(),
            );
        }
        $this->resetEntry();
        Notification::make()->title("Adjustment #{$adjustment->id} posted")->success()->send();
    }

    protected function getViewData(): array
    {
        abort_unless(static::canAccess(), 403);

        return ['recentMovements' => CashMovement::query()->whereIn('kind', array_keys(PostTillEntry::KINDS))->latest('id')->limit(12)->get()];
    }
}
