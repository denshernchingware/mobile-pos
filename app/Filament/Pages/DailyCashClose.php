<?php

namespace App\Filament\Pages;

use App\Actions\PostTillClose;
use App\Models\ShopSetting;
use App\Models\TillDay;
use App\Support\NativeTill;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;

class DailyCashClose extends Page
{
    protected static string | \UnitEnum | null $navigationGroup = \App\Filament\SidebarGroups::SALES;

    protected static string | \BackedEnum | null $navigationIcon = \Filament\Support\Icons\Heroicon::OutlinedLockClosed;

    protected static ?int $navigationSort = 40;

    protected static ?string $navigationLabel = 'Daily Cash Close';

    protected string $view = 'filament.pages.daily-cash-close';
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
            TextInput::make('counted_amount_minor')->label('Physically counted cash (minor units)')
                ->integer()->minValue(0)->maxValue(999999999999999)->required(),
            TextInput::make('counted_zwg_minor')->label('Physically counted ZiG (minor units)')
                ->integer()->minValue(0)->maxValue(999999999999999)
                ->helperText('Required if the till day tracks ZiG. Enter zero if none was counted.')
                ->visible(fn (): bool => NativeTill::enabled(ShopSetting::query()->find(ShopSetting::ID))),
            TextInput::make('local_time')->label('Count date and time (YYYY-MM-DD HH:mm)')->required()
                ->helperText(fn () => 'Shop timezone: '.(ShopSetting::find(ShopSetting::ID)?->timezone ?? 'not configured')),
        ])->statePath('data');
    }

    public function save(PostTillClose $action): void
    {
        abort_unless(static::canAccess(), 403);
        try {
            $close = $action->handle(filament()->auth()->user(), $this->form->getState() + ['submission_id' => $this->submissionId]);
        } catch (ValidationException $exception) {
            throw ValidationException::withMessages(
                collect($exception->errors())->mapWithKeys(fn ($errors, $key) => ['data.'.$key => $errors])->all(),
            );
        }
        $this->resetEntry();
        Notification::make()->title("Till close #{$close->id} posted")->success()->send();
    }

    protected function getViewData(): array
    {
        abort_unless(static::canAccess(), 403);

        return ['recent' => TillDay::query()->whereHas('close')->with('close')->latest('business_date')->limit(7)->get()];
    }
}
