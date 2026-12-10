<?php
namespace App\Filament\Pages;

use App\Actions\RecordPurchase;
use App\Models\{Product, Purchase, Supplier, User};
use Filament\Forms\Components\{Repeater, Select, TextInput};
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;

class SupplierPurchases extends Page
{
    protected static string | \UnitEnum | null $navigationGroup = \App\Filament\SidebarGroups::SUPPLIERS;

    protected static string | \BackedEnum | null $navigationIcon = \Filament\Support\Icons\Heroicon::OutlinedClipboardDocumentList;

    protected static ?int $navigationSort = 10;

    protected static ?string $navigationLabel = 'Supplier Purchases';

    protected string $view = 'filament.pages.supplier-purchases';

    public array $data = [];
    public string $supplierName = '';
    #[Locked]
    public string $submissionId;

    public static function canAccess(): bool
    {
        $user = filament()->auth()->user();
        return $user instanceof User && $user->isOwner();
    }

    public function mount(): void
    {
        abort_unless(static::canAccess(), 403);
        $this->resetPurchase();
    }

    public function form(Schema $schema): Schema
    {
        return $schema->components([
            Select::make('supplier_id')->label('Supplier')->options(fn () => Supplier::query()->orderBy('name')->pluck('name', 'id'))->searchable()->required(),
            Select::make('replaces_purchase_id')->label('Replaces voided purchase (optional)')->searchable()
                ->options(fn () => Purchase::query()->whereHas('voidRecord')->with('supplier')->latest('id')->get()
                    ->mapWithKeys(fn (Purchase $purchase) => [$purchase->id => '#'.$purchase->id.' / '.$purchase->reference])),
            TextInput::make('reference')->label('Purchase reference')->disabled()->dehydrated(false)
                ->extraInputAttributes(fn (): array => ['value' => RecordPurchase::referenceForSubmission($this->submissionId)]),
            Select::make('invoice_currency')->label('Invoice currency')->options(['USD'=>'USD','ZWG'=>'ZiG (ZWG)'])
                ->required()->visible(fn (): bool => \App\Support\NativeTill::enabled(\App\Models\ShopSetting::find(\App\Models\ShopSetting::ID))),
            TextInput::make('local_time')->label('Shop date and time (YYYY-MM-DD HH:mm)')->required(),
            Repeater::make('lines')->minItems(1)->maxItems(50)->defaultItems(1)->schema([
                Select::make('product_id')->label('Product')->options(fn () => Product::query()->where('is_active', true)->orderBy('name')->pluck('name', 'id'))->searchable()->required(),
                TextInput::make('quantity')->integer()->minValue(1)->maxValue(100000000)->required(),
                TextInput::make('unit_cost_minor')->label('Unit cost (minor units)')->integer()->minValue(0)->maxValue(100000000)->required(),
            ])->columns(3),
        ])->statePath('data');
    }

    public function addSupplier(RecordPurchase $action): void
    {
        abort_unless(static::canAccess(), 403);
        try {
            $supplier = $action->addSupplier(filament()->auth()->user(), $this->supplierName);
        } catch (ValidationException $e) {
            throw ValidationException::withMessages(['supplierName' => $e->errors()['name'] ?? [$e->getMessage()]]);
        }
        $this->supplierName = '';
        $this->data['supplier_id'] = $supplier->id;
        Notification::make()->title('Supplier available')->success()->send();
    }

    public function save(RecordPurchase $action): void
    {
        abort_unless(static::canAccess(), 403);
        $input = $this->form->getState();
        $input['lines'] = array_values($input['lines']);
        try {
            $purchase = $action->handle(filament()->auth()->user(), $input + ['submission_id' => $this->submissionId]);
        } catch (ValidationException $e) {
            throw ValidationException::withMessages(collect($e->errors())->mapWithKeys(
                fn ($messages, $key) => [str_starts_with($key, 'lines.') ? 'data.lines' : 'data.'.$key => $messages],
            )->all());
        }
        $this->resetPurchase();
        Notification::make()->title("Purchase #{$purchase->id} recorded")->success()->send();
    }

    public function recentPurchases()
    {
        abort_unless(static::canAccess(), 403);
        return Purchase::query()->with('supplier', 'lines.product', 'voidRecord')->latest('id')->limit(20)->get();
    }

    private function resetPurchase(): void
    {
        $this->submissionId = (string) Str::uuid();
        $this->form->fill(['invoice_currency' => 'USD']);
        $this->data['reference'] = RecordPurchase::referenceForSubmission($this->submissionId);
    }
}
