<?php

namespace App\Filament\Pages;

use App\Models\AuditEvent;
use App\Models\User;
use Filament\Pages\Page;
use Livewire\WithPagination;

class AuditHistory extends Page
{
    protected static string | \UnitEnum | null $navigationGroup = \App\Filament\SidebarGroups::REPORTS;

    protected static string | \BackedEnum | null $navigationIcon = \Filament\Support\Icons\Heroicon::OutlinedClock;

    protected static ?int $navigationSort = 50;

    protected static ?string $navigationLabel = 'Activity History';

    use WithPagination;

    protected string $view = 'filament.pages.audit-history';

    public static function canAccess(): bool
    {
        $actor = filament()->auth()->user();

        return $actor instanceof User && $actor->isOwner();
    }

    protected function getViewData(): array
    {
        abort_unless(static::canAccess(), 403);

        return ['events' => AuditEvent::query()->with('actor')->latest('id')->paginate(20)];
    }
}
