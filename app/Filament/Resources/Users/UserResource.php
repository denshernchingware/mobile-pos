<?php

namespace App\Filament\Resources\Users;

use App\Enums\ShopRole;
use App\Filament\Resources\Users\Pages\ManageUsers;
use App\Models\User;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Gate;

class UserResource extends Resource
{
    protected static string | \UnitEnum | null $navigationGroup = \App\Filament\SidebarGroups::SETTINGS;

    protected static string | \BackedEnum | null $navigationIcon = \Filament\Support\Icons\Heroicon::OutlinedUsers;

    protected static ?int $navigationSort = 20;

    protected static ?string $model = User::class;
    protected static ?string $navigationLabel = 'Staff Accounts';

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('name')->required()->maxLength(255),
            TextInput::make('email')->email()->required()->maxLength(255)->unique(ignoreRecord: true),
            TextInput::make('password')->password()->minLength(12)->required(fn (string $operation): bool => $operation === 'create')
                ->dehydrated(fn ($state): bool => filled($state)),
            Select::make('role')->options(['owner' => 'Owner', 'shopkeeper' => 'Shopkeeper'])
                ->enum(ShopRole::class)->default('shopkeeper')->required(),
            Toggle::make('is_active')->label('Active')->default(true),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('name')->searchable(),
            TextColumn::make('email')->searchable(),
            TextColumn::make('role')->badge(),
            IconColumn::make('is_active')->boolean(),
        ])->recordActions([
            EditAction::make()->mutateRecordDataUsing(function (array $data): array {
                unset($data['password']);

                return $data;
            })->using(function (User $record, array $data): User {
                Gate::authorize('update', $record);

                return self::saveStaff($record, $data);
            }),
        ]);
    }

    public static function saveStaff(User $user, array $data): User
    {
        $user->fill(array_intersect_key($data, array_flip(['name', 'email', 'password'])));
        $user->role = $data['role'] instanceof ShopRole ? $data['role'] : ShopRole::from($data['role']);
        $user->is_active = (bool) $data['is_active'];
        $user->save();

        return $user;
    }

    public static function getPages(): array
    {
        return ['index' => ManageUsers::route('/')];
    }
}
