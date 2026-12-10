<?php
namespace App\Filament\Pages;

use App\Actions\PostTillEntry;
use App\Enums\PostingCurrency;
use App\Support\NativeTill;
use App\Enums\ShopRole;
use App\Models\ShopSetting;
use App\Models\TillDay;
use App\Models\User;
use Brick\Math\BigInteger;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;

class TillRegister extends Page
{
    protected static string | \UnitEnum | null $navigationGroup = \App\Filament\SidebarGroups::SALES;

    protected static string | \BackedEnum | null $navigationIcon = \Filament\Support\Icons\Heroicon::OutlinedBanknotes;

    protected static ?int $navigationSort = 30;

    protected static ?string $navigationLabel = 'Till Register';

    protected string $view = 'filament.pages.till-register';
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
        $this->form->fill($timezone ? ['local_time' => now($timezone)->format('Y-m-d H:i')] : null);
    }

    public function form(Schema $schema): Schema
    {
        return $schema->components([
            Select::make('kind')->label('Entry type')->options(['opening' => 'Opening cash'] + PostTillEntry::KINDS)->required()->live(),
            TextInput::make('amount_minor')->label('Amount (minor units)')->integer()->minValue(0)->maxValue(999999999999999)->required(),
            TextInput::make('opening_zwg_minor')->label('Opening ZiG count (minor units; leave blank if not tracked)')
                ->integer()->minValue(0)->maxValue(999999999999999)
                ->visible(fn ($get): bool => $this->showsNativeCash() && $get('kind') === 'opening'),
            Select::make('currency')->label('Movement currency')->options([
                PostingCurrency::USD->value => PostingCurrency::USD->label(), PostingCurrency::ZWG->value => PostingCurrency::ZWG->label(),
            ])->default(PostingCurrency::USD->value)->required()
                ->visible(fn ($get): bool => $this->showsNativeCash() && in_array($get('kind'), array_keys(PostTillEntry::KINDS), true)),
            TextInput::make('local_time')->label('Date and time (YYYY-MM-DD HH:mm)')->required()
                ->helperText(fn () => 'Shop timezone: '.(ShopSetting::find(ShopSetting::ID)?->timezone ?? 'not configured')),
            TextInput::make('description')->maxLength(250)->helperText('Required for additions, withdrawals and bank deposits.'),
        ])->statePath('data');
    }

    public function save(PostTillEntry $action): void
    {
        abort_unless(static::canAccess(), 403);
        try {
            $action->handle(filament()->auth()->user(), $this->form->getState() + ['submission_id' => $this->submissionId]);
        } catch (ValidationException $exception) {
            throw ValidationException::withMessages(
                collect($exception->errors())->mapWithKeys(fn ($errors, $key) => ['data.'.$key => $errors])->all(),
            );
        }

        $this->resetEntry();
        Notification::make()->title('Till entry recorded')->success()->send();
    }

    private function showsNativeCash(): bool
    {
        return NativeTill::enabled(ShopSetting::query()->find(ShopSetting::ID));
    }

    protected function getViewData(): array
    {
        abort_unless(static::canAccess(), 403);
        $settings = ShopSetting::find(ShopSetting::ID);
        $date = $settings?->timezone ? now($settings->timezone)->toDateString() : null;
        $till = $date ? TillDay::query()->where('business_date', $date)->first() : null;

        $nativeCash = NativeTill::enabled($settings);
        $drawers = $nativeCash ? $this->drawerBalances($till) : [];

        return ['till' => $till, 'currency' => $settings?->currency, 'today' => $date, 'nativeCash' => $nativeCash, 'drawers' => $drawers];
    }

    private function drawerBalances(?TillDay $till): array
    {
        $drawers = [
            'USD' => ['label' => 'USD Cash', 'open' => $till?->opening_amount_minor],
            'ZWG' => ['label' => 'ZiG Cash', 'open' => $till?->opening_zwg_minor],
        ];
        foreach ($drawers as &$drawer) {
            $drawer['in'] = $drawer['out'] = BigInteger::zero();
        }
        unset($drawer);

        if ($till) {
            foreach ($till->movements()->select(['currency', 'amount_delta_minor', 'native_amount_delta_minor'])->toBase()->cursor() as $movement) {
                $code = $movement->currency;
                if (!isset($drawers[$code])) {
                    continue;
                }
                $amount = BigInteger::of($code === 'ZWG' ? ($movement->native_amount_delta_minor ?? throw new \LogicException('Missing native cash amount.')) : $movement->amount_delta_minor);
                $side = $amount->isNegative() ? 'out' : 'in';
                $drawers[$code][$side] = $drawers[$code][$side]->plus($amount->abs());
            }
        }
        foreach ($drawers as $code => &$drawer) {
            $recorded = $drawer['open'] !== null || !$drawer['in']->isZero() || !$drawer['out']->isZero();
            $drawer['expected'] = $recorded ? $till->expectedFor(PostingCurrency::from($code)) : null;
            $drawer['in'] = $recorded ? $drawer['in'] : null;
            $drawer['out'] = $recorded ? $drawer['out'] : null;
        }
        unset($drawer);

        return $drawers;
    }
}
