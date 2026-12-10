<?php

namespace App\Filament\Pages;

use App\Actions\PostOpeningStock;
use App\Models\Product;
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

class OpeningStock extends Page
{
    protected static string | \UnitEnum | null $navigationGroup = \App\Filament\SidebarGroups::STOCK;

    protected static string | \BackedEnum | null $navigationIcon = \Filament\Support\Icons\Heroicon::OutlinedArchiveBox;

    protected static ?int $navigationSort = 20;

    protected static ?string $navigationLabel = 'Opening Stock';

    protected string $view = 'filament.pages.opening-stock';

    public ?array $data = [];

    #[Locked]
    public string $submissionId;

    public static function canAccess(): bool
    {
        $actor = filament()->auth()->user();

        return $actor instanceof User && $actor->isOwner();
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
            Select::make('product_id')->label('Product')->options(fn () => Product::query()->where('is_active', true)
                ->orderBy('name')->get()->mapWithKeys(fn (Product $p) => [$p->id => "$p->name ($p->sku)"])->all())
                ->searchable()->required(),
            TextInput::make('quantity')->label('Counted opening quantity')->integer()->minValue(0)->maxValue(1000000000)->required(),
            TextInput::make('unit_cost_minor')->label('Unit cost in minor units (if known)')->integer()->minValue(0)->maxValue(1000000000),
            Select::make('cost_currency')->label('Original cost currency (optional)')->options(['USD'=>'USD','ZWG'=>'ZiG (ZWG)'])
                ->helperText('If cost is unknown, leave both the unit cost and its currency blank. A blank currency with a cost uses the shop currency.')
                ->visible(fn (): bool => \App\Support\NativeTill::enabled(ShopSetting::find(ShopSetting::ID))),
            TextInput::make('local_time')->label('Date and time (YYYY-MM-DD HH:mm)')->required()
                ->helperText(fn (): string => 'Shop timezone: '.(ShopSetting::find(ShopSetting::ID)?->timezone ?? 'not configured')),
        ])->statePath('data');
    }

    public function save(PostOpeningStock $action): void
    {
        abort_unless(static::canAccess(), 403);
        try {
            $entry = $action->handle(filament()->auth()->user(), $this->form->getState() + ['submission_id' => $this->submissionId]);
        } catch (ValidationException $exception) {
            throw ValidationException::withMessages(
                collect($exception->errors())->mapWithKeys(fn ($errors, $key) => ['data.'.$key => $errors])->all(),
            );
        }

        $this->resetEntry();
        Notification::make()->title("Opening stock #{$entry->id} posted")->success()->send();
    }
}
