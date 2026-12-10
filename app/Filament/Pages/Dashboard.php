<?php
namespace App\Filament\Pages;

use App\Models\{ShopSetting, User};
use App\Reports\{CashAudit, CurrencyActivity, OwnerKpis, ReportPeriod, SalesTrend, ShopkeeperKpis};
use Carbon\CarbonImmutable;
use Filament\Pages\Dashboard as FilamentDashboard;
use Illuminate\Support\Facades\{DB, Validator};
use Livewire\Attributes\Url;

class Dashboard extends FilamentDashboard
{
    protected string $view = 'filament.pages.shop-dashboard';

    #[Url]
    public ?string $from = null;
    #[Url]
    public ?string $to = null;
    #[Url]
    public ?string $trendGroup = 'daily';

    public static function canAccess(): bool
    {
        $actor=filament()->auth()->user();
        return $actor instanceof User && $actor->canAccessPanel(filament()->getCurrentOrDefaultPanel());
    }

    public function mount(): void
    {
        abort_unless(static::canAccess(),403);
        $settings=ShopSetting::find(ShopSetting::ID);
        if ($settings?->timezone) {
            $now=CarbonImmutable::now($settings->timezone);
            $this->from ??= $now->startOfMonth()->toDateString();
            $this->to ??= $now->toDateString();
        }
    }

    protected function getViewData(): array
    {
        abort_unless(static::canAccess(),403);
        $actor=filament()->auth()->user();
        $owner=$actor->isOwner();
        $settings=ShopSetting::find(ShopSetting::ID);
        $configured=(bool)($settings?->timezone && $settings?->currency);
        if (!$configured) {
            return ['configured'=>false,'owner'=>$owner,'invalidRange'=>false,'kpis'=>null];
        }

        $today=CarbonImmutable::now($settings->timezone);
        $from=$this->from;
        $to=$this->to;
        $invalidRange=Validator::make(['from'=>$from,'to'=>$to],ReportPeriod::rules($today))->fails();
        $trendGroup=isset(SalesTrend::GROUPS[$this->trendGroup]) ? $this->trendGroup : 'daily';
        [$kpis,$trend,$tender,$cashAudit,$staffCash]=$invalidRange ? [null,null,[],null,[]] : DB::transaction(fn ()=>[
            $owner ? OwnerKpis::build($from,$to,$today) : ShopkeeperKpis::build($actor,$from,$to,$today),
            SalesTrend::build($actor,$from,$to,$today,$trendGroup),
            CurrencyActivity::salesTender($from,$to,$owner ? null : $actor->id),
            $owner ? CashAudit::period($from,$to,$settings->currency) : null,
            $owner ? [] : CurrencyActivity::operatorCash($from,$to,$actor->id,$settings->currency),
        ],3);

        return compact('owner','configured','invalidRange','kpis','trend','trendGroup','from','to','tender','cashAudit','staffCash')+['currency'=>$settings->currency,'today'=>$today->toDateString()];
    }
}
