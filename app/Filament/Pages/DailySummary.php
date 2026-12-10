<?php

namespace App\Filament\Pages;

use App\Models\Sale;
use App\Models\ShopSetting;
use App\Models\TillDay;
use App\Reports\{CashAudit, CurrencyActivity, PostedFinancials};
use Filament\Pages\Page;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Livewire\Attributes\Url;
use Livewire\WithPagination;

class DailySummary extends Page
{
    protected static string | \UnitEnum | null $navigationGroup = \App\Filament\SidebarGroups::REPORTS;

    protected static string | \BackedEnum | null $navigationIcon = \Filament\Support\Icons\Heroicon::OutlinedCalendarDays;

    protected static ?int $navigationSort = 10;

    protected static ?string $navigationLabel = 'Daily Summary';

    use WithPagination;

    protected string $view = 'filament.pages.daily-summary';

    #[Url(as: 'date')]
    public ?string $selectedDate = null;

    #[Url]
    public string $detail = '';

    public static function canAccess(): bool
    {
        return ShopSettings::canAccess();
    }

    public function mount(): void
    {
        abort_unless(static::canAccess(),403);
        $zone = ShopSetting::find(ShopSetting::ID)?->timezone;
        $this->selectedDate ??= $zone ? now($zone)->toDateString() : null;
    }

    protected function getViewData(): array
    {
        abort_unless(static::canAccess(),403);
        $settings = ShopSetting::find(ShopSetting::ID);
        $date = $this->selectedDate;
        $detail = in_array($this->detail,['sales','expenses','till'],true) ? $this->detail : '';
        $data=['date'=>$date,'detail'=>$detail,'currency'=>$settings?->currency,'configured'=> (bool)($settings?->timezone && $settings?->currency)];
        if (!$data['configured']) {
            return $data+['summary'=>null,'invalidDate'=>false];
        }
        if (Validator::make(['date'=>$date],['date'=>['required','date_format:Y-m-d']])->fails()) {
            return $data+['summary'=>null,'invalidDate'=>true];
        }

        return $data + DB::transaction(function () use ($date,$detail,$settings): array {
            $till=TillDay::query()->where('business_date',$date)->with('close')->first();
            $summary=[
                'sales'=>(string)PostedFinancials::netSales($date,$date),
                'expenses'=>(string)PostedFinancials::netExpenses($date,$date),
                'open'=>$till?->opening_amount_minor,
                'expected'=>$till?->close?->expected_amount_minor ?? $till?->expectedMinor(),
                'counted'=>$till?->close?->counted_amount_minor,
                'variance'=>$till?->close?->variance_minor,
            ];
            $result=['summary'=>$summary,'invalidDate'=>false,'records'=>null,'reversals'=>null,'till'=>$till,
                'cashAudit'=>$till ? CashAudit::day($till,$settings->currency) : null,
                'tender'=>CurrencyActivity::salesTender($date,$date)];
            if ($detail === 'sales') {
                $result['records']=PostedFinancials::sales($date,$date)->latest('id')->paginate(20,['*'],'recordsPage')->withQueryString();
                $result['reversals']=PostedFinancials::reversals('sale',$date,$date)->latest('id')->paginate(20,['*'],'reversalsPage')->withQueryString();
            } elseif ($detail === 'expenses') {
                $result['records']=PostedFinancials::expenses($date,$date)->latest('id')->paginate(20,['*'],'recordsPage')->withQueryString();
                $result['reversals']=PostedFinancials::reversals('operating_expense',$date,$date)->latest('id')->paginate(20,['*'],'reversalsPage')->withQueryString();
            } elseif ($detail === 'till' && $till) {
                $result['records']=$till->movements()->latest('id')->paginate(20,['*'],'recordsPage')->withQueryString();
            }

            return $result;
        },3);
    }
}
