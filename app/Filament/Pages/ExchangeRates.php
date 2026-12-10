<?php

namespace App\Filament\Pages;

use App\Actions\PublishExchangeRate;
use App\Filament\SidebarGroups;
use App\Models\ExchangeRate;
use App\Models\ShopSetting;
use App\Models\User;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Validation\ValidationException;

final class ExchangeRates extends Page
{
    protected static string | \UnitEnum | null $navigationGroup = SidebarGroups::SETTINGS;

    protected static string | \BackedEnum | null $navigationIcon = Heroicon::OutlinedCurrencyDollar;

    protected static ?int $navigationSort = 30;

    protected string $view = 'filament.pages.exchange-rates';

    public array $data = [];

    public static function canAccess(): bool
    {
        $actor = filament()->auth()->user();

        return $actor instanceof User && $actor->isOwner();
    }

    public function mount(): void
    {
        abort_unless(static::canAccess(), 403);
        $this->form->fill();
    }

    public function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('effective_date')->label('Effective shop date (YYYY-MM-DD)')
                ->required()->default(fn (): string => now(ShopSetting::query()->find(ShopSetting::ID)?->timezone ?: 'UTC')->toDateString()),
            TextInput::make('quote_per_base')->label('ZiG (ZWG) per 1 USD')->required()->maxLength(21),
            TextInput::make('reason')->label('Reason (required for a revision)')->maxLength(500),
        ])->statePath('data');
    }

    public function save(PublishExchangeRate $action): void
    {
        abort_unless(static::canAccess(), 403);
        try {
            $rate = $action->handle(filament()->auth()->user(), $this->form->getState());
        } catch (ValidationException $exception) {
            throw ValidationException::withMessages(
                collect($exception->errors())->mapWithKeys(fn ($errors, $field) => ['data.'.$field => $errors])->all(),
            );
        }

        $this->form->fill();
        Notification::make()->title($rate->wasRecentlyCreated ? 'Exchange rate published' : 'This dated rate is already published')->success()->send();
    }

    public function recentRates(): Collection
    {
        abort_unless(static::canAccess(), 403);

        return ExchangeRate::query()->orderByDesc('effective_date')->orderByDesc('version')->limit(30)->get();
    }
}
