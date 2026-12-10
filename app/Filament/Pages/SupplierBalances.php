<?php
namespace App\Filament\Pages;

use App\Actions\ManageSupplierBalance;
use App\Models\{Purchase, ShopSetting, User};
use App\Support\NativeTill;
use Filament\Forms\Components\{Select, TextInput, Toggle};
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\{Locked, Url};

class SupplierBalances extends Page
{
    protected static string | \UnitEnum | null $navigationGroup = \App\Filament\SidebarGroups::SUPPLIERS;

    protected static string | \BackedEnum | null $navigationIcon = \Filament\Support\Icons\Heroicon::OutlinedCreditCard;

    protected static ?int $navigationSort = 20;

    protected static ?string $navigationLabel = 'Supplier Payments & Balances';

    protected string $view = 'filament.pages.supplier-balances';
    public array $data = [];
    #[Locked]
    public string $submissionId;
    #[Url]
    public ?int $supplier = null;
    #[Url]
    public ?int $invoice = null;

    public static function canAccess(): bool
    {
        $user = filament()->auth()->user();
        return $user instanceof User && $user->isOwner();
    }

    public function mount(): void
    {
        abort_unless(static::canAccess(), 403);
        $this->resetEntry();
    }

    private function resetEntry(): void
    {
        $this->submissionId = (string) Str::uuid();
        $this->form->fill(['operation'=>'pay','purchase_id'=>$this->invoice,'payment_currency'=>'USD']);
    }

    public function form(Schema $schema): Schema
    {
        return $schema->components([
            Select::make('operation')->options(['pay'=>'Record a payment', 'reverse'=>'Reverse a payment', 'void'=>'Void a purchase'])->required()->live(),
            Select::make('purchase_id')->label('Purchase')->required()->searchable()->live()
                ->options(fn () => Purchase::query()->whereDoesntHave('voidRecord')->with('supplier')->latest('id')->get()
                    ->mapWithKeys(fn ($p) => [$p->id => $p->supplier->name.' / '.$p->reference])),
            TextInput::make('local_time')->label('Shop date and time (YYYY-MM-DD HH:mm)')->required(),
            TextInput::make('description')->label('Payment reference or correction reason')->required()->maxLength(250),
            TextInput::make('amount_minor')->label('Amount (minor units)')->integer()->minValue(1)->required()
                ->visible(fn (Get $get) => $get('operation') === 'pay'),
            Select::make('payment_currency')->label('Currency actually paid')->options(['USD'=>'USD','ZWG'=>'ZiG (ZWG)'])->required()
                ->visible(fn (Get $get) => $get('operation') === 'pay' && $this->showsNativePayments()),
            Select::make('payment_channel')->label('Payment channel')->options(ManageSupplierBalance::CHANNELS)->required()
                ->visible(fn (Get $get) => $get('operation') === 'pay' && $this->showsNativePayments()),
            TextInput::make('invoice_credit_minor')->label('Supplier-confirmed credit in invoice minor units (optional)')->integer()->minValue(1)
                ->visible(fn (Get $get) => $get('operation') === 'pay' && $this->showsNativePayments()),
            TextInput::make('credit_reason')->label('Reason if the confirmed credit differs')->maxLength(250)
                ->visible(fn (Get $get) => $get('operation') === 'pay' && $this->showsNativePayments()),
            Select::make('payment_source')->options(['till'=>'From the till','external'=>'Outside the till'])->required()
                ->visible(fn (Get $get) => $get('operation') === 'pay'),
            Select::make('payment_id')->label('Payment to reverse')->required()
                ->visible(fn (Get $get) => $get('operation') === 'reverse')
                ->options(fn (Get $get) => Purchase::query()->find($get('purchase_id'))?->payments()->where('amount_delta_minor','>',0)
                    ->whereNotIn('id', \App\Models\SupplierPaymentEntry::query()->whereNotNull('reverses_id')->select('reverses_id'))
                    ->get()->mapWithKeys(fn ($p) => [$p->id => $p->business_date.' / '.$p->description.' / '.$p->amount_delta_minor]) ?? []),
            Toggle::make('confirm_cross_day_cash')->label('If reversing earlier-day till cash, confirm this difference is not in today’s opening count')
                ->visible(fn (Get $get) => $get('operation') === 'reverse'),
        ])->statePath('data');
    }

    private function showsNativePayments(): bool
    {
        return NativeTill::enabled(ShopSetting::query()->find(ShopSetting::ID));
    }

    public function save(ManageSupplierBalance $action): void
    {
        abort_unless(static::canAccess(), 403);
        $input = $this->form->getState();
        try {
            $action->handle(filament()->auth()->user(), $input + ['submission_id'=>$this->submissionId]);
        } catch (ValidationException $e) {
            throw ValidationException::withMessages(collect($e->errors())->mapWithKeys(fn ($errors, $key) => ['data.'.$key => $errors])->all());
        }
        $this->resetEntry();
        Notification::make()->title('Supplier ledger updated')->success()->send();
    }

    public static function totalsBySupplier()
    {
        abort_unless(static::canAccess(), 403);
        return Purchase::query()->whereDoesntHave('voidRecord')->with('supplier')->withSum('payments', 'amount_delta_minor')
            ->get()->groupBy('supplier_id')->map(function ($purchases) {
                $totals = $purchases->groupBy(fn (Purchase $p) => $p->invoice_currency ?? 'legacy shop currency')
                    ->map(fn ($invoices) => (string) $invoices->reduce(fn (\Brick\Math\BigInteger $sum, Purchase $p) => $sum->plus($p->invoiceTotalMinor() - (int) $p->payments_sum_amount_delta_minor), \Brick\Math\BigInteger::zero()));
                return ['supplier'=>$purchases->first()->supplier, 'totals'=>$totals];
            })->sortBy(fn ($row) => $row['supplier']->name);
    }

    public function invoices()
    {
        abort_unless(static::canAccess(), 403);
        return Purchase::query()->with('supplier', 'voidRecord')->withSum('payments','amount_delta_minor')
            ->when($this->supplier, fn ($q, $id) => $q->where('supplier_id', $id))
            ->when($this->invoice, fn ($q, $id) => $q->whereKey($id))
            ->latest('id')->limit(50)->get();
    }
}
