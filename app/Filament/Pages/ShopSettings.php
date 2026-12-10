<?php

namespace App\Filament\Pages;

use App\Actions\UpdateShopSettings;
use App\Models\ShopSetting;
use App\Models\User;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Schema;

class ShopSettings extends Page
{
    protected static string | \UnitEnum | null $navigationGroup = \App\Filament\SidebarGroups::SETTINGS;

    protected static string | \BackedEnum | null $navigationIcon = \Filament\Support\Icons\Heroicon::OutlinedCog6Tooth;

    protected static ?int $navigationSort = 10;

    protected static ?string $navigationLabel = 'Shop Settings';

    protected string $view = 'filament.pages.shop-settings';

    public ?array $data = [];

    public static function canAccess(): bool
    {
        $actor = filament()->auth()->user();

        return $actor instanceof User && $actor->isOwner();
    }

    public function mount(): void
    {
        abort_unless(static::canAccess(), 403);
        $this->form->fill(ShopSetting::query()->findOrFail(ShopSetting::ID)->only(['currency', 'timezone', 'till_label']));
    }

    public function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('currency')->label('Currency code')->placeholder('Three-letter currency code')->required()->length(3),
            TextInput::make('timezone')->label('Shop timezone')->placeholder('IANA timezone')->required()->maxLength(64),
            TextInput::make('till_label')->required()->maxLength(100),
        ])->statePath('data');
    }

    public function save(UpdateShopSettings $action): void
    {
        abort_unless(static::canAccess(), 403);
        $data = $this->form->getState();
        $data['currency'] = strtoupper(trim($data['currency']));
        try {
            $settings = $action->handle(filament()->auth()->user(), $data);
        } catch (\Illuminate\Validation\ValidationException $exception) {
            throw \Illuminate\Validation\ValidationException::withMessages(
                collect($exception->errors())->mapWithKeys(fn ($errors, $field) => ['data.'.$field => $errors])->all(),
            );
        }

        $this->form->fill($settings->only(['currency', 'timezone', 'till_label']));
        Notification::make()->title('Shop settings saved')->success()->send();
    }
}
