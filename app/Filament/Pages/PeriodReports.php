<?php
namespace App\Filament\Pages;

use App\Http\Controllers\PeriodReportController;
use App\Models\ShopSetting;
use Carbon\CarbonImmutable;
use Filament\Pages\Page;
use Livewire\Attributes\Url;

class PeriodReports extends Page
{
    protected static string | \UnitEnum | null $navigationGroup = \App\Filament\SidebarGroups::REPORTS;

    protected static string | \BackedEnum | null $navigationIcon = \Filament\Support\Icons\Heroicon::OutlinedDocumentArrowDown;

    protected static ?int $navigationSort = 20;

    protected static ?string $navigationLabel = 'PDF Reports';

    protected string $view = 'filament.pages.period-reports';

    #[Url]
    public ?string $from = null;
    #[Url]
    public ?string $to = null;

    public static function canAccess(): bool
    {
        return ShopSettings::canAccess();
    }

    protected function getViewData(): array
    {
        abort_unless(static::canAccess(), 403);
        $settings = ShopSetting::query()->find(ShopSetting::ID);
        $today = $settings?->timezone ? CarbonImmutable::now($settings->timezone) : null;
        return [
            'configured' => (bool) ($today && $settings?->currency),
            'today' => $today?->toDateString(),
            'dateFrom' => $this->from ?? $today?->startOfMonth()->toDateString(),
            'dateTo' => $this->to ?? $today?->toDateString(),
            'sections' => PeriodReportController::SECTIONS,
        ];
    }
}
